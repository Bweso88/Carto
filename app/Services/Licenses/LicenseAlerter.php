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
 * Rappels d'échéance, lancés chaque jour par le planificateur.
 *
 * Règle : premier rappel 3 mois avant l'échéance, puis un rappel chaque semaine — y compris
 * après l'expiration — tant que la date d'échéance n'a pas été mise à jour (renouvellement).
 * Une nouvelle date d'échéance remet le compteur à zéro.
 */
final class LicenseAlerter
{
    /**
     * @return list<array{license: License, days_left: int, reminder: int, recipients: list<string>, errors: list<string>}>
     */
    public function run(?CarbonImmutable $today = null, bool $dryRun = false): array
    {
        $today ??= License::today();
        $results = [];

        $licenses = License::query()
            ->whereNotNull('expires_at')
            ->whereDate('expires_at', '<=', $today->addDays(License::alertStartDays())->toDateString())
            ->withLastAlert()
            ->with(['recipients', 'vendor', 'application'])
            ->orderBy('expires_at')
            ->get();

        foreach ($licenses as $license) {
            if (! $license->alertDue($today)) {
                continue;
            }
            $days = $license->daysLeft($today);
            $reminder = $this->sentCount($license) + 1;

            $result = $dryRun
                ? ['recipients' => $this->recipientLabels($license), 'errors' => []]
                : $this->send($license, new LicenseExpiring($license, $days, reminder: $reminder));

            // Tracé si au moins un destinataire a été joint ; sinon on réessaie le lendemain
            if (! $dryRun && count($result['recipients']) > count($result['errors'])) {
                LicenseAlert::create([
                    'license_id' => $license->id,
                    'expires_at' => $license->expires_at,
                    'days_left' => $days,
                    'recipients' => $result['recipients'],
                    'sent_at' => $today->setTimeFrom(now(config('merimap.timezone'))),
                ]);
            }

            $results[] = ['license' => $license, 'days_left' => $days, 'reminder' => $reminder, ...$result];
        }

        return $results;
    }

    /** Nombre de rappels déjà envoyés pour l'échéance actuelle. */
    public function sentCount(License $license): int
    {
        return $license->alerts()->whereDate('expires_at', $license->expires_at->toDateString())->count();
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
                Log::warning('Rappel de licence non envoyé', ['license' => $license->id, 'to' => $label, 'error' => $e->getMessage()]);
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
