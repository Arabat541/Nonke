<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** IMEI lu pendant un inventaire ; device_id seulement si l'appareil est de la boutique inventoriée. */
class InventoryScan extends Model
{
    protected $fillable = ['inventory_id', 'imei', 'device_id'];
}
