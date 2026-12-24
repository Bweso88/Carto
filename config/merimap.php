<?php

return [
    /*
     * Inscription libre depuis la page de connexion.
     * false (par défaut) : outil interne, les comptes sont créés par un administrateur
     * avec « php artisan merimap:user ». Les routes /register répondent alors 404.
     */
    'registration' => (bool) env('MERIMAP_REGISTRATION', false),

    /* Fuseau horaire utilisé pour les échéances et l'heure d'envoi des alertes. */
    'timezone' => env('MERIMAP_TIMEZONE', 'Africa/Brazzaville'),

    'licenses' => [
        /* Seuils d'alerte par défaut (jours avant échéance) ; 0 = le jour de l'expiration. */
        'alert_days' => array_map('intval', explode(',', (string) env('MERIMAP_LICENSE_ALERT_DAYS', '90,30,15,7,1,0'))),

        /* Heure d'envoi quotidienne des alertes. */
        'alert_time' => env('MERIMAP_LICENSE_ALERT_TIME', '07:00'),

        /* Sans destinataire désigné, les administrateurs sont prévenus. */
        'fallback_to_admins' => (bool) env('MERIMAP_LICENSE_FALLBACK_ADMINS', true),
    ],
];
