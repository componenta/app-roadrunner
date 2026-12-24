<?php

declare(strict_types=1);

namespace Componenta\App\RoadRunner\Http;

use Componenta\Stdlib\Exception\StreamReadException;
use Componenta\Stdlib\Exception\StreamSizeLimitException;
use Componenta\Stdlib\Exception\StreamWriteException;
use Componenta\Stdlib\StreamReader;
use Componenta\Stdlib\StreamReadMode;
use Componenta\Stdlib\StreamWriter;
use Generator;
use InvalidArgumentException;
use LengthException;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Throwable;

/** @internal */
final readonly class ResponseBodyBuffer
{
    public const int DEFAULT_MAX_BYTES = 67_108_864;
    private const int MEMORY_BYTES = 2_097_152;
    private const int INLINE_BYTES = 65_536;

    public function __construct(
        private StreamFactoryInterface $streams,
        private int $maxBytes = self::DEFAULT_MAX_BYTES,
    ) {
        if ($maxBytes <= 0) {
            throw new InvalidArgumentException('RoadRunner response buffer limit must be positive.');
        }
    }

    /** Read the entire source before sending the first transport frame. */
    public function read(StreamInterface $source): StreamInterface|string
    {
        $size = null;
        if ($source->isSeekable()) {
            $source->rewind();
            $size = $source->getSize();
        }

        if ($size !== null && $size <= self::INLINE_BYTES) {
            $contents = '';
            foreach ($this->chunks($source, $size) as $chunk) {
                $contents .= $chunk;
            }

            return $contents;
        }

        return $this->copy($source, $size)[0];
    }

    /**
     * Copy from the current cursor and leave the result ready to read.
     * @return array{StreamInterface, int}
     */
    public function copy(StreamInterface $source, ?int $expected = null): array
    {
        $target = $this->streams->createStreamFromFile('php://temp/maxmemory:' . self::MEMORY_BYTES, 'w+b');

        try {
            $chunks = $this->chunks($source, $expected);
            foreach ($chunks as $chunk) {
                try {
                    StreamWriter::write($target, $chunk);
                } catch (StreamWriteException $failure) {
                    throw $failure->getPrevious() ?? new RuntimeException('Unable to buffer a RoadRunner response body.');
                }
            }
            $target->rewind();

            return [$target, $chunks->getReturn()];
        } catch (Throwable $failure) {
            $target->close();
            throw $failure;
        }
    }

    /** @return Generator<int, string, mixed, int> */
    private function chunks(StreamInterface $source, ?int $expected): Generator
    {
        if ($expected !== null && $expected > $this->maxBytes) {
            throw $this->limitExceeded();
        }

        $bytes = 0;
        try {
            $chunks = StreamReader::readChunks($source, maxBytes: $expected ?? $this->maxBytes, mode: StreamReadMode::Consume);
            foreach ($chunks as $chunk) {
                $bytes += strlen($chunk);
                yield $chunk;
            }
        } catch (StreamSizeLimitException $failure) {
            throw $expected === null
                ? $this->limitExceeded()
                : new RuntimeException('RoadRunner response stream size changed during transmission.', previous: $failure);
        } catch (StreamReadException $failure) {
            throw $failure->getPrevious() ?? $failure;
        }

        if ($expected !== null && $bytes !== $expected) {
            throw new RuntimeException('RoadRunner response stream size changed during transmission.');
        }

        return $bytes;
    }

    private function limitExceeded(): LengthException
    {
        return new LengthException(sprintf('RoadRunner response exceeds the buffer limit of %d bytes.', $this->maxBytes));
    }
}
