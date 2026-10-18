<?php

namespace App\Enums;

enum FileTypeEnum: string
{
    case TASK_NOTE_FILE = 'task_note_file';

    public function fileDirectory(): string
    {
        return match ($this) {
            self::TASK_NOTE_FILE => 'tasks',
        };
    }
}
