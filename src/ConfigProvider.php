<?php

declare(strict_types=1);

namespace Componenta\App\RoadRunner;

use Componenta\App\Server\ConfigKey as HttpConfigKey;
use Componenta\App\RoadRunner\Http\ResponseBodyBuffer;
use Componenta\App\RoadRunner\Http\ResponsePreparer;
use Componenta\App\RoadRunner\Reset\RequestResetterFactory;
use Componenta\App\RoadRunner\Reset\RequestResetterInterface;
use Componenta\App\RoadRunner\Worker\Psr7WorkerFactory;
use Componenta\Config\ConfigPath;
use Componenta\Config\ConfigProvider as BaseConfigProvider;
use Componenta\Config\ContainerValue;
use Psr\Http\Message\StreamFactoryInterface;
use Spiral\RoadRunner\Http\PSR7WorkerInterface;

final class ConfigProvider extends BaseConfigProvider
{
    protected function getFactories(): array
    {
        return [
            ConfigKey::HTTP_RUNTIME_SERVICE => HttpRuntimeFactory::class,
            PSR7WorkerInterface::class => Psr7WorkerFactory::class,
            RequestResetterInterface::class => RequestResetterFactory::class,
            ResponsePreparer::class => static fn (ContainerValue $container): ResponsePreparer => new ResponsePreparer(
                $container->service(StreamFactoryInterface::class),
                $container->config->bool(new ConfigPath(ConfigKey::HTTP_BUFFER_UNKNOWN_SIZE), false),
                $container->config->int(new ConfigPath(ConfigKey::HTTP_MAX_BUFFER_BYTES), ResponseBodyBuffer::DEFAULT_MAX_BYTES),
            ),
        ];
    }

    protected function getInvokables(): array
    {
        return [
            Psr7WorkerFactory::class,
            RequestResetterFactory::class,
        ];
    }

    /** @return array<string, mixed> */
    protected function getConfig(): array
    {
        return [
            HttpConfigKey::RUNTIME => ConfigKey::HTTP_RUNTIME_SERVICE,
            ConfigKey::ROOT => [
                'http' => [
                    'chunk_size' => 0,
                    'buffer_unknown_size' => false,
                    'max_buffer_bytes' => ResponseBodyBuffer::DEFAULT_MAX_BYTES,
                ],
                'worker' => ['intercept_side_effects' => true],
                'resetters' => [],
            ],
        ];
    }
}
