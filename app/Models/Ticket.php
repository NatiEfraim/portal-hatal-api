<?php

namespace App\Models;

use App\Enums\TicketStatusEnum;
use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A support ticket opened in the app; it is exported each time it is closed, always as a full snapshot. */
class Ticket extends Model
{
    use HasUuid;

    protected $fillable = [
        'uuid',
        'serial_number',
        'user_id',
        'status',
        'closed_at',
    ];

    protected $casts = [
        'status' => TicketStatusEnum::class,
        'closed_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function notes(): HasMany
    {
        return $this->hasMany(TicketNote::class);
    }
}
