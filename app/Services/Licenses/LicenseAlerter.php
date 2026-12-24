<?php

namespace App\Services\Licenses;

use App\Models\License;
use App\Models\LicenseAlert;
use App\Models\User;
use App\Notifications\LicenseExpiring;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Envoi quotidien des alertes d'échéance.
 *
 * Pour chaque licence, on regarde les seuils franchis (ex. 90, 30, 15, 7, 1, 0 jours) :
 * une seule alerte part — celle du seuil le plus proche — et chaque seuil n'est utilisé
 * qu'une fois par échéance. Quand la licence est renouvelée (nouvelle date), le cycle repart.
 */
final class LicenseAlerter
{
    /** Au-delà, une licence expirée n'est plus signalée (évite d'alerter sur de vieux contrats importés). */
    public const EXPIRED_GRACE_DAYS = 30;

    /**
     * @return list<array{license: License, days_left: int, threshold: int, recipients: list<string>, errors: list<string>}>
     */
    public function run(?CarbonImmutable $today = null, bool $dryRun = false): array
    {
        $today ??= License::today();
        $results = [];

        $licenses = License::query()
            ->whereNotNull('expires_at')
            ->where('expires_at', '>=', $today->subDays(self::EXPIRED_GRACE_DAYS)->toDateString())
            ->with(['recipients', 'vendor', 'application'])
            ->orderBy('expires_at')
            ->get();

        foreach ($licenses as $license) {
            $due = $this->dueThreshold($license, $today);
            if ($due === null) {
                continue;
            }
            [$threshold, $pending] = $due;
            $days = $license->daysLeft($today);

            $result = $dryRun
                ? ['recipients' => $this->recipientLabels($license), 'errors' => []]
                : $this->send($license, new LicenseExpiring($license, $days));

            if (! $dryRun && count($result['recipients']) > count($result['errors'])) {
                foreach ($pending as $t) {
                    LicenseAlert::create([
                        'license_id' => $license->id,
                        'expires_at' => $license->expires_at,
                        'threshold' => $t,
                        'days_left' => $days,
                        'recipients' => $result['recipients'],
                        'sent_at' => now(),
                    ]);
                }
            }

            $results[] = ['license' => $license, 'days_left' => $days, 'threshold' => $threshold, ...$result];
        }

        return $results;
    }

    /**
     * Seuil à notifier aujourd'hui, avec tous les seuils franchis pas encore tracés.
     *
     * @return array{0: int, 1: list<int>}|null
     */
    public function dueThreshold(License $license, CarbonImmutable $today): ?array
    {
        $days = $license->daysLeft($today);
        $crossed = array_values(array_filter($license->thresholds(), fn (int $t) => $days <= $t));
        if ($crossed === []) {
            return null;
        }

        $sent = $license->alerts()->toBase()
            ->whereDate('expires_at', $license->expires_at->toDateString())
            ->pluck('threshold')->map(fn ($t) => (int) $t)->all();
        $mostUrgent = min($crossed);
        if (in_array($mostUrgent, $sent, true)) {
            return null;
        }

        return [$mostUrgent, array_values(array_diff($crossed, $sent))];
    }

    /**
     * Envoie à chaque destinataire séparément : une adresse en erreur n'empêche pas les autres.
     *
     * @return array{recipients: list<string>, errors: list<string>}
     */
    public function send(License $license, LicenseExpiring $notification): array
    {
        ['users' => $users, 'emails' => $emails] = $license->notifiables();
        $recipients = [];
        $errors = [];

        $targets = $users->map(fn (User $u) => [$u->email, fn () => $u->notify($notification)])
            ->concat(array_map(fn (string $e) => [$e, fn () => Notification::route('mail', $e)->notify($notification)], $emails));

        foreach ($targets as [$label, $deliver]) {
            $recipients[] = $label;
            try {
                $deliver();
            } catch (Throwable $e) {
                $errors[] = "{$label} : {$e->getMessage()}";
                Log::warning('Alerte licence non envoyée', ['license' => $license->id, 'to' => $label, 'error' => $e->getMessage()]);
            }
        }

        return ['recipients' => $recipients, 'errors' => $errors];
    }

    /** @return list<string> */
    public function recipientLabels(License $license): array
    {
        ['users' => $users, 'emails' => $emails] = $license->notifiables();

        return [...$users->pluck('email')->all(), ...$emails];
    }
}
