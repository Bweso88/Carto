<?php

namespace App\Models;

use App\Enums\BillingPeriod;
use App\Enums\LicenseStatus;
use App\Enums\LicenseType;
use App\Enums\UserRole;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;

/**
 * Licence, abonnement, contrat de maintenance ou certificat, avec son échéance.
 *
 * @property string $name
 * @property LicenseType $type
 * @property BillingPeriod|null $billing_period
 * @property CarbonInterface|null $starts_at
 * @property CarbonInterface|null $expires_at
 * @property string|null $last_alert_at
 * @property list<string>|null $extra_recipients
 */
#[Fillable([
    'name', 'reference', 'type', 'vendor_id', 'application_id', 'quantity', 'metric',
    'cost', 'currency', 'billing_period', 'starts_at', 'expires_at', 'auto_renew',
    'extra_recipients', 'notes',
])]
class License extends Model
{
    use HasFactory, SoftDeletes;

    protected $attributes = ['type' => 'subscription', 'currency' => 'XAF', 'auto_renew' => false];

    protected function casts(): array
    {
        return [
            'type' => LicenseType::class,
            'billing_period' => BillingPeriod::class,
            'starts_at' => 'date',
            'expires_at' => 'date',
            'auto_renew' => 'boolean',
            'extra_recipients' => 'array',
            'cost' => 'decimal:2',
            'quantity' => 'integer',
        ];
    }

    /** @return BelongsTo<Vendor, $this> */
    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    /** @return BelongsTo<Application, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }

    /** Comptes MeriMap désignés pour recevoir les alertes. @return BelongsToMany<User, $this> */
    public function recipients(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->orderBy('name');
    }

    /** @return HasMany<LicenseAlert, $this> */
    public function alerts(): HasMany
    {
        return $this->hasMany(LicenseAlert::class);
    }

    // ------------------------------------------------------------ échéance

    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now(config('merimap.timezone'))->startOfDay();
    }

    /** Jours restants avant l'échéance (négatif si dépassée), null si sans échéance. */
    public function daysLeft(?CarbonInterface $today = null): ?int
    {
        if ($this->expires_at === null) {
            return null;
        }
        $today ??= self::today();

        return (int) $today->diffInDays(CarbonImmutable::parse($this->expires_at->toDateString(), $today->getTimezone()), false);
    }

    public function status(?CarbonInterface $today = null): LicenseStatus
    {
        return LicenseStatus::fromDaysLeft($this->daysLeft($today));
    }

    // ------------------------------------------------------------ rappels

    public static function alertStartDays(): int
    {
        return max(0, (int) config('merimap.licenses.alert_start_days'));
    }

    public static function alertIntervalDays(): int
    {
        return max(1, (int) config('merimap.licenses.alert_interval_days'));
    }

    /** Date du premier rappel (3 mois avant l'échéance par défaut). */
    public function alertsStartOn(): ?CarbonImmutable
    {
        return $this->expires_at
            ? CarbonImmutable::parse($this->expires_at->toDateString(), config('merimap.timezone'))->subDays(self::alertStartDays())
            : null;
    }

    /** Jour du dernier rappel envoyé pour l'échéance actuelle (null si aucun). */
    public function lastAlertOn(): ?CarbonImmutable
    {
        if ($this->expires_at === null) {
            return null;
        }
        $last = array_key_exists('last_alert_at', $this->attributes)
            ? $this->attributes['last_alert_at']
            : $this->alerts()->whereDate('expires_at', $this->expires_at->toDateString())->max('sent_at');

        return $last ? CarbonImmutable::parse($last)->setTimezone(config('merimap.timezone'))->startOfDay() : null;
    }

    /** Prochain rappel : au début de la période, puis une semaine après le précédent. */
    public function nextAlertOn(?CarbonImmutable $today = null): ?CarbonImmutable
    {
        $start = $this->alertsStartOn();
        if ($start === null) {
            return null;
        }
        $today ??= self::today();
        $last = $this->lastAlertOn();
        $next = $last ? $last->addDays(self::alertIntervalDays()) : $start;

        return $next->max($start)->max($today);
    }

    /** Rappel à envoyer ce jour-là ? */
    public function alertDue(?CarbonImmutable $today = null): bool
    {
        $today ??= self::today();
        $next = $this->nextAlertOn($today);

        return $next !== null && $next->lessThanOrEqualTo($today);
    }

    /**
     * Ajoute last_alert_at : dernier rappel envoyé pour l'échéance ACTUELLE
     * (un renouvellement change la date, donc remet le compteur à zéro).
     *
     * @param  Builder<License>  $query
     */
    public function scopeWithLastAlert(Builder $query): void
    {
        $query->withMax(['alerts as last_alert_at' => fn (Builder $q) => $q->whereColumn('license_alerts.expires_at', 'licenses.expires_at')], 'sent_at');
    }

    /**
     * Destinataires effectifs : comptes désignés + adresses externes,
     * ou les administrateurs si personne n'est désigné.
     *
     * @return array{users: Collection<int, User>, emails: list<string>}
     */
    public function notifiables(): array
    {
        $users = $this->recipients;
        $emails = array_values(array_diff(
            array_map('mb_strtolower', $this->extra_recipients ?? []),
            $users->pluck('email')->map(fn ($e) => mb_strtolower($e))->all(),
        ));

        if ($users->isEmpty() && $emails === [] && config('merimap.licenses.fallback_to_admins')) {
            $users = User::where('role', UserRole::Admin)->orderBy('name')->get();
        }

        return ['users' => $users, 'emails' => $emails];
    }

    // ------------------------------------------------------------ filtres

    /** @param Builder<License> $query */
    public function scopeSearch(Builder $query, ?string $term): void
    {
        $term = trim((string) $term);
        if ($term === '') {
            return;
        }
        $query->where(fn (Builder $q) => $q
            ->whereLike('name', "%{$term}%")
            ->orWhereLike('reference', "%{$term}%")
            ->orWhereLike('notes', "%{$term}%")
            ->orWhereHas('vendor', fn (Builder $v) => $v->whereLike('name', "%{$term}%"))
            ->orWhereHas('application', fn (Builder $a) => $a->whereLike('name', "%{$term}%")));
    }

    /** @param Builder<License> $query */
    public function scopeWithStatus(Builder $query, LicenseStatus $status): void
    {
        $today = self::today()->toDateString();
        $in = fn (int $days) => self::today()->addDays($days)->toDateString();

        match ($status) {
            LicenseStatus::Unlimited => $query->whereNull('expires_at'),
            LicenseStatus::Expired => $query->where('expires_at', '<', $today),
            LicenseStatus::Critical => $query->where('expires_at', '>=', $today)->where('expires_at', '<', $in(30)),
            LicenseStatus::Expiring => $query->where('expires_at', '>=', $in(30))->where('expires_at', '<', $in(90)),
            LicenseStatus::Active => $query->where('expires_at', '>=', $in(90)),
        };
    }

    /** Échéance dans les N jours (ou déjà dépassée). @param Builder<License> $query */
    public function scopeDueWithin(Builder $query, int $days): void
    {
        $query->whereNotNull('expires_at')->where('expires_at', '<', self::today()->addDays($days)->toDateString());
    }
}
