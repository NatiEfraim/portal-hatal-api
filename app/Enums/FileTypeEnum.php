<?php

namespace App\Enums;

enum FileTypeEnum: string
{
    case TASK_NOTE_FILE = 'task_note_file';
    case TICKET_NOTE_FILE = 'ticket_note_file';

    public function fileDirectory(): string
    {
        return match ($this) {
            self::TASK_NOTE_FILE => 'tasks',
            self::TICKET_NOTE_FILE => 'tickets',
        };
    }
}
