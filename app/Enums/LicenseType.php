<?php

namespace App\Enums;

enum LicenseType: string
{
    use HasLabel;

    case Subscription = 'subscription';
    case Perpetual = 'perpetual';
    case Support = 'support';
    case Certificate = 'certificate';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Subscription => 'Abonnement',
            self::Perpetual => 'Licence perpétuelle',
            self::Support => 'Maintenance / support',
            self::Certificate => 'Certificat SSL/TLS',
            self::Other => 'Autre',
        };
    }
}
