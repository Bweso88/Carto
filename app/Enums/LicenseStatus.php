<?php

namespace App\Enums;

/** État calculé à partir de la date d'échéance (non stocké). */
enum LicenseStatus: string
{
    use HasLabel;

    case Expired = 'expired';
    case Critical = 'critical';
    case Expiring = 'expiring';
    case Active = 'active';
    case Unlimited = 'unlimited';

    public function label(): string
    {
        return match ($this) {
            self::Expired => 'Expirée',
            self::Critical => 'Échéance < 30 j',
            self::Expiring => 'Échéance < 90 j',
            self::Active => 'Valide',
            self::Unlimited => 'Sans échéance',
        };
    }

    public static function fromDaysLeft(?int $days): self
    {
        return match (true) {
            $days === null => self::Unlimited,
            $days < 0 => self::Expired,
            $days < 30 => self::Critical,
            $days < 90 => self::Expiring,
            default => self::Active,
        };
    }
}
