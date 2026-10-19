<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'public'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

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
        // Local development (STORAGE_SERVICE=minio). The s3 disk above is for production.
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

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],
    // Which disk stores the images: "minio" (local) or "s3" (production)
    'storage_service' => env('STORAGE_SERVICE', 's3'),
    // Folder inside the bucket for uploaded images
    'storage_dir' => env('STORAGE_DIR', 'public'),
    // Lifetime (minutes) of the signed image URLs returned for the private minio bucket
    'temp_url_lifetime' => (int) env('TEMP_URL_LIFETIME', 30),
    // Folder inside the bucket with the tasks JSON exported from the mobile app, waiting to be imported
    'import_jsons_dir' => env('IMPORT_JSONS_DIR', 'import-jsons'),
    // Folder inside the bucket with the tasks' attachments (or ZIPs of them), each named "<file uuid>.<extension>"
    'import_files_dir' => env('IMPORT_FILES_DIR', 'import-files'),
    // Folder inside the bucket where each loaded tasks JSON is kept as a backup
    'loaded_jsons_dir' => env('LOADED_JSONS_DIR', 'loaded-jsons'),
    // Folder inside the bucket where the loaded attachments are kept, linked to their task (ZIPs in its zips folder)
    'loaded_files_dir' => env('LOADED_FILES_DIR', 'loaded-files'),

];
