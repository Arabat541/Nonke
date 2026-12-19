<?php

namespace Tests\Fixtures;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Modèle de test propre à une boutique, pour vérifier le filtre automatique.
 */
class ScopedThing extends Model
{
    use BelongsToShop;

    protected $table = 'scoped_things';

    protected $guarded = [];

    public static function createTable(): void
    {
        // Table temporaire : sous MySQL, un CREATE TABLE ordinaire validerait la
        // transaction du test et laisserait des données d'un test à l'autre.
        Schema::create('scoped_things', function (Blueprint $table) {
            $table->temporary();
            $table->id();
            $table->unsignedBigInteger('shop_id');
            $table->string('label');
            $table->timestamps();
        });
    }
}
