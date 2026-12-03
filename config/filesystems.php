<?php

return [
    'default' => env('FILESYSTEM_DISK', 'public'),

    'disks' => [
        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => true,
            'throw' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => env('APP_URL') . '/storage',
            'visibility' => 'public',
            'throw' => false,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => true,
            'http' => [
                'verify' => false,
            ]
        ],
        // local development (STORAGE_SERVICE=minio); the s3 disk is for production
        'minio' => [
            'driver' => 's3',
            'key' => env('MINIO_ACCESS_KEY_ID'),
            'secret' => env('MINIO_SECRET_ACCESS_KEY'),
            'region' => env('MINIO_DEFAULT_REGION', 'us-east-1'),
            'bucket' => env('MINIO_BUCKET'),
            'url' => env('MINIO_URL'),
            'endpoint' => env('MINIO_ENDPOINT'),
            'use_path_style_endpoint' => filter_var(env('MINIO_USE_PATH_STYLE_ENDPOINT', true), FILTER_VALIDATE_BOOL),
            'throw' => true,
        ],
        // the FTP server the mobile app leaves its exports on
        'digital-hatch' => [
            'driver' => 'ftp',
            'host' => env('HATCH_FTP_HOST'),
            'username' => env('HATCH_FTP_USERNAME'),
            'password' => env('HATCH_FTP_PASSWORD'),
            'port' => (int) env('HATCH_FTP_PORT', 21),
            'root' => env('HATCH_FTP_ROOT', ''),
            'ignorePassiveAddress' => true,
            'passive' => filter_var(env('HATCH_FTP_PASSIVE', true), FILTER_VALIDATE_BOOL),
            'ssl' => filter_var(env('HATCH_FTP_SSL', false), FILTER_VALIDATE_BOOL),
            'timeout' => (int) env('HATCH_FTP_TIMEOUT', 30),
            'throw' => true,
        ],
        // a local folder standing in for the FTP server while testing
        'digital-hatch-local' => [
            'driver' => 'local',
            'root' => env('DIGITAL_HATCH_IMPORT_PATH', storage_path('app/ftp')),
            'throw' => true,
        ],
    ],

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],
    // the image disk: "minio" (local) or "s3" (production)
    'storage_service' => env('STORAGE_SERVICE', 's3'),
    'storage_dir' => env('STORAGE_DIR', 'public'),
    'temp_url_lifetime' => (int) env('TEMP_URL_LIFETIME', 30),
    'import_jsons_dir' => env('IMPORT_JSONS_DIR', 'import-jsons'),
    'import_files_dir' => env('IMPORT_FILES_DIR', 'import-files'),
    'loaded_jsons_dir' => env('LOADED_JSONS_DIR', 'loaded-jsons'),
    'loaded_files_dir' => env('LOADED_FILES_DIR', 'loaded-files'),
    'rejected_jsons_dir' => env('REJECTED_JSONS_DIR', 'rejected-jsons'),
];
