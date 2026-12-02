<?php

namespace App\Support\CredentialFlow\Participantes;

use App\Models\CredentialFlow\Lote;
use App\Models\CredentialFlow\Participante;
use App\Support\CredentialFlow\CamposDinamicos;
use App\Support\CredentialFlow\Generacion\DatosCredencial;

/**
 * Adaptador entre los modelos de Credential Flow y el motor PDF: combina los datos por participante
 * (nombre_completo, documento) con el snapshot del lote (evento, fecha, intensidad_horaria y, si existen, modalidad, ciudad y textos configurables) y entrega un
 * DatosCredencial. El motor PDF nunca recibe modelos Eloquent.
 */
final class DatosDeParticipante
{
    public static function para(Participante $participante, Lote $lote): DatosCredencial
    {
        $comunes = $lote->datos_comunes ?? [];

        $datos = [
            'nombre_completo' => $participante->nombre_completo,
            'documento' => self::documentoParaImprimir((string) $participante->documento),
            'evento' => $comunes['evento'] ?? '',
            'fecha' => $comunes['fecha'] ?? '',
            // La del evento/base es la predeterminada; una excepción aprobada por participante la reemplaza. Nunca se inventan horas.
            'intensidad_horaria' => ($participante->intensidad_horaria ?? '') !== '' ? (string) $participante->intensidad_horaria : ($comunes['intensidad_horaria'] ?? ''),
        ];

        // Datos opcionales de la base (modalidad, ciudad, textos configurables): solo existen si el administrador los escribió. Nunca se completan ni se vacían.
        foreach (CamposDinamicos::COMUNES_OPCIONALES as $campo) {
            if (is_string($comunes[$campo] ?? null) && $comunes[$campo] !== '') {
                $datos[$campo] = $comunes[$campo];
            }
        }
        // Datos propios de la persona (fecha, evento o ciudad corregidos SOLO para su certificado con el editor de certificados): reemplazan a los de la base.
        foreach (self::datosPropios($participante) as $campo => $valor) {
            $datos[$campo] = $valor;
        }
        // La modalidad de la persona (un mismo Excel puede traer presenciales y virtuales) reemplaza a la de la base, igual que la intensidad individual.
        if (($modalidad = self::modalidadPropia($participante)) !== null) {
            $datos['modalidad'] = $modalidad;
        }
        // Modalidad impresa (regla única, ModalidadImpresa): una participación VIRTUAL dice siempre «Virtual -Sincrónico y Remoto», sin ciudad; las demás
        // conservan su texto. Campo derivado «modalidad_ciudad»: la modalidad ya resuelta (la propia manda) + la ciudad de la base. Solo existe si hay
        // modalidad; el snapshot lo descarta cuando el diseño no lo imprime (SnapshotCredencial), así que no cambia nada en las plantillas que no lo usan.
        $impresa = ModalidadImpresa::resolver($datos['modalidad'] ?? null, $datos['ciudad'] ?? null);
        if (isset($datos['modalidad'])) {
            $datos['modalidad'] = $impresa['modalidad'];
        }
        if ($impresa['modalidad_ciudad'] !== null) {
            $datos['modalidad_ciudad'] = $impresa['modalidad_ciudad'];
        }

        return DatosCredencial::fromArray($datos);
    }

    /** Campos de la base que una persona puede tener propios (`cf_participantes.datos_propios`). */
    public const PROPIOS = ['evento', 'fecha', 'ciudad'];

    /**
     * Datos propios VÁLIDOS de la persona (solo las claves permitidas y con texto); vacío si usa los de la base. Así una persona sin datos propios produce
     * exactamente el mismo certificado y la misma huella que antes.
     *
     * @return array<string,string>
     */
    public static function datosPropios(Participante $participante): array
    {
        $propios = $participante->datos_propios ?? null;
        if (! is_array($propios)) {
            return [];
        }
        $validos = [];
        foreach (self::PROPIOS as $campo) {
            if (is_string($propios[$campo] ?? null) && trim($propios[$campo]) !== '') {
                $validos[$campo] = $propios[$campo];
            }
        }

        return $validos;
    }

    /** Modalidad propia de la persona, o null si usa la de la base. */
    public static function modalidadPropia(Participante $participante): ?string
    {
        $m = trim((string) ($participante->modalidad ?? ''));

        return $m === '' ? null : $m;
    }

    /**
     * Cómo se IMPRIME el documento: una cédula de ciudadanía escrita solo con dígitos («C.C. 40343234») sale con puntos de miles («C.C. 40.343.234»).
     * Conserva todos los dígitos (también ceros a la izquierda). No cambia el dato guardado ni su clave (portal/OTP), ni otros tipos de documento
     * (pasaporte, PPT, C.E.…), ni un documento que ya traiga su propio formato.
     */
    public static function documentoParaImprimir(string $documento): string
    {
        if (preg_match('/^C\.C\.\s*(\d{4,})$/u', trim($documento), $m) !== 1) {
            return $documento;
        }

        return 'C.C. '.strrev(implode('.', str_split(strrev($m[1]), 3)));
    }
}
