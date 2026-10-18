<?php

namespace App\Enums;

enum TaskActorTypeEnum: string
{
    case USER = 'user';
    case SYSTEM = 'system';

    public function label(): string
    {
        return match ($this) {
            self::USER => 'משתמש',
            self::SYSTEM => 'מערכת',
        };
    }
}
