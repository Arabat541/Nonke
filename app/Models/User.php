<?php

namespace App\Models;

use App\Support\Phone;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Activitylog\Contracts\Activity as ActivityContract;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['name', 'phone', 'email', 'password', 'shop_id', 'is_active'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, LogsActivity, Notifiable;

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        // Jamais le mot de passe ni le jeton de session.
        return LogOptions::defaults()
            ->useLogName('comptes')
            ->logOnly(['name', 'phone', 'email', 'shop_id', 'is_active'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    /**
     * Une modification de compte est rangée au journal de la boutique du compte (aucune pour un patron).
     */
    public function tapActivity(ActivityContract $activity, string $eventName): void
    {
        $activity->shop_id = $this->shop_id;
    }

    protected function phone(): Attribute
    {
        return Attribute::make(set: fn (?string $value) => $value === null ? null : Phone::normalize($value));
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function isPatron(): bool
    {
        return $this->hasRole('patron');
    }

    public function roleName(): ?string
    {
        return $this->getRoleNames()->first();
    }
}
