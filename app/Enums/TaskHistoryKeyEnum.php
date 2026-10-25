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
    case REQUESTED_DUE_AT = 'requested_due_at';
    case DUE_DATE_REQUEST_STATUS = 'due_date_request_status';

    public function label(): string
    {
        return match ($this) {
            self::TITLE => 'כותרת',
            self::DESCRIPTION => 'תיאור',
            self::DUE_AT => 'תאריך יעד',
            self::ASSIGNEES => 'מבצעים',
            self::STATUS => 'סטטוס',
            self::NOTE => 'הערה',
            self::REQUESTED_DUE_AT => 'תאריך יעד מבוקש',
            self::DUE_DATE_REQUEST_STATUS => 'בקשת שינוי תאריך יעד',
        };
    }
}
