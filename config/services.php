<?php

return [
    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],
    'adfs' => [
        'url' =>  env("ADFS_URL"),
        'user' => env("ADFS_USER"),
        'password' => env("ADFS_PASSWORD"),
    ],
    'vatican' => [
        'url' => env("VATICAN_URL"),
        'token' => env("VATICAN_TOKEN"),
    ],
    // the mobile app's files (tasks JSON, images, PDFs) on the FTP server
    'digital-hatch' => [
        // 'digital-hatch' (the FTP server) or 'digital-hatch-local' (testing)
        'disk' => env('HATCH_IMPORT_DISK', 'digital-hatch'),
        'import_path' => env('HATCH_IMPORT_PATH', '/'),
        'import_files_path' => env('HATCH_IMPORT_FILES_PATH') ?: env('HATCH_IMPORT_PATH', '/'),
        'delete_after_import' => filter_var(env('HATCH_DELETE_AFTER_IMPORT', false), FILTER_VALIDATE_BOOL),
    ],
];
