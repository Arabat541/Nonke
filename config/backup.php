<?php

/*
| Sauvegarde quotidienne chiffrée. La clé publique ferme les sauvegardes ; la clé secrète, qui les ouvre, n'est jamais sur
| le serveur : le patron la garde ailleurs (voir docs/mise-en-service.md).
*/

return [
    'disk' => 'sauvegardes',
    'public_key' => env('BACKUP_PUBLIC_KEY'),
    'bucket' => env('BACKUP_B2_BUCKET'),

    // Au-delà, l'accueil du patron affiche une alerte.
    'late_after_hours' => 36,

    // Temps consacré aux photos à chaque passage ; le reste part au passage suivant.
    'files_seconds' => 600,

    // Tables dont seule la structure est gardée.
    'without_rows' => ['sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'password_reset_tokens'],
];
