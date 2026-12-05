<?php

namespace App\Traits;

use App\Models\SlugHistorial;

/**
 * Para modelos con columna `slug`: cada vez que cambia, guarda la anterior para poder redirigirla.
 *
 * Funciona con cualquier guardado por Eloquent. Una actualización masiva por query builder no
 * dispara eventos y por tanto no deja historial. Para que el cambio de dirección y su historial se
 * guarden juntos, hay que guardar dentro de una transacción.
 */
trait ConHistorialDeSlugs
{
    /** Dirección que tenía la fila en la base justo antes de este guardado. */
    protected ?string $slugReemplazado = null;

    public static function bootConHistorialDeSlugs(): void
    {
        // Se lee de la base (con candado) y no de la copia en memoria: si otra petición ya había
        // cambiado la dirección, la que de verdad estaba publicada no se pierde.
        static::updating(function ($modelo) {
            $modelo->slugReemplazado = $modelo->isDirty('slug') && SlugHistorial::disponible()
                ? $modelo->newQueryWithoutScopes()->whereKey($modelo->getKey())->lockForUpdate()->value('slug')
                : null;
        });

        static::updated(function ($modelo) {
            if (! $modelo->wasChanged('slug') || ! SlugHistorial::disponible()) {
                return;
            }

            // Si recupera una dirección que ya tuvo, deja de ser "anterior": así no hay bucles.
            $modelo->historialDeSlugs()->where('slug', $modelo->slug)->delete();

            $anterior = $modelo->slugReemplazado;

            if (filled($anterior) && $anterior !== $modelo->slug) {
                SlugHistorial::updateOrCreate(
                    ['modelo_tipo' => $modelo->getMorphClass(), 'slug' => $anterior],
                    ['modelo_id' => $modelo->getKey()]
                );
            }
        });
    }

    public function historialDeSlugs()
    {
        return $this->hasMany(SlugHistorial::class, 'modelo_id')
            ->where('modelo_tipo', $this->getMorphClass());
    }

    /** ID del registro que usaba antes esa dirección, o null. */
    public static function idPorSlugAnterior(string $slug): ?int
    {
        if (! SlugHistorial::disponible()) {
            return null;
        }

        return SlugHistorial::where('modelo_tipo', (new static)->getMorphClass())
            ->where('slug', $slug)
            ->value('modelo_id');
    }

    /** La dirección fue de OTRO registro: reutilizarla rompería sus enlaces ya compartidos. */
    public static function slugReservado(string $slug, ?int $excluirId = null): bool
    {
        $id = static::idPorSlugAnterior($slug);

        return $id !== null && (int) $id !== (int) $excluirId;
    }
}
