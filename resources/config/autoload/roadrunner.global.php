<?php

declare(strict_types=1);

return [
    'roadrunner' => [
        'http' => [
            // Zero reads the entire source before sending the first frame.
            'chunk_size' => 0,
            // Enable only for finite streams when chunk_size is positive.
            'buffer_unknown_size' => false,
            // Per buffered body. Larger streams can still be sent directly.
            'max_buffer_bytes' => 67_108_864,
        ],
        'worker' => [
            'intercept_side_effects' => true,
        ],
        // Service ids implementing RequestResetterInterface, in execution order.
        'resetters' => [],
    ],
];
