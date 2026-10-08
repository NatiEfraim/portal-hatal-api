<?php

return [
    /* Folder (on the regular storage disk) that keeps copies of images of archived web items. */
    'images_dir' => 'archive',

    /* Largest monthly import file accepted, in kilobytes. */
    'import_max_kb' => env('ARCHIVE_IMPORT_MAX_KB', 20480),

    /* Chat files import (images and documents sent in the tasks' chat) */
    'files_dir' => 'archive/files',
    'file_max_kb' => env('ARCHIVE_FILE_MAX_KB', 102400),       // per uploaded file (a ZIP counts as one file)
    'zip_max_entries' => env('ARCHIVE_ZIP_MAX_ENTRIES', 5000),
    'allowed_extensions' => [
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'heic', 'bmp',
        'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'csv',
        'mp4', 'mov', 'mp3', 'm4a',
    ],
];
