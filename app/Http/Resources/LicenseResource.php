<?php

namespace App\Http\Resources;

use App\Models\License;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin License */
class LicenseResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $days = $this->daysLeft();

        return [
            'id' => $this->id,
            'name' => $this->name,
            'reference' => $this->reference,
            'type' => EnumValue::of($this->type),
            'status' => EnumValue::of($this->status()),
            'vendor' => $this->whenLoaded('vendor', fn () => $this->vendor?->only('id', 'name')),
            'application' => $this->whenLoaded('application', fn () => $this->application?->only('id', 'code', 'name')),
            'quantity' => $this->quantity,
            'metric' => $this->metric,
            'cost' => $this->cost !== null ? (float) $this->cost : null,
            'currency' => $this->currency,
            'billing_period' => EnumValue::of($this->billing_period),
            'starts_at' => $this->starts_at?->toDateString(),
            'expires_at' => $this->expires_at?->toDateString(),
            'days_left' => $days,
            'auto_renew' => $this->auto_renew,
            'alerts_start' => $this->alertsStartOn()?->toDateString(),
            'next_alert' => $this->nextAlertOn()?->toDateString(),
            // Période de rappels en cours (à partir de 3 mois avant l'échéance)
            'reminding' => $days !== null && $days <= License::alertStartDays(),
            'recipients' => $this->whenLoaded('recipients', fn () => $this->recipients->map->only('id', 'name', 'email')->values()),
            'recipients_count' => $this->whenLoaded('recipients', fn () => $this->recipients->count() + count($this->extra_recipients ?? [])),
            'extra_recipients' => $this->extra_recipients ?? [],
            'notes' => $this->notes,
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
