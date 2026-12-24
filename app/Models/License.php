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
 * @property list<int>|null $alert_days
 * @property list<string>|null $extra_recipients
 */
#[Fillable([
    'name', 'reference', 'type', 'vendor_id', 'application_id', 'quantity', 'metric',
    'cost', 'currency', 'billing_period', 'starts_at', 'expires_at', 'auto_renew',
    'alert_days', 'extra_recipients', 'notes',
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
            'alert_days' => 'array',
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
        return $this->hasMany(LicenseAlert::class)->latest('sent_at');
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

    /** @return list<int> seuils triés du plus lointain au plus proche */
    public function thresholds(): array
    {
        $days = $this->alert_days ?: config('merimap.licenses.alert_days');
        $days = array_values(array_unique(array_filter(array_map('intval', $days), fn ($d) => $d >= 0)));
        rsort($days);

        return $days;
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
