<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** IMEI reçu en trop lors d'une réception : information pour le patron, sans effet sur le stock. */
class StockTransferExtra extends Model
{
    protected $fillable = ['stock_transfer_id', 'imei'];
}
