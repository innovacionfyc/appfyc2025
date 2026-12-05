<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * Dirección pública que un registro tuvo antes. Se escribe desde el trait ConHistorialDeSlugs.
 */
class SlugHistorial extends Model
{
    protected $table = 'slug_historial';

    protected $fillable = [
        'modelo_tipo',
        'modelo_id',
        'slug',
    ];

    /**
     * Falso mientras el código esté publicado y la migración aún no haya corrido: en esa ventana
     * todo debe comportarse como antes, sin errores y sin cambiar ninguna dirección pública.
     */
    public static function disponible(): bool
    {
        return Schema::hasTable((new static)->getTable());
    }
}
