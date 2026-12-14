<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Managed certificate targets
    |--------------------------------------------------------------------------
    |
    | Targets are deliberately fixed. API callers cannot choose filesystem
    | paths, container names, or commands.
    |
    */
    'targets' => [
        'tech-bench-web' => [
            'directory' => env(
                'TECH_BENCH_CERTIFICATE_DIRECTORY',
                '/var/lib/tech-bench-keystore'
            ),
            'certificate' => 'server.crt',
            'private_key' => 'private/server.key',
            'nginx_container' => 'nginx',
            'verification_host' => 'nginx',
            'verification_port' => 443,
            'nginx_group_id' => (int) env('TECH_BENCH_NGINX_GROUP_ID', 101),
        ],
    ],
];
