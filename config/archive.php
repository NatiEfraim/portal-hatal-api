<?php

return [
    // folder keeping copies of the images of archived web items
    'images_dir' => 'archive',

    'import_max_kb' => env('ARCHIVE_IMPORT_MAX_KB', 20480),

    'files_dir' => 'archive/files',
    'file_max_kb' => env('ARCHIVE_FILE_MAX_KB', 102400),
    'zip_max_entries' => env('ARCHIVE_ZIP_MAX_ENTRIES', 5000),
    'allowed_extensions' => [
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'heic', 'bmp',
        'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'csv',
        'mp4', 'mov', 'mp3', 'm4a',
        // voice messages: every format the app accepts for a recording
        'aac', 'adts', 'wav', 'ogg', 'oga', 'ogv', 'opus', 'webm', 'weba', 'mkv', 'mka',
        'caf', 'aif', 'aiff', '3gp', '3gpp', '3g2', 'amr', 'flac', 'qt',
    ],

    // the time zone of the dates in the app's exports ("2026-11-19 13:31:48" has no zone of its own)
    'export_timezone' => env('ARCHIVE_EXPORT_TIMEZONE', 'UTC'),
];
