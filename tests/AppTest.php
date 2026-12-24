<?php

declare(strict_types=1);

use Componenta\App\Exception\MiddlewarePipeException;
use Componenta\App\RoadRunner\App;
use Componenta\App\RoadRunner\Http\ResponsePreparer;
use Componenta\App\RoadRunner\Reset\RequestResetterInterface;
use Componenta\App\RoadRunner\Tests\Fixture\CallableMiddleware;
use Componenta\App\RoadRunner\Tests\Fixture\CountingResetter;
use Componenta\App\RoadRunner\Tests\Fixture\FakePipelineFactory;
use Componenta\App\RoadRunner\Tests\Fixture\FakePsr7Worker;
use Componenta\App\RoadRunner\Tests\Fixture\NonSeekableStream;
use Componenta\App\RoadRunner\Tests\Fixture\PassthroughMiddlewareResolver;
use Componenta\App\RoadRunner\Tests\Fixture\ThrowingSizeStream;
use Componenta\Http\Middleware\Exception\MiddlewareResolutionExceptionInterface;
use Componenta\Http\Middleware\MiddlewareFactory;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Spiral\RoadRunner\Http\PSR7WorkerInterface;

function makeRoadRunnerApp(
    FakePsr7Worker $worker,
    FakePipelineFactory $pipelineFactory,
    RequestResetterInterface $resetter,
): App {
    $psr17 = new Psr17Factory();

    return new App(
        $worker,
        $psr17,
        $pipelineFactory,
        new MiddlewareFactory(new PassthroughMiddlewareResolver()),
        new ResponsePreparer($psr17),
        $resetter,
    );
}

it('handles multiple requests with one pipeline and resets after every request', function (): void {
    $worker = new FakePsr7Worker([
        new ServerRequest('GET', '/first'),
        new ServerRequest('GET', '/second'),
        null,
    ]);
    $resetter = new CountingResetter();
    $pipelineFactory = new FakePipelineFactory(
        static fn ($request): Response => new Response(200, [], $request->getUri()->getPath()),
    );

    $app = makeRoadRunnerApp($worker, $pipelineFactory, $resetter);

    expect($app->run())->toBeNull()
        ->and($resetter->resetCalls)->toBe(2)
        ->and($pipelineFactory->createCalls)->toBe(1)
        ->and(array_map(static fn ($response): string => (string) $response->getBody(), $worker->responses))
        ->toBe(['/first', '/second']);
});

it('sorts middleware by priority while preserving insertion order', function (): void {
    $worker = new FakePsr7Worker([null]);
    $pipelineFactory = new FakePipelineFactory(static fn (): Response => new Response());
    $app = makeRoadRunnerApp($worker, $pipelineFactory, new CountingResetter());

    $low = new CallableMiddleware(static fn ($request, $handler) => $handler->handle($request));
    $highFirst = new CallableMiddleware(static fn ($request, $handler) => $handler->handle($request));
    $highSecond = new CallableMiddleware(static fn ($request, $handler) => $handler->handle($request));

    $app->pipe($low, 0);
    $app->pipe($highFirst, 100);
    $app->pipe($highSecond, 100);
    $app->run();

    expect($pipelineFactory->middlewares)->toBe([$highFirst, $highSecond, $low]);
});

it('reports the declared middleware type and original pipe call site on resolution failure', function (): void {
    $app = makeRoadRunnerApp(
        new FakePsr7Worker([null]),
        new FakePipelineFactory(static fn (): Response => new Response()),
        new CountingResetter(),
    );

    try {
        $line = __LINE__ + 1;
        $app->pipe(middleware: 42, priority: PHP_INT_MAX);
        $this->fail('The invalid middleware definition should fail.');
    } catch (MiddlewarePipeException $exception) {
        expect($exception->definitionType)->toBe('int')
            ->and($exception->getPrevious())->toBeInstanceOf(MiddlewareResolutionExceptionInterface::class)
            ->and($exception->getFile())->toBe(__FILE__)
            ->and($exception->getLine())->toBe($line)
            ->and($exception->getMessage())->toContain('int', __FILE__, "line $line");
    }
});

it('keeps a later registration behind earlier middleware at the same priority on the next worker run', function (): void {
    $worker = new FakePsr7Worker([null, null]);
    $pipelineFactory = new FakePipelineFactory(static fn (): Response => new Response());
    $app = makeRoadRunnerApp($worker, $pipelineFactory, new CountingResetter());

    $lower = new CallableMiddleware(static fn ($request, $handler) => $handler->handle($request));
    $first = new CallableMiddleware(static fn ($request, $handler) => $handler->handle($request));
    $second = new CallableMiddleware(static fn ($request, $handler) => $handler->handle($request));

    $app->pipe($lower, PHP_INT_MAX - 1);
    $app->pipe($first, PHP_INT_MAX);
    $app->run();
    expect($pipelineFactory->middlewares)->toBe([$first, $lower]);

    $app->pipe($second, PHP_INT_MAX);
    $app->run();

    expect($pipelineFactory->middlewares)->toBe([$first, $second, $lower]);
});

it('returns a generic 500 and still resets request state', function (): void {
    $worker = new FakePsr7Worker([new ServerRequest('GET', '/broken'), null]);
    $resetter = new CountingResetter();
    $app = makeRoadRunnerApp(
        $worker,
        new FakePipelineFactory(static fn (): never => throw new RuntimeException('secret failure')),
        $resetter,
    );

    expect($app->run())->toBeNull()
        ->and($worker->responses)->toHaveCount(1)
        ->and($worker->responses[0]->getStatusCode())->toBe(500)
        ->and((string) $worker->responses[0]->getBody())->toBe('')
        ->and($resetter->resetCalls)->toBe(1);
});

it('returns 400 after malformed input and resets state', function (): void {
    $worker = new FakePsr7Worker([new JsonException('bad payload'), null]);
    $resetter = new CountingResetter();
    $app = makeRoadRunnerApp(
        $worker,
        new FakePipelineFactory(static fn (): Response => new Response()),
        $resetter,
    );

    expect($app->run())->toBeNull()
        ->and($worker->responses)->toHaveCount(1)
        ->and($worker->responses[0]->getStatusCode())->toBe(400)
        ->and($resetter->resetCalls)->toBe(1);
});

it('cleans up exactly once if releasing a sent 400 response fails', function (): void {
    $baseline = ob_get_level();
    $server = $_SERVER;
    $resetter = new CountingResetter();
    $psr17 = new Psr17Factory();
    // The transport releases the response after writing it. Keep only the status.
    $worker = new class implements PSR7WorkerInterface {
        public array $statuses = [];

        public function waitRequest(): ?ServerRequestInterface
        {
            if ($this->statuses !== []) {
                return null;
            }
            $_SERVER['RR_BAD_REQUEST'] = 'temporary';
            ob_start();
            throw new InvalidArgumentException('bad request');
        }

        public function respond(ResponseInterface $response): void
        {
            $this->statuses[] = $response->getStatusCode();
        }

        public function getWorker(): \Spiral\RoadRunner\WorkerInterface
        {
            throw new LogicException('unexpected transport access');
        }
    };
    $responses = new class implements ResponseFactoryInterface {
        public function createResponse(int $code = 200, string $reasonPhrase = ''): ResponseInterface
        {
            $stream = new NonSeekableStream(
                (new Psr17Factory())->createStream(),
                static fn (): never => throw new RuntimeException('release failed'),
            );

            return new Response($code, [], $stream);
        }
    };
    $app = new App(
        $worker,
        $responses,
        new FakePipelineFactory(static fn (): never => throw new LogicException('unexpected request')),
        new MiddlewareFactory(new PassthroughMiddlewareResolver()),
        new ResponsePreparer($psr17),
        $resetter,
    );

    try {
        expect($app->run())->toBe(1)
            ->and($worker->statuses)->toBe([400])
            ->and($resetter->resetCalls)->toBe(1)
            ->and(ob_get_level())->toBe($baseline)
            ->and($_SERVER)->toBe($server);
    } finally {
        while (ob_get_level() > $baseline) {
            ob_end_clean();
        }
        $_SERVER = $server;
    }
});

it('terminates a dirty worker after reset failure', function (): void {
    $worker = new FakePsr7Worker([new ServerRequest('GET', '/'), null]);
    $resetter = new CountingResetter();
    $resetter->failReset = true;
    $app = makeRoadRunnerApp(
        $worker,
        new FakePipelineFactory(static fn (): Response => new Response()),
        $resetter,
    );

    expect($app->run())->toBe(1)
        ->and($worker->binaryWorker()->stopCalls)->toBe(0);
});

it('terminates after a response transport failure but still resets', function (): void {
    $worker = new FakePsr7Worker([new ServerRequest('GET', '/')]);
    $worker->failResponse = true;
    $resetter = new CountingResetter();
    $app = makeRoadRunnerApp(
        $worker,
        new FakePipelineFactory(static fn (): Response => new Response()),
        $resetter,
    );

    expect($app->run())->toBe(1)
        ->and($resetter->resetCalls)->toBe(1);
});

it('falls back to a generic 500 after response preparation fails', function (): void {
    $resource = fopen('php://temp', 'r+');
    fwrite($resource, 'broken');
    rewind($resource);
    $brokenBody = new ThrowingSizeStream(Nyholm\Psr7\Stream::create($resource));

    $calls = 0;
    $worker = new FakePsr7Worker([
        new ServerRequest('GET', '/broken-response'),
        new ServerRequest('GET', '/healthy-response'),
        null,
    ]);
    $resetter = new CountingResetter();
    $app = makeRoadRunnerApp(
        $worker,
        new FakePipelineFactory(static function () use (&$calls, $brokenBody): Response {
            ++$calls;

            return $calls === 1
                ? new Response(200, [], $brokenBody)
                : new Response(200, [], 'healthy');
        }),
        $resetter,
    );

    expect($app->run())->toBeNull()
        ->and($worker->responses[0]->getStatusCode())->toBe(500)
        ->and((string) $worker->responses[1]->getBody())->toBe('healthy')
        ->and($resetter->resetCalls)->toBe(2);
});

it('rejects an informational response as the only response and reuses the clean worker', function (int $status): void {
    $worker = new FakePsr7Worker([
        new ServerRequest('GET', '/interim'),
        new ServerRequest('GET', '/next'),
        null,
    ]);
    $resetter = new CountingResetter();
    $app = makeRoadRunnerApp(
        $worker,
        new FakePipelineFactory(static fn (ServerRequest $request): Response =>
            $request->getUri()->getPath() === '/interim'
                ? new Response($status)
                : new Response(200, [], 'next')),
        $resetter,
    );

    expect($app->run())->toBeNull()
        ->and(array_map(static fn ($response): int => $response->getStatusCode(), $worker->responses))->toBe([500, 200])
        ->and((string) $worker->responses[0]->getBody())->toBe('')
        ->and((string) $worker->responses[1]->getBody())->toBe('next')
        ->and($resetter->resetCalls)->toBe(2);
})->with([100, 101, 102, 103, 199]);

it('closes output buffers opened by a request', function (): void {
    $baseline = ob_get_level();
    $worker = new FakePsr7Worker([new ServerRequest('GET', '/'), null]);
    $app = makeRoadRunnerApp(
        $worker,
        new FakePipelineFactory(static function (): Response {
            ob_start();
            echo 'request output';

            return new Response();
        }),
        new CountingResetter(),
    );

    try {
        expect($app->run())->toBeNull()
            ->and(ob_get_level())->toBe($baseline);
    } finally {
        while (ob_get_level() > $baseline) {
            ob_end_clean();
        }
    }
});

it('discards remaining request buffers after a removable output handler throws', function (): void {
    $baseline = ob_get_level();
    $worker = new FakePsr7Worker([new ServerRequest('GET', '/'), new ServerRequest('GET', '/next')]);
    $resetter = new CountingResetter();
    $app = makeRoadRunnerApp(
        $worker,
        new FakePipelineFactory(static function (): Response {
            ob_start();
            echo 'outer request output';
            ob_start(static fn (): never => throw new RuntimeException('buffer handler failed'));

            return new Response();
        }),
        $resetter,
    );

    try {
        expect($app->run())->toBe(1)
            ->and(ob_get_level())->toBe($baseline)
            ->and($resetter->resetCalls)->toBe(1)
            ->and($worker->responses)->toHaveCount(1);
    } finally {
        while (ob_get_level() > $baseline) {
            ob_end_clean();
        }
    }
});

it('does not respond or reuse the worker after an unexpected receive failure', function (): void {
    $worker = new FakePsr7Worker([
        new RuntimeException('relay read failed'),
        new ServerRequest('GET', '/must-not-run'),
        null,
    ]);
    $resetter = new CountingResetter();
    $app = makeRoadRunnerApp(
        $worker,
        new FakePipelineFactory(static fn (): never => throw new LogicException('unexpected request')),
        $resetter,
    );

    expect($app->run())->toBe(1)
        ->and($worker->responses)->toBe([])
        ->and($resetter->resetCalls)->toBe(1);
});

it('continues after invalid request data when the response and cleanup succeed', function (): void {
    $worker = new FakePsr7Worker([
        new InvalidArgumentException('invalid request'),
        new ServerRequest('GET', '/next'),
        null,
    ]);
    $resetter = new CountingResetter();
    $app = makeRoadRunnerApp(
        $worker,
        new FakePipelineFactory(static fn (): Response => new Response(200, [], 'ok')),
        $resetter,
    );

    expect($app->run())->toBeNull()
        ->and(array_map(static fn ($response): int => $response->getStatusCode(), $worker->responses))
        ->toBe([400, 200])
        ->and($resetter->resetCalls)->toBe(2);
});

it('discards a worker whose persistent output buffer has been replaced', function (): void {
    $baseline = ob_get_level();
    ob_start();
    $worker = new FakePsr7Worker([new ServerRequest('GET', '/'), null]);
    $app = makeRoadRunnerApp(
        $worker,
        new FakePipelineFactory(static function (): Response {
            ob_end_clean();
            ob_start(static fn (string $chunk): string => $chunk);

            return new Response();
        }),
        new CountingResetter(),
    );

    try {
        expect($app->run())->toBe(1);
    } finally {
        while (ob_get_level() > $baseline) {
            ob_end_clean();
        }
    }
});

it('reports each cleanup failure before discarding the worker', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'rr-log-');
    $previous = ini_get('error_log');
    ini_set('error_log', $path);

    try {
        $resetter = new \Componenta\App\RoadRunner\Reset\CompositeRequestResetter([
            new class implements \Componenta\App\RoadRunner\Reset\RequestResetterInterface {
                public function reset(): void { throw new RuntimeException('first-cleanup-failure'); }
            },
            new class implements \Componenta\App\RoadRunner\Reset\RequestResetterInterface {
                public function reset(): void { throw new RuntimeException('second-cleanup-failure'); }
            },
        ]);
        $app = makeRoadRunnerApp(
            new FakePsr7Worker([new ServerRequest('GET', '/'), null]),
            new FakePipelineFactory(static fn (): Response => new Response()),
            $resetter,
        );

        expect($app->run())->toBe(1)
            ->and(file_get_contents($path))->toContain('first-cleanup-failure', 'second-cleanup-failure');
    } finally {
        ini_set('error_log', (string) $previous);
        unlink($path);
    }
});

it('restores the boot-time server state between requests and on worker exit', function (): void {
    $previous = $_SERVER;
    $_SERVER['RR_TEST_BASELINE'] = 'boot';
    unset($_SERVER['RR_TEST_REQUEST']);
    $seen = [];
    $app = makeRoadRunnerApp(
        new FakePsr7Worker([
            new ServerRequest('GET', '/first'),
            new ServerRequest('GET', '/second'),
            null,
        ]),
        new FakePipelineFactory(static function () use (&$seen): Response {
            $seen[] = [$_SERVER['RR_TEST_BASELINE'], $_SERVER['RR_TEST_REQUEST'] ?? null];
            $_SERVER['RR_TEST_BASELINE'] = 'changed';
            $_SERVER['RR_TEST_REQUEST'] = 'request-secret';

            return new Response();
        }),
        new CountingResetter(),
    );

    try {
        expect($app->run())->toBeNull()
            ->and($seen)->toBe([['boot', null], ['boot', null]])
            ->and($_SERVER['RR_TEST_BASELINE'])->toBe('boot')
            ->and($_SERVER)->not->toHaveKey('RR_TEST_REQUEST');
    } finally {
        $_SERVER = $previous;
        \Spiral\RoadRunner\Http\GlobalState::cacheServerVars();
    }
});

it('cleans up and discards the worker when releasing a request throws', function (): void {
    $worker = new FakePsr7Worker([
        (new ServerRequest('GET', '/first'))->withAttribute('destructor', new class {
            public function __destruct()
            {
                throw new RuntimeException('request destructor failed');
            }
        }),
        new ServerRequest('GET', '/must-not-run'),
        null,
    ]);
    $resetter = new CountingResetter();
    $app = makeRoadRunnerApp(
        $worker,
        new FakePipelineFactory(static fn (): Response => new Response(200, [], 'ok')),
        $resetter,
    );

    expect($app->run())->toBe(1)
        ->and($worker->responses)->toHaveCount(1)
        ->and((string) $worker->responses[0]->getBody())->toBe('ok')
        ->and($resetter->resetCalls)->toBe(1);
});
