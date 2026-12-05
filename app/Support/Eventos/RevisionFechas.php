<?php

namespace App\Support\Eventos;

use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * Única fuente de las reglas de fechas de los eventos: la usan el guardado (crear, editar y duplicar)
 * y la consulta previa del formulario. Las advertencias se pueden confirmar; los errores no.
 */
class RevisionFechas
{
    public const MAX_DIAS_ADVERTENCIA = 31;

    /** Ningún programa de la oferta académica registrado ha superado 37 días. */
    public const MAX_DIAS_PERMITIDOS = 366;

    public const HORA_MINIMA = '06:00';

    public const HORA_MAXIMA = '22:00';

    /**
     * @return array{cambiaron: bool, resumen: ?string, errores: list<string>, advertencias: list<array{codigo: string, mensaje: string}>, confirmacion: ?string}
     */
    public static function evaluar(?string $inicio, ?string $fin, ?string $inicioActual = null, ?string $finActual = null): array
    {
        $i = VigenciaEvento::momento($inicio)?->startOfMinute();
        $f = VigenciaEvento::momento($fin)?->startOfMinute();
        $resultado = ['cambiaron' => false, 'resumen' => null, 'errores' => [], 'advertencias' => [], 'confirmacion' => null];

        if ($i === null || $f === null) {
            return $resultado;
        }

        $iActual = VigenciaEvento::momento($inicioActual)?->startOfMinute();
        $fActual = VigenciaEvento::momento($finActual)?->startOfMinute();
        $cambioInicio = $iActual === null || ! $i->equalTo($iActual);
        $resultado['cambiaron'] = $cambioInicio || $fActual === null || ! $f->equalTo($fActual);

        if ($f->lessThan($i)) {
            $resultado['errores'][] = 'La fecha final es anterior a la fecha inicial.';

            return $resultado;
        }

        $dias = (int) $i->startOfDay()->diffInDays($f->startOfDay()) + 1;
        $resultado['resumen'] = self::resumen($i, $f, $dias);

        // Un evento ya guardado no se vuelve a juzgar mientras sus fechas no cambien.
        if (! $resultado['cambiaron']) {
            return $resultado;
        }

        if ($f->greaterThan($i->addDays(self::MAX_DIAS_PERMITIDOS))) {
            $resultado['errores'][] = 'El evento dura más de '.self::MAX_DIAS_PERMITIDOS.' días. Revise el año de las fechas.';
        }

        $advertencias = [];
        $ahora = VigenciaEvento::ahora();

        $cruceDeAnoLegitimo = $i->month === 12 && $f->month === 1 && $f->year === $i->year + 1 && $dias <= self::MAX_DIAS_ADVERTENCIA;
        if ($i->year !== $f->year && ! $cruceDeAnoLegitimo) {
            $advertencias['anios_distintos'] = "La fecha inicial es de {$i->year} y la final de {$f->year}.";
        }
        if ($dias > self::MAX_DIAS_ADVERTENCIA) {
            $advertencias['duracion_larga'] = "El evento abarca {$dias} días calendario (más de ".self::MAX_DIAS_ADVERTENCIA.').';
        }
        if ($cambioInicio && $i->lessThan($ahora)) {
            $advertencias['inicio_pasado'] = 'La fecha inicial es anterior a la fecha y hora actuales.';
        }
        if (! self::todoElDia($i, $f) && (self::horaInusual($i) || self::horaInusual($f))) {
            $advertencias['horario_inusual'] = 'Hay un horario antes de las 6:00 a. m. o después de las 10:00 p. m.';
        }
        if ($i->equalTo($f)) {
            $advertencias['inicio_igual_fin'] = 'El inicio y la finalización tienen la misma fecha y hora.';
        }
        $limite = $ahora->addMonthsNoOverflow(12);
        if ($i->greaterThan($limite) || $f->greaterThan($limite)) {
            $advertencias['mas_de_12_meses'] = 'Hay una fecha a más de 12 meses de hoy.';
        }

        foreach ($advertencias as $codigo => $mensaje) {
            $resultado['advertencias'][] = compact('codigo', 'mensaje');
        }

        if ($advertencias !== []) {
            // Liga la confirmación a estas fechas y a estas advertencias exactas.
            $resultado['confirmacion'] = substr(sha1($i->format('Y-m-d H:i').'|'.$f->format('Y-m-d H:i').'|'.implode(',', array_keys($advertencias))), 0, 20);
        }

        return $resultado;
    }

    /**
     * Rechaza el guardado si hay errores o advertencias sin confirmar.
     *
     * @return list<string> Códigos de las advertencias aceptadas.
     */
    public static function exigir(array $datos, ?string $confirmacion, ?string $inicioActual = null, ?string $finActual = null): array
    {
        $r = self::evaluar($datos['fecha_hora_inicio'] ?? null, $datos['fecha_hora_fin'] ?? null, $inicioActual, $finActual);

        if ($r['cambiaron'] && $r['errores'] !== []) {
            throw ValidationException::withMessages(['fecha_hora_fin' => $r['errores'][0]]);
        }

        if ($r['confirmacion'] !== null && ! hash_equals($r['confirmacion'], (string) $confirmacion)) {
            throw ValidationException::withMessages([
                'confirmacion_fechas' => 'Revise y confirme las fechas antes de guardar: '.implode(' ', array_column($r['advertencias'], 'mensaje')),
            ]);
        }

        return array_column($r['advertencias'], 'codigo');
    }

    private static function todoElDia(CarbonImmutable $i, CarbonImmutable $f): bool
    {
        return $i->format('H:i') === '00:00' && $f->format('H:i') === '00:00';
    }

    private static function horaInusual(CarbonImmutable $momento): bool
    {
        $hora = $momento->format('H:i');

        return $hora < self::HORA_MINIMA || $hora > self::HORA_MAXIMA;
    }

    private static function resumen(CarbonImmutable $i, CarbonImmutable $f, int $dias): string
    {
        $fecha = fn (CarbonImmutable $m) => $m->locale('es')->translatedFormat('l j \d\e F \d\e Y');
        $hora = fn (CarbonImmutable $m) => $m->format('g:i').($m->hour < 12 ? ' a. m.' : ' p. m.');
        $conHora = ! self::todoElDia($i, $f);

        if ($dias === 1) {
            $horas = ! $conHora ? ', todo el día' : ($i->equalTo($f) ? ", a las {$hora($i)}" : ", de {$hora($i)} a {$hora($f)}");

            return ucfirst($fecha($i)).$horas.' · 1 día';
        }

        $desde = $fecha($i).($conHora ? ", {$hora($i)}," : '');
        $hasta = $fecha($f).($conHora ? ", {$hora($f)}" : '');

        return "Del {$desde} al {$hasta} · {$dias} días calendario";
    }
}
