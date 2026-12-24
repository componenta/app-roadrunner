<?php

declare(strict_types=1);

namespace Componenta\App\RoadRunner;

use Componenta\App\RoadRunner\Http\ResponsePreparer;
use Componenta\App\RoadRunner\Reset\RequestResetterInterface;
use Componenta\App\RoadRunner\Reset\ResetFailedException;
use Componenta\App\Server\HttpApplicationInterface;
use Componenta\App\Server\RegistersMiddleware;
use Componenta\Config\ContainerValue;
use Componenta\Http\Middleware\MiddlewareFactory;
use Componenta\Http\Middleware\PipelineFactoryInterface;
use Componenta\Http\Middleware\PipelineInterface;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Spiral\RoadRunner\Http\GlobalState;
use Spiral\RoadRunner\Http\PSR7WorkerInterface;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Throwable;

final class App implements HttpApplicationInterface
{
    use RegistersMiddleware;

    public function __construct(
        private readonly PSR7WorkerInterface $worker,
        private readonly ResponseFactoryInterface $responseFactory,
        private readonly PipelineFactoryInterface $pipelineFactory,
        private readonly MiddlewareFactory $middlewareFactory,
        private readonly ResponsePreparer $responsePreparer,
        private readonly RequestResetterInterface $resetter,
    ) {}

    public function run(): ?int
    {
        $pipeline = $this->pipelineFactory->createMiddlewarePipeline($this->orderedMiddleware());

        $outputBuffers = $this->outputBufferSignature();

        // GlobalState is loaded while the container is assembled. Refresh its
        // baseline after all Componenta bootloaders have finished.
        $serverBaseline = $_SERVER;
        GlobalState::cacheServerVars();

        while (true) {
            $request = $response = null;
            $terminate = $stopped = false;

            try {
                try {
                    $request = $this->worker->waitRequest();
                } catch (JsonException | InvalidArgumentException $exception) {
                    // Only decoding and PSR-7 validation failures have a pending request.
                    $this->report($exception);
                    unset($exception);
                    $response = $this->responseFactory->createResponse(400, 'Bad Request');
                }

                if ($request !== null) {
                    $response = $this->prepareResponse($request, $pipeline);
                } elseif ($response === null) {
                    // Normal worker stop. No request was received to reset.
                    $stopped = true;
                    return null;
                }

                $this->worker->respond($response);
            } catch (Throwable $exception) {
                // There may be no pending request, or a reply may already be on the wire.
                // Never send another frame on this path.
                $this->report($exception);
                $terminate = true;
            } finally {
                if ($stopped) {
                    $_SERVER = $serverBaseline;
                } else {
                    if (isset($exception)) {
                        $this->releaseSafely($exception);
                    }
                    if (!$this->releaseSafely($request)) {
                        $terminate = true;
                    }
                    if (!$this->releaseSafely($response)) {
                        $terminate = true;
                    }
                    if (!$this->resetSafely($outputBuffers, $serverBaseline)) {
                        $terminate = true;
                    }
                }
            }

            if ($terminate) {
                return 1;
            }
        }
    }

    /**
     * @throws NotFoundExceptionInterface
     * @throws ContainerExceptionInterface
     */
    public static function createFromContainer(ContainerValue $container): self
    {
        return new self(
            responseFactory: $container->service(ResponseFactoryInterface::class),
            pipelineFactory: $container->service(PipelineFactoryInterface::class),
            middlewareFactory: $container->service(MiddlewareFactory::class),
            responsePreparer: $container->service(ResponsePreparer::class),
            resetter: $container->service(RequestResetterInterface::class),
            // Start the transport only after application dependencies have resolved.
            worker: $container->service(PSR7WorkerInterface::class),
        );
    }

    private function releaseSafely(?object &$value): bool
    {
        try {
            // Releasing the last reference may invoke arbitrary user code.
            $value = null;
            return true;
        } catch (Throwable $exception) { // @phpstan-ignore catch.neverThrown (PHP destructors can throw.)
            $this->report($exception);
            return false;
        }
    }

    private function prepareResponse(
        ServerRequestInterface $request,
        PipelineInterface $pipeline,
    ): ResponseInterface {
        try {
            $response = $pipeline->handle($request);
            if ($response->getStatusCode() < 200) {
                throw new InvalidArgumentException('The HTTP application must return a final response.');
            }

            return $this->responsePreparer->prepare($request, $response);
        } catch (Throwable $exception) {
            // Nothing has been sent yet. A clean worker can serve the next request.
            $this->report($exception);
            return $this->responseFactory->createResponse(500, 'Internal Server Error');
        }
    }

    /**
     * @param list<array{name: string, type: int, flags: int, level: int, chunk_size: int}> $outputBuffers
     * @param array<array-key, mixed> $serverBaseline
     */
    private function resetSafely(array $outputBuffers, array $serverBaseline): bool
    {
        $outputBufferLevel = count($outputBuffers);
        $clean = true;

        try {
            $this->resetter->reset();
        } catch (Throwable $exception) {
            $this->report($exception);
            $clean = false;
        }

        while (($level = ob_get_level()) > $outputBufferLevel) {
            try {
                if (!ob_end_clean()) {
                    throw new RuntimeException('Unable to close a request output buffer.');
                }
            } catch (Throwable $exception) {
                $this->report($exception);
                $clean = false;

                // A throwing handler can still remove its buffer. Continue
                // cleaning lower request buffers as long as the level falls.
                if (ob_get_level() >= $level) {
                    break;
                }
            }
        }

        if ($this->outputBufferSignature() !== $outputBuffers) {
            $this->report(new RuntimeException('A request changed a persistent worker output buffer.'));
            $clean = false;
        }

        $_SERVER = $serverBaseline;

        return $clean;
    }

    /**
     * Buffer contents and runtime flags may legitimately change on writes.
     * The signature detects structural changes, not replacement by an identical
     * handler. The entry point independently protects the transport guard.
     *
     * @return list<array{name: string, type: int, flags: int, level: int, chunk_size: int}>
     */
    private function outputBufferSignature(): array
    {
        /** @var list<array{name: string, type: int, flags: int, level: int, chunk_size: int, buffer_size: int, buffer_used: int}> $buffers */
        $buffers = ob_get_status(true);
        $signature = [];

        foreach ($buffers as $buffer) {
            $signature[] = [
                'name' => $buffer['name'],
                'type' => $buffer['type'],
                'flags' => $buffer['flags'] & PHP_OUTPUT_HANDLER_STDFLAGS,
                'level' => $buffer['level'],
                'chunk_size' => $buffer['chunk_size'],
            ];
        }

        return $signature;
    }

    private function report(Throwable $exception): void
    {
        try {
            if ($exception instanceof ResetFailedException) {
                error_log('[componenta/app-roadrunner] ' . $exception->getMessage());
                foreach ($exception->failures as $failure) {
                    $this->report($failure);
                }
                return;
            }

            error_log('[componenta/app-roadrunner] ' . $exception);
        } catch (Throwable) {
            // Reporting must not replace the original failure or skip cleanup.
        }
    }
}
