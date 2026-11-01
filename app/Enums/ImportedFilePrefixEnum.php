<?php

namespace App\Enums;

use Carbon\CarbonInterface;

/**
 * Name of a file pulled from FTP: "<prefix>_<uuid>_<day>_<H>_<M>_<S>.<extension>"
 * The tasks JSON is named with PrtlHatal, the images, PDFs and other chat files with PrtlHatalFiles.
 */
enum ImportedFilePrefixEnum: string
{
    case PRTL_HATAL = 'PrtlHatal';
    case PRTL_HATAL_FILES = 'PrtlHatalFiles';

    private const STAMP_FORMAT = 'Y-m-d_H_i_s';

    private const UUID_PATTERN = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

    /** The prefix a file gets by its extension: PrtlHatal for the tasks JSON, PrtlHatalFiles for any other file. */
    public static function forExtension(string $extension): self
    {
        return strtolower($extension) === 'json' ? self::PRTL_HATAL : self::PRTL_HATAL_FILES;
    }

    public function fileName(string $uuid, string $extension, ?CarbonInterface $at = null): string
    {
        $extension = preg_replace('/[^a-z0-9]/', '', strtolower($extension));

        return "{$this->value}_{$uuid}_" . ($at ?? now())->format(self::STAMP_FORMAT) . ($extension ? ".{$extension}" : '');
    }

    /**
     * Whether a file name starts with the prefix that belongs to its extension, "PrtlHatal_..." for a JSON and
     * "PrtlHatalFiles_..." for any other file: the only files read from the FTP server.
     */
    public static function isPrefixed(string $fileName): bool
    {
        return str_starts_with($fileName, self::forExtension(pathinfo($fileName, PATHINFO_EXTENSION))->value . '_');
    }

    /** The uuid inside a name made by fileName() (with either prefix), or null when the name is not one of ours. */
    public static function uuidIn(string $fileName): ?string
    {
        foreach (self::cases() as $prefix) {
            if (preg_match('/^' . preg_quote($prefix->value, '/') . '_(' . self::UUID_PATTERN . ')_\d{4}-\d{2}-\d{2}_\d{2}_\d{2}_\d{2}(\.[a-z0-9]+)?$/i', $fileName, $matches)) {
                return strtolower($matches[1]);
            }
        }

        return null;
    }
}
