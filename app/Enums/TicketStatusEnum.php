<?php

namespace App\Enums;

enum TicketStatusEnum: string
{
    case OPEN = 'open';
    case CLOSED = 'closed';

    public function displayName(): string
    {
        return match ($this) {
            self::OPEN => 'פתוח',
            self::CLOSED => 'סגור',
        };
    }
}
