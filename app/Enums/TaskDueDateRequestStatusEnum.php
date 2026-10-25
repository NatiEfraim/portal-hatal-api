<?php

namespace App\Enums;

enum TaskDueDateRequestStatusEnum: string
{
    case PENDING_APPROVAL = 'pending_approval';
    case APPROVED = 'approved';
    case REJECTED = 'rejected';

    public function displayName(): string
    {
        return match ($this) {
            self::PENDING_APPROVAL => 'ממתינה לאישור',
            self::APPROVED => 'אושרה',
            self::REJECTED => 'נדחתה',
        };
    }
}
