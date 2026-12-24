<?php

declare(strict_types=1);

use Componenta\App\RoadRunner\Tests\Fixture\FailingReadStream;
use Componenta\App\RoadRunner\Tests\Fixture\FakeBinaryWorker;
use Componenta\Stdlib\Exception\StreamReadException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Psr\Http\Message\StreamInterface;
use Spiral\RoadRunner\Http\Exception\StreamStoppedException;
use Spiral\RoadRunner\Message\Command\StreamStop;

it('acknowledges a client cancellation and can transmit a subsequent response', function (): void {
    $binary = new FakeBinaryWorker();
    $binary->pending = new StreamStop('');
    $worker = $binary->adapter(2);

    $worker->respond(new Response(200, [], 'abcdef'));

    expect($binary->responses)->toHaveCount(1)
        ->and($binary->responses[0]->body)->toBe('')
        ->and($binary->responses[0]->header)->toBe('');

    $binary->responses = [];
    $worker->respond(new Response(200, [], 'next'));

    expect(implode('', array_map(static fn ($payload): string => $payload->body, $binary->responses)))->toBe('next');
});

it('does not mistake a stream read exception for a client cancellation', function (): void {
    $binary = new FakeBinaryWorker();
    $worker = $binary->adapter(2);
    $stream = $this->createStub(StreamInterface::class);
    $stream->method('eof')->willReturn(false);
    $stream->method('read')->willThrowException(new StreamStoppedException());

    expect(fn () => $worker->respond(new Response(200, [], $stream)))
        ->toThrow(StreamStoppedException::class);
    expect($binary->responses)->toBe([]);
});

it('sends a fully buffered large response in bounded frames without changing its bytes', function (): void {
    $binary = new FakeBinaryWorker();
    $worker = $binary->adapter(0);
    $payload = str_repeat("abc\0", 600_000) . 'end';

    $worker->respond(new Response(200, [], $payload));

    $frames = array_column($binary->responses, 'body');
    expect(max(array_map('strlen', $frames)))->toBeLessThanOrEqual(65_536)
        ->and(implode('', $frames))->toBe($payload);
});

it('rejects a known oversized response before sending a frame in buffered mode', function (): void {
    $binary = new FakeBinaryWorker();
    $worker = $binary->adapter(0, maxBufferBytes: 3);

    expect(fn () => $worker->respond(new Response(200, [], 'abcd')))
        ->toThrow(LengthException::class, 'RoadRunner response exceeds the buffer limit of 3 bytes.');
    expect($binary->responses)->toBe([]);
});

it('does not send a prefix if buffering a large source fails after the first block', function (): void {
    $binary = new FakeBinaryWorker();
    $worker = $binary->adapter(0);

    expect(fn () => $worker->respond(new Response(200, [], new FailingReadStream(3_000_000))))
        ->toThrow(RuntimeException::class, 'intentional stream read failure');
    expect($binary->responses)->toBe([]);
});

it('bounds a buffered read even if the source reports a smaller size', function (): void {
    $binary = new FakeBinaryWorker();
    $worker = $binary->adapter(0);
    $body = (new Psr17Factory())->createStream('abcdef');
    $stream = $this->createStub(StreamInterface::class);
    $stream->method('isSeekable')->willReturn(true);
    $stream->method('isReadable')->willReturn(true);
    $stream->method('getSize')->willReturn(3);
    $stream->method('read')->willReturnCallback($body->read(...));
    $stream->method('eof')->willReturnCallback($body->eof(...));
    $stream->method('getContents')->willReturnCallback($body->getContents(...));

    expect(fn () => $worker->respond(new Response(200, [], $stream)))
        ->toThrow(RuntimeException::class, 'RoadRunner response stream size changed during transmission.');
    expect($body->tell())->toBe(4)
        ->and($binary->responses)->toBe([]);
});

it('rejects a buffered read that returns fewer or more bytes than the stream size', function (string $contents): void {
    $binary = new FakeBinaryWorker();
    $worker = $binary->adapter(0);
    $stream = $this->createStub(StreamInterface::class);
    $stream->method('isSeekable')->willReturn(true);
    $stream->method('getSize')->willReturn(3);
    $body = (new Psr17Factory())->createStream($contents);
    $stream->method('isReadable')->willReturn(true);
    $stream->method('read')->willReturnCallback($body->read(...));
    $stream->method('eof')->willReturnCallback($body->eof(...));

    expect(fn () => $worker->respond(new Response(200, [], $stream)))
        ->toThrow(RuntimeException::class, 'RoadRunner response stream size changed during transmission.');
    expect($binary->responses)->toBe([]);
})->with(['ab', 'abcd']);

it('rejects an incomplete buffered read with unknown size', function (): void {
    $binary = new FakeBinaryWorker();
    $worker = $binary->adapter(0);
    $stream = $this->createStub(StreamInterface::class);
    $stream->method('isSeekable')->willReturn(true);
    $stream->method('getSize')->willReturn(null);
    $stream->method('isReadable')->willReturn(true);
    $stream->method('read')->willReturn('ab', '');
    $stream->method('eof')->willReturn(false);

    expect(fn () => $worker->respond(new Response(200, [], $stream)))
        ->toThrow(StreamReadException::class, 'Stream read made no progress before EOF.');
    expect($binary->responses)->toBe([]);
});

it('rejects an early EOF in a chunked response with a known size', function (): void {
    $binary = new FakeBinaryWorker();
    $worker = $binary->adapter(2);
    $stream = $this->createStub(StreamInterface::class);
    $stream->method('getSize')->willReturn(3);
    $stream->method('eof')->willReturn(false, true);
    $stream->method('read')->willReturn('ab');

    expect(fn () => $worker->respond(new Response(200, [], $stream)))
        ->toThrow(RuntimeException::class, 'RoadRunner response stream size changed during transmission.');
    expect($binary->responses)->toBe([]);
});

it('does not send bytes exceeding a known streamed body size', function (): void {
    $binary = new FakeBinaryWorker();
    $worker = $binary->adapter(2);
    $stream = $this->createStub(StreamInterface::class);
    $stream->method('getSize')->willReturn(3);
    $stream->method('eof')->willReturn(false);
    $stream->method('read')->willReturn('ab', 'cd');

    expect(fn () => $worker->respond(new Response(200, [], $stream)))
        ->toThrow(RuntimeException::class, 'RoadRunner response stream size changed during transmission.');
    expect(implode('', array_map(static fn ($payload): string => $payload->body, $binary->responses)))->toBe('ab');
});
