<?php

namespace App\Models;

use App\Models\Concerns\LogsCatalogActivity;
use Database\Factories\PhoneModelFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Modèle de téléphone ou de tablette, commun à toutes les boutiques.
 * La marque sert plus tard au module de blocage à distance (un dispositif par marque).
 */
class PhoneModel extends Model
{
    /** @use HasFactory<PhoneModelFactory> */
    use HasFactory, LogsCatalogActivity;

    public const CATEGORIES = ['telephone' => 'Téléphone', 'tablette' => 'Tablette', 'autre' => 'Autre'];

    protected $fillable = ['brand', 'name', 'category', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function label(): string
    {
        return trim($this->brand.' '.$this->name);
    }

    public function categoryLabel(): string
    {
        return self::CATEGORIES[$this->category] ?? $this->category;
    }

    public function devices(): HasMany
    {
        return $this->hasMany(Device::class);
    }

    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }
}
