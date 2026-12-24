<?php

namespace App\Enums;

enum BillingPeriod: string
{
    use HasLabel;

    case Annual = 'annual';
    case Monthly = 'monthly';
    case Once = 'once';

    public function label(): string
    {
        return match ($this) {
            self::Annual => 'Par an',
            self::Monthly => 'Par mois',
            self::Once => 'Paiement unique',
        };
    }
}
