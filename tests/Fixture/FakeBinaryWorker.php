<?php

declare(strict_types=1);

namespace Componenta\App\RoadRunner\Tests\Fixture;

use Componenta\App\RoadRunner\Http\ResponseBodyBuffer;
use Componenta\App\RoadRunner\Worker\Psr7WorkerAdapter;
use Nyholm\Psr7\Factory\Psr17Factory;
use Spiral\RoadRunner\Http\PSR7Worker;
use Spiral\RoadRunner\Payload;
use Spiral\RoadRunner\WorkerInterface;

final class FakeBinaryWorker implements WorkerInterface
{
    public int $stopCalls = 0;
    public ?Payload $pending = null;
    /** @var list<Payload> */
    public array $responses = [];
    /** @var list<string> */
    public array $errors = [];

    public function adapter(int $chunkSize, int $maxBufferBytes = ResponseBodyBuffer::DEFAULT_MAX_BYTES): Psr7WorkerAdapter
    {
        $factory = new Psr17Factory();

        return new Psr7WorkerAdapter(
            new PSR7Worker($this, $factory, $factory, $factory),
            $chunkSize,
            new ResponseBodyBuffer($factory, $maxBufferBytes),
        );
    }

    public function waitPayload(): ?Payload { return null; }
    public function respond(Payload $payload): void { $this->responses[] = $payload; }
    public function error(string $error): void { $this->errors[] = $error; }
    public function stop(): void { ++$this->stopCalls; }
    public function hasPayload(?string $class = null): bool
    {
        return $this->pending !== null && ($class === null || $this->pending instanceof $class);
    }

    public function getPayload(?string $class = null): ?Payload
    {
        if (!$this->hasPayload($class)) {
            return null;
        }

        $payload = $this->pending;
        $this->pending = null;

        return $payload;
    }
}
