<?php

namespace App\Support;

use App\Models\PodcastEpisodio;
use Illuminate\Database\Eloquent\Builder;

/**
 * Reglas de visibilidad pública del podcast, compartidas por el detalle y las interacciones.
 */
final class PodcastElegibilidad
{
    /**
     * Episodio activo, no eliminado, cuya temporada está activa y no eliminada. Null si no es elegible.
     * El soft delete de ambos queda excluido por los scopes de los modelos.
     */
    public static function episodioPorSlug(string $slug): ?PodcastEpisodio
    {
        return self::elegibles()->where('slug', $slug)->first();
    }

    /**
     * Episodio elegible que antes usaba esa dirección. Las mismas reglas de visibilidad: la dirección
     * antigua de un episodio no público no revela nada.
     */
    public static function episodioPorSlugAnterior(string $slug): ?PodcastEpisodio
    {
        $id = PodcastEpisodio::idPorSlugAnterior($slug);

        return $id ? self::elegibles()->find($id) : null;
    }

    /**
     * Por la dirección actual o una anterior. Para las interacciones desde una pestaña abierta antes
     * de renombrar; la página en sí redirige.
     */
    public static function episodioPorSlugVigenteOAnterior(string $slug): ?PodcastEpisodio
    {
        return self::episodioPorSlug($slug) ?? self::episodioPorSlugAnterior($slug);
    }

    private static function elegibles(): Builder
    {
        $activoId = EstadoResolver::activo();

        return PodcastEpisodio::with('temporada')
            ->where('estado_id', $activoId)
            ->whereHas('temporada', fn ($q) => $q->where('estado_id', $activoId));
    }
}
