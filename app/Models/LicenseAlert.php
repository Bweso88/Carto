<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Trace d'une alerte d'échéance envoyée (évite les doublons). */
#[Fillable(['license_id', 'expires_at', 'threshold', 'days_left', 'recipients', 'sent_at'])]
class LicenseAlert extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['expires_at' => 'date', 'recipients' => 'array', 'sent_at' => 'datetime'];
    }

    /** @return BelongsTo<License, $this> */
    public function license(): BelongsTo
    {
        return $this->belongsTo(License::class);
    }
}
