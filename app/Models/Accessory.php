<?php

namespace App\Models;

use App\Models\Concerns\LogsCatalogActivity;
use Database\Factories\AccessoryFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Fiche commune d'un accessoire. Chaque boutique en tient une ligne de stock (Product).
 */
class Accessory extends Model
{
    /** @use HasFactory<AccessoryFactory> */
    use HasFactory, LogsCatalogActivity;

    protected $fillable = ['name', 'category', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }
}
