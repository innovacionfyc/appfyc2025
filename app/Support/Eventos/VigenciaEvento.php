<?php

namespace App\Support\Eventos;

use App\Models\Evento;
use Carbon\CarbonImmutable;

/**
 * Vigencia de un evento según sus fechas. Las fechas se guardan como hora local de Colombia y se
 * calcula siempre en esa zona. Solo lee: nunca modifica el evento.
 */
class VigenciaEvento
{
    public const ZONA = 'America/Bogota';

    public static function ahora(): CarbonImmutable
    {
        return CarbonImmutable::now(self::ZONA);
    }

    public static function momento(?string $fecha): ?CarbonImmutable
    {
        return filled($fecha) ? CarbonImmutable::parse($fecha, self::ZONA) : null;
    }

    /** Desde la hora exacta de finalización. Sin fecha de fin se usa la de inicio. */
    public static function haFinalizado(Evento $evento): bool
    {
        $fin = self::momento($evento->fecha_hora_fin ?? $evento->fecha_hora_inicio);

        return $fin !== null && self::ahora()->greaterThanOrEqualTo($fin);
    }

    /** La portada conserva los eventos hasta que termina el día en que finalizan. */
    public static function limitePortada(): string
    {
        return self::ahora()->startOfDay()->format('Y-m-d H:i:s');
    }

    /** @return array{finalizado: bool, archivado: bool, inscripcion_visible: bool} */
    public static function estadoPublico(Evento $evento): array
    {
        $finalizado = self::haFinalizado($evento);
        $archivado = (int) $evento->estado_id === Evento::ESTADO_ARCHIVADO;

        return [
            'finalizado' => $finalizado,
            'archivado' => $archivado,
            'inscripcion_visible' => ! $finalizado && ! $archivado,
        ];
    }
}
