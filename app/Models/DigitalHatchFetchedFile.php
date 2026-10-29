<?php

namespace App\Models;

use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** A file already read from the FTP server (by its name there), so it is not read again. */
class DigitalHatchFetchedFile extends Model
{
    use HasUuid;

    protected $fillable = [
        'uuid',
        'file_name',
    ];
}
