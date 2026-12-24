<?php

declare(strict_types=1);

use Componenta\App\AppFactory as DefaultAppFactory;
use Componenta\App\AppFactoryInterface;
use Componenta\App\Boot\HttpBootTargetAdapter;
use Componenta\App\Boot\Target\HttpBootTargetInterface;
use Componenta\App\ConfigKey as AppConfigKey;
use Componenta\App\ConfigProvider as AppConfigProvider;
use Componenta\App\RoadRunner\App as RoadRunnerApp;
use Componenta\App\AppInterface;
use Componenta\App\RoadRunner\ConfigKey as RoadRunnerConfigKey;
use Componenta\App\RoadRunner\HttpRuntimeFactory;
use Componenta\App\RoadRunner\ConfigProvider;
use Componenta\App\RoadRunner\Http\ResponsePreparer;
use Componenta\App\RoadRunner\Reset\RequestResetterFactory;
use Componenta\App\RoadRunner\Reset\RequestResetterInterface;
use Componenta\App\RoadRunner\Tests\Fixture\CallableMiddleware;
use Componenta\App\RoadRunner\Tests\Fixture\CountingResetter;
use Componenta\App\RoadRunner\Tests\Fixture\FakePipelineFactory;
use Componenta\App\RoadRunner\Tests\Fixture\FakePsr7Worker;
use Componenta\App\RoadRunner\Tests\Fixture\PassthroughMiddlewareResolver;
use Componenta\App\RoadRunner\Tests\Fixture\ServiceContainer;
use Componenta\App\RoadRunner\Worker\Psr7WorkerFactory;
use Componenta\App\Scope;
use Componenta\App\Server\App as SapiApp;
use Componenta\App\Server\ConfigProvider as HttpConfigProvider;
use Componenta\App\Server\ConfigKey as HttpConfigKey;
use Componenta\App\Server\HttpApplicationInterface;
use Componenta\Config\Config;
use Componenta\Config\ContainerValue;
use Componenta\Config\Environment;
use Componenta\Http\EmitterInterface;
use Componenta\Http\Middleware\MiddlewareFactory;
use Componenta\Http\Middleware\PipelineFactory;
use Componenta\Http\Middleware\PipelineFactoryInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Nyholm\Psr7Server\ServerRequestCreatorInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Spiral\RoadRunner\Http\PSR7WorkerInterface;

function roadRunnerAppFactoryServices(): array
{
    $psr17 = new Psr17Factory();
    $pipelineFactory = new FakePipelineFactory(static fn (): Response => new Response());
    $middlewareFactory = new MiddlewareFactory(new PassthroughMiddlewareResolver());
    $requestCreator = new class implements ServerRequestCreatorInterface {
        public function fromGlobals(): ServerRequestInterface
        {
            return new ServerRequest('GET', '/');
        }

        public function fromArrays(
            array $server,
            array $headers = [],
            array $cookie = [],
            array $get = [],
            ?array $post = null,
            array $files = [],
            $body = null,
        ): ServerRequestInterface {
            return new ServerRequest('GET', '/');
        }

        public static function getHeadersFromServer(array $server): array
        {
            return [];
        }
    };
    $emitter = new class implements EmitterInterface {
        public function emit(ResponseInterface $response): void {}
    };
    $sapiApp = new SapiApp($requestCreator, $emitter, $pipelineFactory, $middlewareFactory);

    $entries = [
        PSR7WorkerInterface::class => new FakePsr7Worker([null]),
        ResponseFactoryInterface::class => $psr17,
        PipelineFactoryInterface::class => $pipelineFactory,
        MiddlewareFactory::class => $middlewareFactory,
        ResponsePreparer::class => new ResponsePreparer($psr17),
        RequestResetterInterface::class => new CountingResetter(),
        ServerRequestCreatorInterface::class => $requestCreator,
        EmitterInterface::class => $emitter,
        SapiApp::class => $sapiApp,
    ];

    return $entries;
}

function roadRunnerAppFactoryContainer(): ContainerValue
{
    $config = [
        AppConfigKey::APPLICATIONS => [Scope::HTTP->value => HttpApplicationInterface::class],
    ];

    return new ContainerValue(
        new ServiceContainer([
            ...roadRunnerAppFactoryServices(),
        ]),
        new Config($config, new \Componenta\Config\Environment([])),
    );
}

it('keeps SAPI and RoadRunner registrations separate when both share the same factories', function (): void {
    $services = roadRunnerAppFactoryServices();
    $services[PipelineFactoryInterface::class] = new PipelineFactory();
    $services[PSR7WorkerInterface::class] = new FakePsr7Worker([new ServerRequest('GET', '/'), null]);
    $container = new ContainerValue(new ServiceContainer($services), new Config([], new \Componenta\Config\Environment([])));
    $sapi = SapiApp::createFromContainer($container);
    $worker = RoadRunnerApp::createFromContainer($container);

    $handled = [];
    foreach (['sapi' => $sapi, 'worker' => $worker] as $name => $app) {
        $app->pipe(new CallableMiddleware(static function () use (&$handled, $name): Response {
            $handled[] = $name;

            return new Response();
        }));
    }

    $sapi->run();
    $worker->run();
    expect($handled)->toBe(['sapi', 'worker']);
});

it('declares each integration service with its actual creation strategy', function (): void {
    $config = (new ConfigProvider())();
    $dependencies = $config['dependencies'];

    expect($config[HttpConfigKey::RUNTIME])->toBe(RoadRunnerConfigKey::HTTP_RUNTIME_SERVICE)
        ->and($dependencies['factories'][RoadRunnerConfigKey::HTTP_RUNTIME_SERVICE])->toBe(HttpRuntimeFactory::class)
        ->and($dependencies['aliases'] ?? [])->not->toHaveKey(DefaultAppFactory::class)
        ->and($dependencies['invokables'])->toBe([
            Psr7WorkerFactory::class,
            RequestResetterFactory::class,
        ])
        ->and($dependencies['factories'])->toHaveKeys([
            PSR7WorkerInterface::class,
            RequestResetterInterface::class,
            ResponsePreparer::class,
        ])
        ->and($dependencies)->not->toHaveKey('autowires')
        ->and($config['roadrunner']['http']['chunk_size'])->toBe(0)
        ->and($config['roadrunner']['http']['buffer_unknown_size'])->toBeFalse()
        ->and($config['roadrunner']['http']['max_buffer_bytes'])->toBe(67_108_864)
        ->and((require dirname(__DIR__) . '/resources/config/autoload/roadrunner.global.php')['roadrunner'])
        ->toBe($config['roadrunner']);
});

function expectRoadRunnerOutputUnchanged(Closure $check): void
{
    $server = $_SERVER;
    $baseline = ob_get_level();
    try {
        $_SERVER['RR_RELAY'] = 'pipes';
        $check();
        expect(ob_get_level())->toBe($baseline);
    } finally {
        $_SERVER = $server;
        while (ob_get_level() > $baseline) {
            ob_end_clean();
        }
    }
}

it('rejects invalid HTTP buffer limits before installing the transport', function (int $limit): void {
    $factory = new Psr17Factory();
    $container = new ContainerValue(
        new ServiceContainer([
            ServerRequestFactoryInterface::class => $factory,
            StreamFactoryInterface::class => $factory,
            UploadedFileFactoryInterface::class => $factory,
        ]),
        new Config(['roadrunner' => ['http' => ['max_buffer_bytes' => $limit]]], new Environment([])),
    );

    expectRoadRunnerOutputUnchanged(static function () use ($container): void {
        expect(fn () => (new Psr7WorkerFactory())($container))
            ->toThrow(InvalidArgumentException::class, 'RoadRunner response buffer limit must be positive.');
    });
})->with([0, -1]);

it('leaves output untouched when a required PSR-17 factory is missing', function (): void {
    $factory = new Psr17Factory();
    $container = new ContainerValue(
        new ServiceContainer([
            ServerRequestFactoryInterface::class => $factory,
            StreamFactoryInterface::class => $factory,
        ]),
        new Config([], new Environment([])),
    );

    expectRoadRunnerOutputUnchanged(static function () use ($container): void {
        expect(fn () => (new Psr7WorkerFactory())($container))
            ->toThrow(RuntimeException::class, UploadedFileFactoryInterface::class);
    });
});

it('does not install the transport when application initialization fails', function (): void {
    $psr17 = new Psr17Factory();
    $services = [
        ResponseFactoryInterface::class => $psr17,
        ServerRequestFactoryInterface::class => $psr17,
        StreamFactoryInterface::class => $psr17,
        UploadedFileFactoryInterface::class => $psr17,
        PipelineFactoryInterface::class => new PipelineFactory(),
        MiddlewareFactory::class => new MiddlewareFactory(new PassthroughMiddlewareResolver()),
    ];
    $composition = (new \Componenta\Config\ConfigFactory())->create(
        new Environment([]),
        new ConfigProvider(),
        static fn (): array => [
            'dependencies' => [
                'factories' => array_map(static fn (object $service): Closure => static fn () => $service, $services),
            ],
            'roadrunner' => ['resetters' => [RequestResetterInterface::class]],
        ],
    );
    $container = (new \Componenta\DI\ContainerFactory())->create($composition->config, $composition->dependencies);

    expectRoadRunnerOutputUnchanged(static function () use ($container): void {
        expect(fn () => RoadRunnerApp::createFromContainer($container))
            ->toThrow(function (\Componenta\DI\Exception\ResolutionException $failure): void {
                expect($failure->getPrevious())->toBeInstanceOf(InvalidArgumentException::class)
                    ->and($failure->getPrevious()->getMessage())->toContain('aggregate service');
            });
    });
});

it('uses the shared app factory regardless of provider merge order', function (): void {
    $app = (new AppConfigProvider())();
    $http = (new HttpConfigProvider())();
    $roadRunner = (new ConfigProvider())();

    foreach ([
        [$app, $http, $roadRunner],
        [$roadRunner, $app, $http],
    ] as $config) {
        $composition = (new \Componenta\Config\ConfigFactory())->create(new \Componenta\Config\Environment([]), ...array_map(static fn (array $value): Closure => static fn (): array => $value, $config));
        $container = (new \Componenta\DI\ContainerFactory())->create($composition->config, $composition->dependencies);

        expect($container->get(AppFactoryInterface::class))->toBeInstanceOf(DefaultAppFactory::class)
            ->and($container->get(HttpBootTargetAdapter::class))->toBeInstanceOf(HttpBootTargetAdapter::class);
    }
});

it('selects the HTTP runtime through DI for both provider orders', function (string $mode): void {
    $hadMode = array_key_exists('RR_MODE', $_SERVER);
    $previous = $_SERVER['RR_MODE'] ?? null;
    $_SERVER['RR_MODE'] = $mode;
    try {
        foreach ([
            [new AppConfigProvider(), new HttpConfigProvider(), new ConfigProvider()],
            [new ConfigProvider(), new AppConfigProvider(), new HttpConfigProvider()],
        ] as $providers) {
            $services = roadRunnerAppFactoryServices();
            $factories = array_map(static fn (object $entry): Closure => static fn (): object => $entry, $services);
            $inactive = $mode === 'http' ? SapiApp::class : PSR7WorkerInterface::class;
            $factories[$inactive] = static fn () => throw new LogicException('Inactive HTTP runtime was resolved.');
            $providers[] = static fn (): array => ['dependencies' => ['factories' => $factories]];
            $composition = (new \Componenta\Config\ConfigFactory())->create(new \Componenta\Config\Environment([]), ...$providers);
            $container = (new \Componenta\DI\ContainerFactory())->create($composition->config, $composition->dependencies);
            $app = $container->get(AppFactoryInterface::class)->createApp(Scope::HTTP, $container);
            expect($app)->toBeInstanceOf($mode === 'http' ? RoadRunnerApp::class : SapiApp::class);
            if ($mode === 'sapi') { expect($app)->toBe($services[SapiApp::class]); }
            $target = (new HttpBootTargetAdapter())->create($app, Scope::HTTP);
            expect($target)->toBeInstanceOf(HttpBootTargetInterface::class)
                ->not->toBe($app)
                ->not->toBeInstanceOf(AppInterface::class)
                ->and(is_callable([$target, 'run']))->toBeFalse();
        }
    } finally {
        if ($hadMode) { $_SERVER['RR_MODE'] = $previous; } else { unset($_SERVER['RR_MODE']); }
    }
})->with(['http', 'sapi']);

it('selects RoadRunner only inside an HTTP worker and encapsulates the application in its boot target', function (): void {
    $hadMode = array_key_exists('RR_MODE', $_SERVER);
    $mode = $_SERVER['RR_MODE'] ?? null;
    $_SERVER['RR_MODE'] = 'http';

    try {
        $app = (new HttpRuntimeFactory())(roadRunnerAppFactoryContainer());

        expect($app)->toBeInstanceOf(RoadRunnerApp::class)
            ->and((new HttpBootTargetAdapter())->create($app, Scope::HTTP))->not->toBe($app);
    } finally {
        if ($hadMode) {
            $_SERVER['RR_MODE'] = $mode;
        } else {
            unset($_SERVER['RR_MODE']);
        }
    }
});

it('preserves the standard SAPI HTTP app outside RoadRunner', function (): void {
    $hadMode = array_key_exists('RR_MODE', $_SERVER);
    $mode = $_SERVER['RR_MODE'] ?? null;
    $_SERVER['RR_MODE'] = 'sapi';

    try {
        $app = (new HttpRuntimeFactory())(roadRunnerAppFactoryContainer());
        $target = (new HttpBootTargetAdapter())->create($app, Scope::HTTP);

        expect($app)->toBeInstanceOf(SapiApp::class)
            ->and($target)->toBeInstanceOf(HttpBootTargetInterface::class);
    } finally {
        if ($hadMode) {
            $_SERVER['RR_MODE'] = $mode;
        } else {
            unset($_SERVER['RR_MODE']);
        }
    }
});
