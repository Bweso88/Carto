<?php

namespace App\Notifications;

use App\Models\License;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Number;

/**
 * Alerte d'échéance d'une licence : e-mail + notification dans MeriMap (cloche).
 * Envoyée immédiatement (pas de file d'attente à faire tourner).
 */
class LicenseExpiring extends Notification
{
    use Queueable;

    public function __construct(public License $license, public int $daysLeft, public bool $test = false, public int $reminder = 1) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return $notifiable instanceof AnonymousNotifiable ? ['mail'] : ['database', 'mail'];
    }

    public function headline(): string
    {
        return match (true) {
            $this->daysLeft < 0 => 'a expiré depuis '.self::days(-$this->daysLeft),
            $this->daysLeft === 0 => 'expire aujourd\'hui',
            $this->daysLeft === 1 => 'expire demain',
            default => 'expire dans '.self::days($this->daysLeft),
        };
    }

    public function toMail(object $notifiable): MailMessage
    {
        $l = $this->license;
        $prefix = $this->test ? '[MeriMap · TEST]' : '[MeriMap]';

        $mail = (new MailMessage)
            ->subject("{$prefix} Licence « {$l->name} » : {$this->headline()}")
            ->greeting('Bonjour,')
            ->line("La licence **{$l->name}** {$this->headline()} (échéance le **{$l->expires_at->locale('fr')->translatedFormat('j F Y')}**).");

        if ($this->daysLeft < 0) {
            $mail->error()->line('Le service concerné peut être interrompu : merci de vérifier le renouvellement en urgence.');
        } elseif ($this->daysLeft <= 7) {
            $mail->error();
        }

        $details = array_filter([
            'Type' => $l->type->label(),
            'Référence' => $l->reference,
            'Éditeur' => $l->vendor?->name,
            'Application' => $l->application?->name,
            'Quantité' => $l->quantity ? trim($l->quantity.' '.$l->metric) : null,
            'Coût' => $l->cost !== null ? Number::format((float) $l->cost, locale: 'fr').' '.$l->currency.($l->billing_period ? ' ('.mb_strtolower($l->billing_period->label()).')' : '') : null,
            'Renouvellement' => $l->auto_renew ? 'automatique (à vérifier)' : 'manuel',
        ]);
        foreach ($details as $label => $value) {
            $mail->line("{$label} : {$value}");
        }

        $interval = License::alertIntervalDays() === 7 ? 'chaque semaine' : 'tous les '.License::alertIntervalDays().' jours';
        $mail->line(($this->reminder > 1 ? "Rappel n° {$this->reminder}. " : '')
            ."Ce rappel vous sera renvoyé {$interval} jusqu'au renouvellement : une fois la licence renouvelée, mettez à jour sa date d'échéance dans MeriMap.");

        if ($this->test) {
            $mail->line('_Ceci est un envoi de test déclenché depuis MeriMap : la licence n\'a pas changé._');
        }

        return $mail
            ->action('Voir la licence dans MeriMap', route('licenses.show', $l))
            ->salutation("Cordialement,\nMeriMap — Cartographie du SI");
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'kind' => 'license_expiring',
            'license_id' => $this->license->id,
            'title' => "Licence « {$this->license->name} »",
            'message' => ucfirst($this->headline()).' (le '.$this->license->expires_at->locale('fr')->translatedFormat('j F Y').').',
            'days_left' => $this->daysLeft,
            'test' => $this->test,
            'reminder' => $this->reminder,
            'url' => route('licenses.show', $this->license, absolute: false),
        ];
    }

    private static function days(int $n): string
    {
        return $n.' jour'.($n > 1 ? 's' : '');
    }
}
