<?php

namespace App\Console\Commands;

use App\Models\License;
use App\Services\Licenses\LicenseAlerter;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('merimap:license-alerts
    {--dry-run : Affiche les alertes qui partiraient, sans rien envoyer}
    {--date= : Simule une autre date (AAAA-MM-JJ)}')]
#[Description('Envoie les alertes d\'échéance des licences (lancée chaque jour par le planificateur)')]
class SendLicenseAlerts extends Command
{
    public function handle(LicenseAlerter $alerter): int
    {
        $today = $this->option('date')
            ? CarbonImmutable::parse($this->option('date'), config('merimap.timezone'))->startOfDay()
            : License::today();

        $results = $alerter->run($today, (bool) $this->option('dry-run'));

        if ($results === []) {
            $this->info("Aucune alerte à envoyer le {$today->toDateString()}.");

            return self::SUCCESS;
        }

        $this->table(['Licence', 'Échéance', 'Jours', 'Destinataires', 'Erreurs'], array_map(fn ($r) => [
            $r['license']->name,
            $r['license']->expires_at->toDateString(),
            $r['days_left'],
            implode(', ', $r['recipients']) ?: '— personne —',
            implode(' · ', $r['errors']),
        ], $results));

        $this->option('dry-run')
            ? $this->info('Simulation : rien n\'a été envoyé.')
            : $this->info(count($results).' alerte(s) traitée(s).');

        return collect($results)->contains(fn ($r) => $r['errors'] !== []) ? self::FAILURE : self::SUCCESS;
    }
}
