<?php

namespace App\Support\Eventos;

use App\Models\Evento;
use App\Models\Movimiento;

/**
 * Auditoría de eventos en `movimientos.metadata` (sin migración): valor anterior y nuevo de los campos
 * que deciden qué se publica y bajo qué dirección. No copia contenidos ni datos de contacto.
 */
class AuditoriaEvento
{
    public const CAMPOS = ['fecha_hora_inicio', 'fecha_hora_fin', 'estado_id', 'titulo', 'slug'];

    public static function foto(Evento $evento): array
    {
        $foto = [];
        foreach (self::CAMPOS as $campo) {
            $valor = $evento->getAttribute($campo);
            $foto[$campo] = match (true) {
                $valor === null => null,
                str_starts_with($campo, 'fecha_') => VigenciaEvento::momento((string) $valor)->format('Y-m-d H:i:s'),
                $campo === 'estado_id' => (int) $valor,
                default => (string) $valor,
            };
        }

        return $foto;
    }

    /** @return array<string, array{antes: mixed, despues: mixed}> Solo lo que cambió. */
    public static function cambios(array $antes, array $despues): array
    {
        $cambios = [];
        foreach (self::CAMPOS as $campo) {
            if (($antes[$campo] ?? null) !== ($despues[$campo] ?? null)) {
                $cambios[$campo] = ['antes' => $antes[$campo] ?? null, 'despues' => $despues[$campo] ?? null];
            }
        }

        return $cambios;
    }

    public static function registrar(string $tipo, Evento $evento, string $descripcion, array $extra = []): void
    {
        Movimiento::registrar($tipo, 'eventos', $descripcion, ['evento_id' => $evento->id] + $extra);
    }

    /** Estado que tenía el evento antes de su último archivado; Activo si no quedó registrado. */
    public static function estadoPrevioAlArchivo(Evento $evento): int
    {
        $ultimo = Movimiento::where('modulo', 'eventos')->where('tipo', 'archivo')
            ->where('metadata->evento_id', $evento->id)->latest('id')->first();
        $previo = (int) ($ultimo?->metadata['cambios']['estado_id']['antes'] ?? Evento::ESTADO_ACTIVO);

        return $previo === Evento::ESTADO_ARCHIVADO ? Evento::ESTADO_ACTIVO : $previo;
    }
}
