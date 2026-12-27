<?php

declare(strict_types=1);

return [
    'mezzio-swoole' => [
        'swoole-http-server' => [
            'host' => '127.0.0.1',
            'port' => 8098,
            'mode' => SWOOLE_BASE,
            'options' => [
                'max_conn' => 1024,
                'package_max_length' => 8388608,
            ],
        ],
        'enable_coroutine' => true,
    ],
];
