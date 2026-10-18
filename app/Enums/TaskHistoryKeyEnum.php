<?php

namespace App\Enums;

enum TaskHistoryKeyEnum: string
{
    case TITLE = 'title';
    case DESCRIPTION = 'description';
    case DUE_AT = 'due_at';
    case ASSIGNEES = 'assignees';
    case STATUS = 'status';
    case NOTE = 'note';

    public function label(): string
    {
        return match ($this) {
            self::TITLE => 'כותרת',
            self::DESCRIPTION => 'תיאור',
            self::DUE_AT => 'תאריך יעד',
            self::ASSIGNEES => 'מבצעים',
            self::STATUS => 'סטטוס',
            self::NOTE => 'הערה',
        };
    }
}
