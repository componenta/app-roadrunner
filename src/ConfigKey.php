<?php

declare(strict_types=1);

namespace Componenta\App\RoadRunner;

final class ConfigKey
{
    public const string ROOT = 'roadrunner';
    public const string HTTP_RUNTIME_SERVICE = 'app.roadrunner.http.runtime';
    public const string HTTP_CHUNK_SIZE = self::ROOT . '.http.chunk_size';
    public const string HTTP_MAX_BUFFER_BYTES = self::ROOT . '.http.max_buffer_bytes';
    public const string HTTP_BUFFER_UNKNOWN_SIZE = self::ROOT . '.http.buffer_unknown_size';
    public const string WORKER_INTERCEPT_SIDE_EFFECTS = self::ROOT . '.worker.intercept_side_effects';
    public const string RESETTERS = self::ROOT . '.resetters';

    private function __construct() {}
}
