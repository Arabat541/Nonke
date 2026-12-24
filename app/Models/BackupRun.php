<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Un passage de la sauvegarde. Concerne toute l'application, pas une boutique. */
class BackupRun extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['finished_at' => 'datetime'];
    }

    public static function lastSuccess(): ?self
    {
        return self::whereNotNull('finished_at')->latest('finished_at')->first();
    }

    public static function isConfigured(): bool
    {
        return filled(config('backup.public_key')) && filled(config('backup.bucket'));
    }

    /** En production, une sauvegarde jamais réglée est aussi un retard. */
    public static function isLate(): bool
    {
        return (app()->isProduction() || self::isConfigured())
            && ! self::where('finished_at', '>=', now()->subHours(config('backup.late_after_hours')))->exists();
    }
}
