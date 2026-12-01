<?php

namespace App\Enums;

/** The chat emojis; the app exports each as a text token ("[לייק]"). Keep identical to the mobile api's enum. */
enum ChatEmojiEnum: string
{
    case THUMBS_UP = '👍';
    case HEART = '❤️';
    case LAUGHING = '😂';
    case SURPRISED = '😮';
    case SAD = '😢';
    case PRAY = '🙏';
    case CLAP = '👏';
    case FIRE = '🔥';
    case CHECK = '✅';
    case CROSS = '❌';
    case EYES = '👀';
    case HUNDRED = '💯';
    case PARTY = '🎉';
    case SMILE = '😊';
    case THINKING = '🤔';
    case MUSCLE = '💪';
    case OK = '👌';
    case RAISED_HANDS = '🙌';
    case HOURGLASS = '⏳';
    case PIN = '📌';

    public function hatchText(): string
    {
        return match ($this) {
            self::THUMBS_UP => '[לייק]',
            self::HEART => '[לב]',
            self::LAUGHING => '[צחוק]',
            self::SURPRISED => '[מופתע]',
            self::SAD => '[עצוב]',
            self::PRAY => '[תודה]',
            self::CLAP => '[מחיאות כפיים]',
            self::FIRE => '[אש]',
            self::CHECK => '[וי]',
            self::CROSS => '[איקס]',
            self::EYES => '[עיניים]',
            self::HUNDRED => '[100]',
            self::PARTY => '[חגיגה]',
            self::SMILE => '[חיוך]',
            self::THINKING => '[חושב]',
            self::MUSCLE => '[כוח]',
            self::OK => '[אוקיי]',
            self::RAISED_HANDS => '[ידיים מורמות]',
            self::HOURGLASS => '[שעון חול]',
            self::PIN => '[נעץ]',
        };
    }

    /** The emoji of one exported token ("[לב]"), or null for a token this list does not know. */
    public static function tryFromHatchText(?string $token): ?self
    {
        foreach (self::cases() as $emoji) {
            if ($emoji->hatchText() === $token) {
                return $emoji;
            }
        }

        return null;
    }

    /** Turns every token in an exported text back into its emoji; an unknown token stays as it is. */
    public static function fromHatchText(?string $text): ?string
    {
        if ($text === null || $text === '') {
            return $text;
        }

        $map = [];
        foreach (self::cases() as $emoji) {
            $map[$emoji->hatchText()] = $emoji->value;
        }

        return strtr($text, $map);
    }
}
