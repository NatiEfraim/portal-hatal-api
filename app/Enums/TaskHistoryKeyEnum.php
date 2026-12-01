<?php

namespace App\Enums;

enum TaskHistoryKeyEnum: string
{
    case TITLE = 'title';
    case DESCRIPTION = 'description';
    case DUE_AT = 'due_at';
    case ASSIGNEES = 'assignees';
    case MANAGERS = 'managers';
    case FINISHED_ASSIGNEES = 'finished_assignees';
    case ALLOW_ASSIGNEE_UPDATES = 'allow_assignee_updates';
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
            self::MANAGERS => 'מנהלי משימה',
            self::FINISHED_ASSIGNEES => 'מבצעים שסיימו',
            self::ALLOW_ASSIGNEE_UPDATES => 'מבצעים יכולים לעדכן מבצעים',
            self::STATUS => 'סטטוס',
            self::NOTE => 'הערה',
            self::REQUESTED_DUE_AT => 'תאריך יעד מבוקש',
            self::DUE_DATE_REQUEST_STATUS => 'בקשת שינוי תאריך יעד',
        };
    }

    /** The keys whose old and new values are lists of users. */
    public static function userListValues(): array
    {
        return [self::ASSIGNEES->value, self::MANAGERS->value, self::FINISHED_ASSIGNEES->value];
    }
}
