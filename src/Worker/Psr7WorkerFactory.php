<?php

declare(strict_types=1);

namespace Componenta\App\RoadRunner\Worker;

use Componenta\App\RoadRunner\ConfigKey;
use Componenta\App\RoadRunner\Http\ResponseBodyBuffer;
use Componenta\Config\ConfigPath;
use Componenta\Config\ContainerValue;
use InvalidArgumentException;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Spiral\RoadRunner\Http\PSR7Worker;
use Spiral\RoadRunner\Http\PSR7WorkerInterface;
use Spiral\RoadRunner\Worker;

final readonly class Psr7WorkerFactory
{
    public function __invoke(ContainerValue $container): PSR7WorkerInterface
    {
        $config = $container->config;
        $chunkSize = $config->int(new ConfigPath(ConfigKey::HTTP_CHUNK_SIZE), 0);

        if ($chunkSize < 0) {
            throw new InvalidArgumentException(sprintf(
                'RoadRunner HTTP chunk size must be greater than or equal to zero, %d given.',
                $chunkSize,
            ));
        }

        $intercept = $config->bool(new ConfigPath(ConfigKey::WORKER_INTERCEPT_SIDE_EFFECTS), true);
        $requests = $container->service(ServerRequestFactoryInterface::class);
        $streams = $container->service(StreamFactoryInterface::class);
        $uploads = $container->service(UploadedFileFactoryInterface::class);

        $buffer = new ResponseBodyBuffer(
            $streams,
            $config->int(new ConfigPath(ConfigKey::HTTP_MAX_BUFFER_BYTES), ResponseBodyBuffer::DEFAULT_MAX_BYTES),
        );

        // Creating the worker installs process-wide output handlers.
        $worker = Worker::create(interceptSideEffects: $intercept);

        return new Psr7WorkerAdapter(new PSR7Worker($worker, $requests, $streams, $uploads), $chunkSize, $buffer);
    }
}
