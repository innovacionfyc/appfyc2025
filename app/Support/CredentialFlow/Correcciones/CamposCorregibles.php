<?php

namespace App\Support\CredentialFlow\Correcciones;

use App\Models\CredentialFlow\Participante;
use App\Support\CredentialFlow\Participantes\CeldaCruda;
use App\Support\CredentialFlow\Participantes\DatosDeParticipante;
use App\Support\CredentialFlow\Participantes\Texto;
use App\Support\CredentialFlow\Participantes\ValidadorDatosComunes;
use App\Support\CredentialFlow\Participantes\ValidadorParticipante;

/**
 * Qué se puede corregir en el certificado de UNA persona con el editor de certificados, dónde se guarda y con qué reglas. Todo se guarda en la PARTICIPACIÓN
 * (la fila de esa persona en esa base): nunca en la base, en el evento compartido ni en otras participaciones.
 *
 *  - Identidad (nombre_completo, documento): las columnas de siempre, con el MISMO validador del importador y de «Editar participante». Solo para un certificado
 *    a la vez y con confirmación de identidad; el documento, además, solo un super-administrador.
 *  - intensidad_horaria y modalidad: las columnas individuales que ya existían (vacío = la de la base).
 *  - fecha, evento y ciudad: `datos_propios` (vacío = los de la base). Ver DatosDeParticipante::PROPIOS.
 *
 * La plantilla NO es un dato de la persona: se cambia para toda la base (cambio autorizado de plantilla), nunca para un certificado suelto.
 */
final class CamposCorregibles
{
    public const IDENTIDAD = ['nombre_completo', 'documento'];

    public const INDIVIDUALES = ['intensidad_horaria', 'modalidad'];

    public const PROPIOS = DatosDeParticipante::PROPIOS;

    /** Orden en que se muestran. */
    public const TODOS = ['nombre_completo', 'documento', 'fecha', 'intensidad_horaria', 'modalidad', 'ciudad', 'evento'];

    public const ETIQUETAS = [
        'nombre_completo' => 'Nombres y apellidos',
        'documento' => 'Tipo y número de documento',
        'fecha' => 'Fecha del evento',
        'intensidad_horaria' => 'Intensidad horaria',
        'modalidad' => 'Modalidad',
        'ciudad' => 'Ciudad',
        'evento' => 'Texto del evento',
    ];

    /** Datos impresos que puede cambiar cada campo (la modalidad y la ciudad también componen «Modalidad y ciudad»). */
    public const IMPRESOS = [
        'nombre_completo' => ['nombre_completo'],
        'documento' => ['documento'],
        'fecha' => ['fecha'],
        'intensidad_horaria' => ['intensidad_horaria'],
        'modalidad' => ['modalidad', 'modalidad_ciudad'],
        'ciudad' => ['ciudad', 'modalidad_ciudad'],
        'evento' => ['evento'],
    ];

    /** La columna individual de intensidad admite hasta 60 caracteres (ParticipanteRequest). */
    private const INTENSIDAD_MAX = 60;

    /**
     * Normaliza lo que pidió el administrador: `{campo: {valor: "…"}}` para escribir un valor o `{campo: {restaurar: true}}` para volver al de la base
     * (no aplica a nombre ni documento). Devuelve los cambios ya normalizados (null = volver al de la base) y los errores por campo.
     *
     * @return array{cambios: array<string,?string>, errores: array<string,string>}
     */
    public static function normalizar(mixed $entrada): array
    {
        if (! is_array($entrada) || $entrada === []) {
            return ['cambios' => [], 'errores' => ['cambios' => 'Elige al menos un dato para corregir.']];
        }
        $cambios = [];
        $errores = [];
        foreach ($entrada as $campo => $pedido) {
            if (! in_array($campo, self::TODOS, true)) {
                $errores[(string) $campo] = 'Este dato no se puede corregir desde el editor de certificados.';

                continue;
            }
            $etiqueta = self::ETIQUETAS[$campo];
            if (! is_array($pedido)) {
                $errores[$campo] = "{$etiqueta}: indica el valor nuevo.";

                continue;
            }
            if (($pedido['restaurar'] ?? false) === true) {
                if (in_array($campo, self::IDENTIDAD, true)) {
                    $errores[$campo] = "{$etiqueta} no se puede dejar vacío.";
                } else {
                    $cambios[$campo] = null;
                }

                continue;
            }
            $bruto = $pedido['valor'] ?? null;
            if (! is_string($bruto) || trim($bruto) === '') {
                $errores[$campo] = "{$etiqueta}: escribe el valor nuevo.";

                continue;
            }
            if (in_array($campo, self::IDENTIDAD, true)) {
                $cambios[$campo] = $bruto; // se valida con el otro dato de identidad de cada persona (ValidadorParticipante), en atributos()

                continue;
            }
            if (Texto::iniciaConFormula(trim($bruto))) {
                $errores[$campo] = "{$etiqueta} empieza por = + - o @: parece una fórmula y no se permite.";

                continue;
            }
            $r = ValidadorDatosComunes::validarCampo($campo, $bruto);
            if ($r['error'] !== null) {
                $errores[$campo] = $r['error'];

                continue;
            }
            if ($campo === 'intensidad_horaria' && mb_strlen((string) $r['valor']) > self::INTENSIDAD_MAX) {
                $errores[$campo] = "{$etiqueta} no puede superar los ".self::INTENSIDAD_MAX.' caracteres.';

                continue;
            }
            $cambios[$campo] = $r['valor'];
        }
        if ($cambios === [] && $errores === []) {
            $errores['cambios'] = 'Elige al menos un dato para corregir.';
        }

        return ['cambios' => $cambios, 'errores' => $errores];
    }

    /** ¿Se pide cambiar la identidad de la persona? */
    public static function tocaIdentidad(array $cambios): bool
    {
        return array_intersect(array_keys($cambios), self::IDENTIDAD) !== [];
    }

    /**
     * Los atributos de la participación que resultan de aplicar los cambios (sin guardarlos). Lanza si el nombre o el documento no pasan el validador de siempre.
     *
     * @param  array<string,?string>  $cambios  ya normalizados
     * @return array<string,mixed>
     *
     * @throws CorreccionInvalida
     */
    public static function atributos(Participante $p, array $cambios): array
    {
        $attrs = [];
        if (self::tocaIdentidad($cambios)) {
            $r = ValidadorParticipante::validar(
                CeldaCruda::texto((string) ($cambios['nombre_completo'] ?? $p->nombre_completo)),
                CeldaCruda::texto((string) ($cambios['documento'] ?? $p->documento)),
            );
            if (! $r->valido()) {
                throw new CorreccionInvalida(implode(' ', array_map(fn ($e) => $e->mensaje, $r->errores)));
            }
            $attrs['nombre_completo'] = $r->nombre;
            $attrs['documento'] = $r->documento;
            $attrs['documento_clave'] = $r->clave;
        }
        foreach (self::INDIVIDUALES as $campo) {
            if (array_key_exists($campo, $cambios)) {
                $attrs[$campo] = $cambios[$campo];
            }
        }
        $propios = array_intersect_key($cambios, array_flip(self::PROPIOS));
        if ($propios !== []) {
            $actuales = DatosDeParticipante::datosPropios($p);
            foreach ($propios as $campo => $valor) {
                if ($valor === null) {
                    unset($actuales[$campo]);
                } else {
                    $actuales[$campo] = $valor;
                }
            }
            ksort($actuales);
            $attrs['datos_propios'] = $actuales === [] ? null : $actuales;
        }

        return $attrs;
    }

    /** Copia EN MEMORIA de la participación con los atributos aplicados (nunca se guarda). */
    public static function propuesto(Participante $p, array $atributos): Participante
    {
        $copia = clone $p;
        $copia->forceFill($atributos);

        return $copia;
    }

    /** ¿Los atributos cambian algo de la participación? */
    public static function cambiaAlgo(Participante $p, array $atributos): bool
    {
        foreach ($atributos as $clave => $valor) {
            $actual = $p->getAttribute($clave);
            if ($clave === 'datos_propios') {
                $actual = DatosDeParticipante::datosPropios($p) ?: null;
            }
            if ($actual !== $valor && ! ($actual === '' && $valor === null)) {
                return true;
            }
        }

        return false;
    }
}
