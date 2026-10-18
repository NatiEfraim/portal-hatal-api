<?php

namespace App\Enums;

enum TaskStatusEnum: string
{
    case IN_PROGRESS = 'in_progress';
    case PENDING_APPROVAL = 'pending_approval';
    case EXCEPTION = 'exception';
    case DONE = 'done';
    case CANCELLED = 'cancelled';

    public function displayName(): string
    {
        return match ($this) {
            self::IN_PROGRESS => 'בתהליך',
            self::PENDING_APPROVAL => 'ממתין לאישור',
            self::EXCEPTION => 'חריגה',
            self::DONE => 'הושלם',
            self::CANCELLED => 'בוטל',
        };
    }

    public function message(): string
    {
        return match ($this) {
            self::IN_PROGRESS => 'המשימה נוצרה.',
            self::EXCEPTION => 'המשימה בחריגה.',
            self::DONE => 'המשימה הסתיימה.',
            self::CANCELLED => 'המשימה בוטלה.',
            self::PENDING_APPROVAL => 'המשימה ממתינה לאישור.',
        };
    }

    public function isFinal(): bool
    {
        return match ($this) {
            self::DONE, self::CANCELLED => true,
            default => false,
        };
    }

    public function isOpen(): bool
    {
        return match ($this) {
            self::IN_PROGRESS, self::PENDING_APPROVAL => true,
            self::EXCEPTION, self::DONE, self::CANCELLED => false,
        };
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
