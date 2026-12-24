<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Trace d'un rappel d'échéance envoyé (sert à espacer les rappels d'une semaine). */
#[Fillable(['license_id', 'expires_at', 'days_left', 'recipients', 'sent_at'])]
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
