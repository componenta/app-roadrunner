<?php

declare(strict_types=1);

namespace Componenta\App\RoadRunner\Worker;

use Componenta\App\RoadRunner\Http\ResponseBodyBuffer;
use Generator;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Spiral\RoadRunner\Http\Exception\StreamStoppedException;
use Spiral\RoadRunner\Http\PSR7Worker;
use Spiral\RoadRunner\Http\PSR7WorkerInterface;
use Spiral\RoadRunner\WorkerInterface;
use Throwable;

/**
 * Uses the public HTTP transport API rather than PSR7Worker's internal chunkSize.
 * @internal
 */
final readonly class Psr7WorkerAdapter implements PSR7WorkerInterface
{
    private const int BUFFERED_FRAME_BYTES = 65_536;

    public function __construct(
        private PSR7Worker $worker,
        private int $chunkSize,
        private ResponseBodyBuffer $buffer,
    ) {
        if ($chunkSize < 0) {
            throw new InvalidArgumentException('RoadRunner HTTP chunk size must not be negative.');
        }
    }

    public function getWorker(): WorkerInterface
    {
        return $this->worker->getWorker();
    }

    public function waitRequest(): ?ServerRequestInterface
    {
        return $this->worker->waitRequest();
    }

    public function respond(ResponseInterface $response): void
    {
        $http = $this->worker->getHttpWorker();
        $status = $response->getStatusCode();

        if ($status < 200) {
            $http->respond($status, '', $response->getHeaders());
            return;
        }

        $body = $response->getBody();
        $chunkSize = $this->chunkSize;
        if ($chunkSize === 0) {
            $body = $this->buffer->read($body);
            if (is_string($body)) {
                $http->respond($status, $body, $response->getHeaders());
                return;
            }

            // The source is fully verified. Limit the size of each transport frame.
            $chunkSize = self::BUFFERED_FRAME_BYTES;
        }

        $failure = null;
        $http->respond(
            $status,
            $this->chunks($body, $chunkSize, $failure),
            $response->getHeaders(),
        );

        // RoadRunner HTTP may close a stream after a generator exception
        // without propagating it. Do not silently reuse a failed worker.
        if ($failure !== null) {
            throw $failure;
        }
    }

    private function verifySize(int $expected, int $actual): void
    {
        if ($expected !== $actual) {
            throw new RuntimeException('RoadRunner response stream size changed during transmission.');
        }
    }

    /**
     * Stream reads can change EOF without changing the stream object.
     * @phpstan-impure
     */
    private function isAtEnd(StreamInterface $body): bool
    {
        return $body->eof();
    }

    /** @return Generator<int, string, mixed, string> */
    private function chunks(StreamInterface $body, int $chunkSize, ?Throwable &$failure): Generator
    {
        try {
            $body->rewind();
            $size = $body->getSize();
            $readBytes = 0;
            while (!$body->eof()) {
                $chunk = $body->read($chunkSize);

                if ($chunk === '') {
                    if (!$this->isAtEnd($body)) {
                        throw new RuntimeException('RoadRunner response stream made no progress before EOF.');
                    }

                    break;
                }

                $readBytes += strlen($chunk);
                if ($size !== null && $readBytes > $size) {
                    throw new RuntimeException('RoadRunner response stream size changed during transmission.');
                }

                if ($this->isAtEnd($body)) {
                    if ($size !== null) {
                        $this->verifySize($size, $readBytes);
                    }

                    return $chunk;
                }

                try {
                    yield $chunk;
                } catch (StreamStoppedException) {
                    // HttpWorker injects cancellation at the suspended yield
                    // and acknowledges the stop after the generator returns.
                    return '';
                }
            }

            if ($size !== null) {
                $this->verifySize($size, $readBytes);
            }

            return '';
        } catch (Throwable $exception) {
            $failure = $exception;
            throw $exception;
        }
    }
}
