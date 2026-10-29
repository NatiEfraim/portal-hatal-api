<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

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
    // Import of the mobile app's files (tasks JSON, images, PDFs) from the FTP server
    'digital-hatch' => [
        // filesystems.disks entry to read from: 'digital-hatch' (the FTP server) or 'digital-hatch-local' (testing)
        'disk' => env('HATCH_IMPORT_DISK', 'digital-hatch'),
        // Folder on the FTP server (inside HATCH_FTP_ROOT) the tasks JSON is taken from
        'import_path' => env('HATCH_IMPORT_PATH', '/'),
        // Folder the images and PDFs are taken from; the same folder as the JSON when empty
        'import_files_path' => env('HATCH_IMPORT_FILES_PATH') ?: env('HATCH_IMPORT_PATH', '/'),
        // Also remove a file from the FTP server once it is in the bucket (a file read is never read again anyway)
        'delete_after_import' => filter_var(env('HATCH_DELETE_AFTER_IMPORT', false), FILTER_VALIDATE_BOOL),
    ],

];
