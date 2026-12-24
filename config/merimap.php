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
        /*
         * Règle d'alerte : premier rappel N jours avant l'échéance (90 = 3 mois), puis un rappel
         * tous les M jours (7 = chaque semaine), même après l'expiration, jusqu'à ce que la date
         * d'échéance soit mise à jour dans MeriMap (renouvellement).
         */
        'alert_start_days' => (int) env('MERIMAP_LICENSE_ALERT_START_DAYS', 90),
        'alert_interval_days' => (int) env('MERIMAP_LICENSE_ALERT_INTERVAL_DAYS', 7),

        /* Heure d'envoi quotidienne des alertes. */
        'alert_time' => env('MERIMAP_LICENSE_ALERT_TIME', '07:00'),

        /* Sans destinataire désigné, les administrateurs sont prévenus. */
        'fallback_to_admins' => (bool) env('MERIMAP_LICENSE_FALLBACK_ADMINS', true),
    ],
];
