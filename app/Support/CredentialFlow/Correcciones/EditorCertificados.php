<?php

namespace App\Support\CredentialFlow\Correcciones;

use App\Models\CredentialFlow\Emision;
use App\Models\CredentialFlow\Lote;
use App\Models\CredentialFlow\Participante;
use App\Models\CredentialFlow\Plantilla;
use App\Models\Movimiento;
use App\Models\Usuario;
use App\Support\CredentialFlow\CamposDinamicos;
use App\Support\CredentialFlow\Emisiones\AdministradorAutorizado;
use App\Support\CredentialFlow\Emisiones\AlmacenEmisiones;
use App\Support\CredentialFlow\Emisiones\DatosRequeridos;
use App\Support\CredentialFlow\Emisiones\DuplicadosEnEvento;
use App\Support\CredentialFlow\Emisiones\EmisionException;
use App\Support\CredentialFlow\Emisiones\EmisorLote;
use App\Support\CredentialFlow\Emisiones\EspacioDisco;
use App\Support\CredentialFlow\Emisiones\ServicioVistaPrevia;
use App\Support\CredentialFlow\Emisiones\SnapshotCredencial;
use App\Support\CredentialFlow\Generacion\GeneracionCredencialException;
use App\Support\CredentialFlow\Generacion\GeneradorCredencialPdf;
use App\Support\CredentialFlow\Generacion\PlanificadorQr;
use App\Support\CredentialFlow\Generacion\PlanificadorTexto;
use App\Support\CredentialFlow\LogSeguro;
use App\Support\CredentialFlow\Participantes\CorreosDeParticipante;
use App\Support\CredentialFlow\Participantes\DatosDeParticipante;
use App\Support\CredentialFlow\Participantes\ModalidadImpresa;
use App\Support\CredentialFlow\Plantillas\ArchivoPlantillas;
use App\Support\CredentialFlow\Portal\ServicioOtp;
use App\Support\CredentialFlow\Programacion\CandadoProgramacion;
use App\Support\CredentialFlow\Qa\ServicioQa;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Editor de certificados YA emitidos: corregir el certificado de UNA persona o de VARIOS seleccionados, viendo antes y después, y reemplazarlos por una versión
 * nueva sin perder el historial.
 *
 * Reutiliza el mecanismo oficial de versiones (el mismo de la reemisión individual y de ReemisorBase): snapshot congelado, PDF generado en staging fuera de
 * cualquier transacción, código nuevo y único, versión siguiente con `reemplaza_id`, la anterior revocada con «Reemplazada por la versión N…», PDF anterior
 * intacto y el índice único `participante_vigente` como barrera final. Lo nuevo es que el dato corregido se guarda en la MISMA transacción que la reemisión:
 * o quedan las dos cosas o ninguna (nunca un dato cambiado con el certificado viejo, ni al revés).
 *
 * Reglas:
 *  - El dato corregido es de la PARTICIPACIÓN (ver CamposCorregibles): nunca se toca la base, el evento compartido ni a otras personas.
 *  - Solo se reemite lo que el administrador eligió y que realmente CAMBIA lo impreso; nada más se reemite automáticamente.
 *  - Oficiales y pruebas internas (QA) van por separado, cada grupo todo o nada; QA solo si se pidió expresamente.
 *  - Se confirma contra la huella del plan revisado y exige haber abierto la vista previa del PDF. Si algo cambió, no se ejecuta nada.
 *  - La misma operación (clave de idempotencia) nunca se aplica dos veces: un doble clic o un reintento devuelven el resultado ya guardado.
 *  - Nunca envía correos.
 */
final class EditorCertificados
{
    public const OFICIALES = 'oficiales';

    public const QA = 'qa';

    public const LIMITE = EmisorLote::LIMITE;

    public const MOTIVO_MIN = 10;

    public const MOTIVO_MAX = 500;

    public const COMPLETO = 'COMPLETO';

    public const PARCIAL = 'PARCIAL';

    public const SIN_CAMBIOS = 'SIN_CAMBIOS';

    public const YA_APLICADA = 'YA_APLICADA';

    /** Marca en el motivo de la versión reemplazada: distingue una corrección de este editor de una reemisión. */
    public const MARCA_CORRECCION = '(corrección del certificado)';

    /** Roles que pueden corregir UN certificado (los mismos de la reemisión individual). */
    public const ROLES_INDIVIDUAL = ['super-admin', 'admin'];

    /** Varios certificados a la vez o el documento de identidad: solo super-administrador. */
    public const ROLES_AMPLIADO = ['super-admin'];

    private const MINUTOS_VISTA_PREVIA = 120;

    public function __construct(private readonly ServicioVistaPrevia $vistaPrevia, private readonly ServicioQa $qa) {}

    // ── Permisos ─────────────────────────────────────────────────────────────

    public static function rol(?Usuario $usuario): ?string
    {
        return $usuario?->loadMissing('perfilOrganizador.rol')->rol;
    }

    /** @return array{individual:bool, masiva:bool, documento:bool} */
    public static function permisos(?Usuario $usuario): array
    {
        $rol = self::rol($usuario);

        return [
            'individual' => in_array($rol, self::ROLES_INDIVIDUAL, true),
            'masiva' => in_array($rol, self::ROLES_AMPLIADO, true),
            'documento' => in_array($rol, self::ROLES_AMPLIADO, true),
        ];
    }

    /**
     * @param  array<string,?string>  $cambios
     *
     * @throws EmisionException
     */
    public static function exigirPermiso(?Usuario $usuario, int $seleccionados, array $cambios): void
    {
        $p = self::permisos($usuario);
        if (! $p['individual']) {
            throw new EmisionException(EmisionException::NO_AUTORIZADO, 'No tienes permiso para corregir certificados.', 403);
        }
        if ($seleccionados > 1 && ! $p['masiva']) {
            throw new EmisionException(EmisionException::NO_AUTORIZADO, 'Corregir varios certificados a la vez es solo para un super-administrador. Puedes corregirlos de uno en uno.', 403);
        }
        if (array_key_exists('documento', $cambios) && ! $p['documento']) {
            throw new EmisionException(EmisionException::NO_AUTORIZADO, 'Cambiar el documento de identidad de un certificado es solo para un super-administrador.', 403);
        }
    }

    // ── Plan (no escribe nada) ───────────────────────────────────────────────

    /**
     * Qué pasaría con cada certificado seleccionado, SIN escribir nada: antes y después de lo impreso, cuáles se reemplazan, cuáles quedan igual o fuera y por
     * qué, y si algo impide ejecutar (en ese caso no se ejecuta nada).
     *
     * @param  array<int,int|string>  $emisionIds
     * @param  array<string,?string>  $cambios  normalizados (CamposCorregibles::normalizar)
     * @return array<string,mixed>
     */
    public function planear(Lote $lote, array $emisionIds, array $cambios, bool $incluirQa): array
    {
        $ids = array_values(array_unique(array_map('intval', $emisionIds)));
        sort($ids);
        $emisiones = Emision::query()->whereIn('id', $ids)->get()->keyBy('id');
        $participantes = Participante::withTrashed()->whereIn('id', $emisiones->pluck('participante_id'))->get()->keyBy('id');
        $plantillas = [self::OFICIALES => $lote->plantilla, self::QA => $this->qa->plantillaPara($lote)];
        $bases = [];

        $items = [];
        $huellas = [];
        $bloqueo = null;
        $detalles = [];

        foreach ($ids as $id) {
            $e = $emisiones[$id] ?? null;
            $p = $e ? ($participantes[$e->participante_id] ?? null) : null;
            $grupo = $p?->es_control_qa ? self::QA : self::OFICIALES;
            $item = ['emision_id' => $id, 'grupo' => $grupo, 'estado' => 'excluido', 'motivo' => null, 'cambios' => [], 'otras_diferencias' => []]
                + ($e && $p ? $this->ficha($e, $p, $lote) : ['nombre' => null]);

            $fuera = match (true) {
                $e === null || $p === null => 'Este certificado no existe.',
                (int) $e->lote_id !== $lote->id || (int) $p->lote_id !== $lote->id => 'Este certificado no pertenece a esta base.',
                ! $e->vigente() => 'Este certificado ya no está vigente (fue revocado o reemplazado). Corrige su versión vigente.',
                $p->trashed() => 'La persona fue retirada de la base.',
                $grupo === self::QA && ! $incluirQa => 'Es una prueba interna (QA) y no se incluyeron las pruebas internas.',
                default => null,
            };
            if ($fuera !== null) {
                $items[] = ['motivo' => $fuera] + $item;

                continue;
            }

            $plantilla = $plantillas[$grupo];
            if ($plantilla === null) {
                $bloqueo ??= $this->error($grupo === self::QA ? EmisionException::VARIANTE_QA_FALTANTE : EmisionException::PLANTILLA_NO_DISPONIBLE,
                    $grupo === self::QA ? 'La plantilla de esta base no tiene su variante de pruebas internas (QA).' : 'La plantilla de esta base ya no está disponible.');
                $items[] = ['motivo' => 'No hay plantilla con la que generarlo.'] + $item;

                continue;
            }

            try {
                $bases[$grupo] ??= SnapshotCredencial::cargarPlantilla($plantilla);
                [, $hashBase] = $bases[$grupo];
                $atributos = CamposCorregibles::atributos($p, $cambios);
                $propuesto = CamposCorregibles::propuesto($p, $atributos);
                $snapshot = SnapshotCredencial::capturar($propuesto, $lote, $plantilla, $hashBase);
            } catch (CorreccionInvalida $ex) {
                $detalles[] = ['emision_id' => $id, 'nombre' => $item['nombre'], 'mensaje' => $ex->getMessage()];
                $items[] = ['estado' => 'bloqueado', 'motivo' => $ex->getMessage()] + $item;

                continue;
            } catch (GeneracionCredencialException $ex) {
                $bloqueo ??= $this->error($ex->codigo, $ex->getMessage());
                $items[] = ['estado' => 'bloqueado', 'motivo' => $ex->getMessage()] + $item;

                continue;
            }

            $diferencias = $this->diferencias((array) $e->datos_snapshot, $snapshot->datos, $cambios);
            $item['cambios'] = $diferencias['pedidas'];
            $item['otras_diferencias'] = array_merge($diferencias['otras'], $this->otrasRazones($e, $plantilla, $hashBase));

            if ($diferencias['pedidas'] === []) {
                $item['estado'] = 'sin_cambios';
                $item['motivo'] = CamposCorregibles::cambiaAlgo($p, $atributos)
                    ? 'La plantilla de este certificado no imprime ese dato: corregirlo no cambiaría el PDF.'
                    : 'Ya tiene ese valor: no hace falta reemplazarlo.';
                $items[] = $item;

                continue;
            }

            // Lo que impediría generarlo (largo del texto, QR, dato que exige el diseño) y la identidad: se revisa ANTES de ejecutar, para todos.
            $problema = $this->problemaDe($lote, $plantilla, $grupo, $p, $propuesto, $snapshot, $e, $cambios);
            if ($problema !== null) {
                $detalles[] = ['emision_id' => $id, 'nombre' => $item['nombre'], 'mensaje' => $problema];
                $items[] = ['estado' => 'bloqueado', 'motivo' => $problema] + $item;

                continue;
            }

            $item['estado'] = 'corregir';
            $items[] = $item;
            $huellas[] = [$id, (string) $e->pdf_hash, SnapshotCredencial::huella($p, $lote, $plantilla), $snapshot->huella];
        }

        $porGrupo = [self::OFICIALES => 0, self::QA => 0];
        foreach ($items as $i) {
            if ($i['estado'] === 'corregir') {
                $porGrupo[$i['grupo']]++;
            }
        }

        if ($bloqueo === null && $detalles !== []) {
            $bloqueo = $this->error(EmisionException::PREVALIDACION_FALLIDA, 'Hay '.count($detalles).' certificado(s) que no se pueden corregir así. No se corregirá ninguno hasta resolverlo.', $detalles);
        }
        if ($bloqueo === null && max($porGrupo) > self::LIMITE) {
            $bloqueo = $this->error('LIMITE_SUPERADO', 'Se pueden corregir hasta '.self::LIMITE.' certificados por grupo en una operación. Selecciona menos.');
        }
        if ($bloqueo === null && array_sum($porGrupo) > 0) {
            $bloqueo = $this->bloqueoGeneral($lote, $porGrupo, $plantillas);
        }

        return [
            'certificados' => $items,
            'resumen' => [
                'seleccionados' => count($ids),
                'a_corregir' => array_sum($porGrupo),
                'oficiales' => $porGrupo[self::OFICIALES],
                'qa' => $porGrupo[self::QA],
                'sin_cambios' => count(array_filter($items, fn ($i) => $i['estado'] === 'sin_cambios')),
                'excluidos' => count(array_filter($items, fn ($i) => $i['estado'] === 'excluido')),
                'bloqueados' => count(array_filter($items, fn ($i) => $i['estado'] === 'bloqueado')),
            ],
            'campos' => array_map(fn (string $c) => ['campo' => $c, 'etiqueta' => CamposCorregibles::ETIQUETAS[$c], 'valor' => $cambios[$c], 'restaurar' => $cambios[$c] === null], array_keys($cambios)),
            'bloqueo' => $bloqueo,
            'huella' => self::huellaPlan($lote, $ids, $cambios, $incluirQa, $plantillas, $huellas),
        ];
    }

    // ── Vista previa ─────────────────────────────────────────────────────────

    /**
     * PDF que saldría para ese certificado con los cambios (en memoria; no escribe nada ni cuenta como descarga). Abrirla deja constancia, para este
     * administrador y este plan, de que vio la vista previa (requisito para confirmar).
     *
     * @param  array<string,?string>  $cambios
     *
     * @throws EmisionException|GeneracionCredencialException|CorreccionInvalida
     */
    public function pdfPropuesto(Lote $lote, Emision $emision, array $cambios, Usuario $usuario, ?string $huellaPlan): string
    {
        $p = $this->participanteDe($lote, $emision) ?? throw new EmisionException(EmisionException::PARTICIPANTE_NO_DISPONIBLE, 'Este certificado no pertenece a esta base.', 404);
        $plantilla = $p->es_control_qa ? $this->qa->plantillaPara($lote) : $lote->plantilla;
        if ($plantilla === null) {
            throw new EmisionException(EmisionException::PLANTILLA_NO_DISPONIBLE, 'No hay plantilla con la que generar este certificado.', 409);
        }
        $bytes = GeneradorCredencialPdf::generar($plantilla, DatosDeParticipante::para(CamposCorregibles::propuesto($p, CamposCorregibles::atributos($p, $cambios)), $lote));
        if (is_string($huellaPlan) && preg_match('/^[a-f0-9]{64}$/', $huellaPlan) === 1) {
            Cache::put(self::claveVistaPrevia($usuario, $huellaPlan), true, now()->addMinutes(self::MINUTOS_VISTA_PREVIA));
        }

        return $bytes;
    }

    /** La participación de un certificado de esta base (null si no es de esta base). */
    public function participanteDe(Lote $lote, Emision $emision): ?Participante
    {
        if ((int) $emision->lote_id !== $lote->id) {
            return null;
        }
        $p = Participante::withTrashed()->find($emision->participante_id);

        return $p && (int) $p->lote_id === $lote->id ? $p : null;
    }

    // ── Aplicar ──────────────────────────────────────────────────────────────

    /**
     * Aplica la corrección revisada. Oficiales primero y después QA, cada grupo todo o nada. Repetir la misma operación devuelve lo ya hecho (no duplica nada).
     *
     * @param  array<int,int|string>  $emisionIds
     * @param  array<string,?string>  $cambios
     * @return array<string,mixed>
     *
     * @throws EmisionException si no se pudo empezar (permiso, plan cambiado, bloqueo, vista previa, otra corrección en curso): no se escribió nada
     */
    public function aplicar(Lote $lote, array $emisionIds, array $cambios, bool $incluirQa, string $huella, string $operacion, string $motivo, Usuario $usuario): array
    {
        self::exigirPermiso($usuario, count(array_unique(array_map('intval', $emisionIds))), $cambios);
        if (! Str::isUuid($operacion)) {
            throw new EmisionException('OPERACION_INVALIDA', 'Falta la clave de la operación. Vuelve a revisar los cambios.', 422);
        }
        $motivo = trim($motivo);
        if (mb_strlen($motivo) < self::MOTIVO_MIN || mb_strlen($motivo) > self::MOTIVO_MAX) {
            throw new EmisionException('MOTIVO_INVALIDO', 'El motivo debe tener entre '.self::MOTIVO_MIN.' y '.self::MOTIVO_MAX.' caracteres.', 422);
        }
        if (($previo = $this->resultadoGuardado($lote, $operacion)) !== null) {
            return $previo;
        }

        return AdministradorAutorizado::corregir($usuario, $lote->id, function () use ($lote, $emisionIds, $cambios, $incluirQa, $huella, $operacion, $motivo, $usuario) {
            // Dentro del cerrojo: un segundo clic que esperó al primero encuentra aquí lo ya hecho.
            if (($previo = $this->resultadoGuardado($lote, $operacion)) !== null) {
                return $previo;
            }
            $plan = $this->planear($lote->fresh(), $emisionIds, $cambios, $incluirQa);
            if (! hash_equals($plan['huella'], $huella)) {
                throw new EmisionException(EmisionException::PLAN_DESACTUALIZADO, 'Los certificados o sus datos cambiaron desde que revisaste los cambios. No se corrigió nada: vuelve a revisar.', 409);
            }
            if ($plan['bloqueo'] !== null) {
                throw new EmisionException($plan['bloqueo']['code'], $plan['bloqueo']['message'], 409, $plan['bloqueo']['detalles']);
            }
            if ($plan['resumen']['a_corregir'] === 0) {
                throw new EmisionException(EmisionException::SIN_DESACTUALIZADAS, 'Ningún certificado seleccionado cambia con estos datos: no hay nada que reemplazar.', 409);
            }
            if (! Cache::has(self::claveVistaPrevia($usuario, $plan['huella']))) {
                throw new EmisionException(EmisionException::VISTA_PREVIA_PENDIENTE, 'Abre la vista previa del PDF corregido antes de confirmar.', 409);
            }

            $grupos = [];
            $fallo = false;
            foreach ([self::OFICIALES, self::QA] as $grupo) {
                $ids = array_column(array_filter($plan['certificados'], fn ($i) => $i['estado'] === 'corregir' && $i['grupo'] === $grupo), 'emision_id');
                if ($ids === []) {
                    continue;
                }
                if ($fallo) {
                    $grupos[$grupo] = ['estado' => 'no_intentado', 'total' => count($ids), 'reemplazos' => []];

                    continue;
                }
                try {
                    $grupos[$grupo] = ['estado' => 'hecho', 'total' => count($ids)] + $this->ejecutarGrupo($lote, $grupo, $ids, $cambios, $motivo, $usuario, $operacion, $plan['huella']);
                } catch (EmisionException|GeneracionCredencialException $e) {
                    $fallo = true;
                    $grupos[$grupo] = ['estado' => 'fallo', 'total' => count($ids), 'reemplazos' => [], 'error' => ['code' => $e->codigo, 'message' => $e->getMessage()]];
                } catch (Throwable $e) {
                    $fallo = true;
                    Log::error('Credential Flow: error al corregir certificados', ['lote' => $lote->id, 'grupo' => $grupo, 'error' => LogSeguro::resumen($e)]);
                    $grupos[$grupo] = ['estado' => 'fallo', 'total' => count($ids), 'reemplazos' => [],
                        'error' => ['code' => 'ERROR_INESPERADO', 'message' => 'No se pudo completar este grupo. Sus certificados siguen intactos.']];
                }
            }

            $hechos = array_sum(array_map(fn ($g) => count($g['reemplazos']), $grupos));

            return [
                'estado' => $hechos === 0 ? self::SIN_CAMBIOS : ($fallo ? self::PARCIAL : self::COMPLETO),
                'operacion' => $operacion,
                'ya_aplicada' => false,
                'grupos' => $grupos,
                'nuevas' => $this->nuevas($lote, $operacion),
                'correos_enviados' => 0,
            ];
        });
    }

    /**
     * @param  array<int,int>  $ids
     * @param  array<string,?string>  $cambios
     * @return array{reemplazos:array<int,int>, integridad:array{nuevas:int, anteriores:int, fallidas:array<int,int>}}
     */
    private function ejecutarGrupo(Lote $lote, string $grupo, array $ids, array $cambios, string $motivo, Usuario $usuario, string $operacion, string $huellaPlan): array
    {
        $plantilla = $grupo === self::QA ? $this->qa->plantillaPara($lote) : $lote->plantilla;
        [$base, $hashBase] = SnapshotCredencial::cargarPlantilla($plantilla);
        $anteriores = Emision::query()->whereIn('id', $ids)->orderBy('id')->get();
        $participantes = Participante::query()->whereIn('id', $anteriores->pluck('participante_id'))->get()->keyBy('id');
        $pagina = GeneradorCredencialPdf::tamanoPagina($base, ['plantilla' => $plantilla->id]);

        // 1: lo que se va a escribir, calculado y validado antes de tocar nada.
        $preparados = [];
        foreach ($anteriores as $a) {
            $p = $participantes[$a->participante_id] ?? throw $this->cambiaron();
            $atributos = CamposCorregibles::atributos($p, $cambios);
            $snapshot = SnapshotCredencial::capturar(CamposCorregibles::propuesto($p, $atributos), $lote, $plantilla, $hashBase);
            PlanificadorTexto::planificar($snapshot->diseno, $snapshot->datosCredencial(), $pagina, $snapshot->schemaVersion);
            PlanificadorQr::planificar($snapshot->diseno, $pagina, $snapshot->schemaVersion);
            $preparados[$a->id] = ['atributos' => $atributos, 'snapshot' => $snapshot, 'huella_antes' => SnapshotCredencial::huella($p, $lote, $plantilla),
                'clave_antes' => (string) $p->documento_clave];
        }

        // 2: PDF en staging, fuera de cualquier transacción.
        EspacioDisco::exigir(EspacioDisco::estimarEmisiones($anteriores->count(), strlen($base)), AlmacenEmisiones::disco()->path(''));
        $staging = AlmacenEmisiones::directorioStaging($operacion.'-'.$grupo);
        $generados = [];
        $movidos = [];

        try {
            foreach ($anteriores->values() as $i => $a) {
                $s = $preparados[$a->id]['snapshot'];
                $bytes = GeneradorCredencialPdf::generarDesde($s->diseno, $base, $s->datosCredencial(), $s->schemaVersion, ['participante' => $a->participante_id], $s->urlVerificacion());
                $ruta = AlmacenEmisiones::rutaStaging($operacion.'-'.$grupo, $i);
                AlmacenEmisiones::guardarStaging($ruta, $bytes);
                $generados[$a->id] = ['staging' => $ruta, 'hash' => hash('sha256', $bytes), 'bytes' => strlen($bytes), 'final' => AlmacenEmisiones::rutaNueva()];
                unset($bytes);
                gc_collect_cycles();
            }

            // 3: fase crítica. Orden de bloqueo de siempre: base → plantilla (compartido) → participantes → emisiones.
            $reemplazos = DB::transaction(function () use ($lote, $grupo, $plantilla, $anteriores, $preparados, $generados, $operacion, $motivo, $usuario, $huellaPlan, $cambios, &$movidos) {
                $loteActual = Lote::lockForUpdate()->find($lote->id);
                $plantillaActual = Plantilla::query()->sharedLock()->find($plantilla->id);
                $pids = $anteriores->pluck('participante_id')->all();
                $bloqueados = Participante::query()->whereIn('id', $pids)->lockForUpdate()->get()->keyBy('id');
                $vigentes = Emision::query()->whereIn('id', $anteriores->pluck('id'))->lockForUpdate()->get()->keyBy('id');
                if (! $loteActual || ! $plantillaActual || $bloqueados->count() !== count($pids) || $vigentes->count() !== $anteriores->count()) {
                    throw $this->cambiaron();
                }
                CandadoProgramacion::exigirLibre($loteActual->id);
                ArchivoPlantillas::exigirVigente($plantillaActual, $grupo === self::QA);
                if ($grupo === self::OFICIALES) {
                    $this->vistaPrevia->exigir($loteActual);
                }
                $versiones = Emision::query()->whereIn('participante_id', $pids)->groupBy('participante_id')->selectRaw('participante_id, MAX(version) AS maxima')->pluck('maxima', 'participante_id');

                $reemplazos = [];
                foreach ($anteriores as $a) {
                    $anterior = $vigentes[$a->id];
                    $persona = $bloqueados[$a->participante_id];
                    $prep = $preparados[$a->id];
                    // Otro administrador pudo reemitir, revocar o editar mientras se generaban los PDF: entonces no se corrige nada de este grupo.
                    if (! $anterior->vigente() || (int) $anterior->lote_id !== $loteActual->id || ! hash_equals((string) $anterior->pdf_hash, (string) $a->pdf_hash)
                        || ! hash_equals($prep['huella_antes'], SnapshotCredencial::huella($persona, $loteActual, $plantillaActual))) {
                        throw $this->cambiaron();
                    }

                    // El dato corregido se guarda AQUÍ, en la misma transacción: si algo falla después, se revierte junto con todo lo demás.
                    $persona->forceFill($prep['atributos'])->save();
                    if (! hash_equals($prep['snapshot']->huella, SnapshotCredencial::huella($persona->refresh(), $loteActual, $plantillaActual))) {
                        throw $this->cambiaron();
                    }
                    if (CamposCorregibles::tocaIdentidad($cambios)) {
                        $this->exigirIdentidadLibre($loteActual, $persona);
                    }

                    $version = (int) $versiones[$a->participante_id] + 1;
                    $anterior->update(['estado' => Emision::REVOCADA, 'participante_vigente' => null, 'revocado_at' => now(), 'revocado_por' => $usuario->id,
                        'motivo_revocacion' => "Reemplazada por la versión {$version} ".self::MARCA_CORRECCION.". Motivo: {$motivo}"]);

                    $g = $generados[$a->id];
                    AlmacenEmisiones::mover($g['staging'], $g['final']);
                    $movidos[] = $g['final'];
                    $s = $prep['snapshot'];

                    $nueva = Emision::create([
                        'codigo' => $s->codigo,
                        'participante_id' => $persona->id,
                        'lote_id' => $loteActual->id,
                        'plantilla_id' => $plantillaActual->id,
                        'version' => $version,
                        'reemplaza_id' => $anterior->id,
                        'estado' => Emision::EMITIDA,
                        'participante_vigente' => $persona->id,
                        'datos_snapshot' => $s->datos,
                        'diseno_snapshot' => $s->diseno,
                        'schema_version' => $s->schemaVersion,
                        'plantilla_pdf_hash' => $s->plantillaPdfHash,
                        'generador_snapshot' => $s->generador,
                        'pdf_archivo' => $g['final'],
                        'pdf_hash' => $g['hash'],
                        'pdf_bytes' => $g['bytes'],
                        'emitido_at' => now(),
                        'emitido_por' => $usuario->id,
                        'operacion' => $operacion,
                    ]);
                    $reemplazos[$anterior->id] = $nueva->id;
                }

                // Un solo Movimiento por grupo, sin datos personales: qué base, qué campos, por qué, quién y qué versión reemplazó a cuál.
                Movimiento::registrar(
                    tipo: 'registro',
                    modulo: 'credential-flow',
                    descripcion: 'Se corrigieron certificados emitidos de Credential Flow (editor de certificados)',
                    extra: ['lote_id' => $loteActual->id, 'grupo' => $grupo, 'operacion' => $operacion, 'total' => count($reemplazos), 'campos' => array_keys($cambios),
                        'restaurados' => array_keys(array_filter($cambios, fn ($v) => $v === null)), 'motivo' => $motivo, 'autorizado_por' => $usuario->id,
                        'huella_plan' => $huellaPlan, 'reemplazos' => $reemplazos] + array_filter(['programacion_activa_id' => CandadoProgramacion::activaId($loteActual->id)]),
                );

                return $reemplazos;
            });
        } catch (UniqueConstraintViolationException) {
            $this->limpiar($movidos);
            throw $this->cambiaron();
        } catch (Throwable $e) {
            $this->limpiar($movidos);
            throw $e;
        } finally {
            AlmacenEmisiones::borrarDirectorio($staging);
        }

        // Con el documento cambiado, los códigos de acceso al portal pedidos con el documento anterior dejan de servir (igual que «Editar participante»).
        foreach ($anteriores as $a) {
            $persona = Participante::find($a->participante_id);
            if ($persona && $preparados[$a->id]['clave_antes'] !== (string) $persona->documento_clave) {
                foreach (app(CorreosDeParticipante::class)->normalizadosActuales($persona) as $correo) {
                    ServicioOtp::invalidarPendientes($preparados[$a->id]['clave_antes'], $correo);
                }
            }
        }

        // Integridad DESPUÉS: cada PDF nuevo y cada PDF reemplazado, contra su huella registrada. No se oculta un fallo: se informa.
        $integridad = ['nuevas' => 0, 'anteriores' => 0, 'fallidas' => []];
        foreach (Emision::query()->whereIn('id', array_merge(array_keys($reemplazos), array_values($reemplazos)))->get() as $e) {
            try {
                AlmacenEmisiones::rutaFisicaVerificada($e);
                $integridad[isset($reemplazos[$e->id]) ? 'anteriores' : 'nuevas']++;
            } catch (EmisionException) {
                $integridad['fallidas'][] = $e->id;
            }
        }

        return ['reemplazos' => $reemplazos, 'integridad' => $integridad];
    }

    // ── Historial ────────────────────────────────────────────────────────────

    /**
     * Todas las versiones del certificado de esa persona en esa base, de la más reciente a la más antigua, con lo que cambió en lo impreso respecto a la
     * versión anterior, quién y cuándo, y por qué se reemplazó.
     *
     * @return list<array<string,mixed>>
     */
    public function historial(Emision $emision): array
    {
        $versiones = Emision::query()->where('participante_id', $emision->participante_id)->orderBy('version')
            ->with(['emisor:id,correo_principal', 'revocador:id,correo_principal'])->get();
        $salida = [];
        $previa = null;
        foreach ($versiones as $v) {
            $salida[] = [
                'id' => $v->id,
                'version' => $v->version,
                'codigo' => $v->codigo,
                'estado' => $v->estado,
                'reemplaza_id' => $v->reemplaza_id,
                'emitido_at' => $v->emitido_at?->toIso8601String(),
                'emitido_por' => $v->emisor?->correo_principal,
                'revocado_at' => $v->revocado_at?->toIso8601String(),
                'revocado_por' => $v->revocador?->correo_principal,
                'motivo_revocacion' => $v->motivo_revocacion,
                // Hecha con este editor: la versión anterior quedó «Reemplazada por la versión N (corrección del certificado)…» (no una reemisión masiva).
                'correccion' => $previa !== null && str_contains((string) $previa->motivo_revocacion, self::MARCA_CORRECCION),
                'cambios' => $previa === null ? [] : $this->diferencias((array) $previa->datos_snapshot, (array) $v->datos_snapshot, [])['otras'],
                'plantilla_cambio' => $previa !== null && (int) $previa->plantilla_id !== (int) $v->plantilla_id,
            ];
            $previa = $v;
        }

        return array_reverse($salida);
    }

    // ── Internos ─────────────────────────────────────────────────────────────

    /** @return array<string,mixed> */
    private function ficha(Emision $e, Participante $p, Lote $lote): array
    {
        $general = (string) (($lote->datos_comunes ?? [])['modalidad'] ?? '');
        $propia = DatosDeParticipante::modalidadPropia($p);

        return [
            'participante_id' => $p->id,
            'nombre' => (string) ($e->datos_snapshot['nombre_completo'] ?? $p->nombre_completo),
            'documento' => (string) ($e->datos_snapshot['documento'] ?? $p->documento),
            'version' => (int) $e->version,
            'codigo' => $e->codigo,
            'virtual' => ModalidadImpresa::esVirtual($propia ?? $general),
        ];
    }

    /**
     * Diferencias de lo IMPRESO entre dos snapshots. `pedidas` = las que vienen de los campos elegidos; `otras` = las que cambiarían igual porque la base o
     * la plantilla cambiaron después de emitir (se muestran aparte para que nadie se sorprenda).
     *
     * @param  array<string,?string>  $cambios
     * @return array{pedidas:list<array{campo:string, etiqueta:string, antes:?string, despues:?string}>, otras:list<array{campo:string, etiqueta:string, antes:?string, despues:?string}>}
     */
    private function diferencias(array $antes, array $despues, array $cambios): array
    {
        $afectados = [];
        foreach (array_keys($cambios) as $c) {
            foreach (CamposCorregibles::IMPRESOS[$c] ?? [] as $impreso) {
                $afectados[$impreso] = true;
            }
        }
        $etiquetas = array_map(fn (array $c) => $c['etiqueta'], CamposDinamicos::todos());
        $claves = array_unique(array_merge(array_keys($antes), array_keys($despues)));
        $pedidas = [];
        $otras = [];
        foreach ($claves as $clave) {
            if (in_array($clave, ['lote_nombre', 'plantilla_nombre'], true)) {
                continue;
            }
            $a = isset($antes[$clave]) ? (string) $antes[$clave] : null;
            $d = isset($despues[$clave]) ? (string) $despues[$clave] : null;
            if ($a === $d) {
                continue;
            }
            $fila = ['campo' => $clave, 'etiqueta' => $etiquetas[$clave] ?? $clave, 'antes' => $a, 'despues' => $d];
            if (isset($afectados[$clave])) {
                $pedidas[] = $fila;
            } else {
                $otras[] = $fila;
            }
        }

        return ['pedidas' => $pedidas, 'otras' => $otras];
    }

    /** Cambios de plantilla o diseño desde que se emitió (también saldrán en la versión nueva). @return list<array<string,mixed>> */
    private function otrasRazones(Emision $e, Plantilla $plantilla, string $hashBase): array
    {
        $cambio = (int) $e->plantilla_id !== $plantilla->id || ! hash_equals((string) $e->plantilla_pdf_hash, $hashBase)
            || json_encode(self::ordenar($e->diseno_snapshot)) !== json_encode(self::ordenar($plantilla->diseno));

        return $cambio ? [['campo' => 'plantilla', 'etiqueta' => 'Diseño o plantilla', 'antes' => 'El de cuando se emitió', 'despues' => 'El actual de la base']] : [];
    }

    /**
     * Lo que impediría corregir este certificado concreto (null = nada).
     *
     * @param  array<string,?string>  $cambios
     */
    private function problemaDe(Lote $lote, Plantilla $plantilla, string $grupo, Participante $p, Participante $propuesto, SnapshotCredencial $snapshot, Emision $e, array $cambios): ?string
    {
        if (($p->elegibilidad ?? Participante::ELEGIBLE) !== Participante::ELEGIBLE) {
            return 'La persona no está marcada como elegible: decide su caso individualmente antes de corregir su certificado.';
        }
        if ($grupo === self::OFICIALES && ! ($propuesto->tipo_documento_confirmado ?? true)) {
            return 'El tipo de documento de esta persona no está confirmado.';
        }
        try {
            DatosRequeridos::exigir($lote, $plantilla, [$propuesto]);
            [$base] = SnapshotCredencial::cargarPlantilla($plantilla);
            $pagina = GeneradorCredencialPdf::tamanoPagina($base, ['plantilla' => $plantilla->id]);
            PlanificadorTexto::planificar($snapshot->diseno, $snapshot->datosCredencial(), $pagina, $snapshot->schemaVersion);
            PlanificadorQr::planificar($snapshot->diseno, $pagina, $snapshot->schemaVersion);
            AlmacenEmisiones::rutaFisicaVerificada($e);
        } catch (EmisionException|GeneracionCredencialException $ex) {
            return $ex->getMessage();
        }
        if (CamposCorregibles::tocaIdentidad($cambios)) {
            return $this->conflictoIdentidad($lote, $propuesto);
        }

        return null;
    }

    /** Con el documento nuevo, ¿choca con otra persona de la base o con un certificado del mismo evento en otra base? */
    private function conflictoIdentidad(Lote $lote, Participante $propuesto): ?string
    {
        $otro = Participante::query()->where('lote_id', $lote->id)->where('documento_clave', $propuesto->documento_clave)
            ->where('id', '!=', $propuesto->id)->where('es_control_qa', false)->exists();
        if ($otro && ! $propuesto->es_control_qa) {
            return 'Ya existe otra persona con ese documento en esta base. Revisa si es la misma persona antes de corregir.';
        }
        $conflictos = DuplicadosEnEvento::buscar($lote, [$propuesto]);

        return $conflictos === [] ? null : 'Con ese documento, '.$conflictos[0]['mensaje'];
    }

    /** @throws EmisionException */
    private function exigirIdentidadLibre(Lote $lote, Participante $persona): void
    {
        if (($m = $this->conflictoIdentidad($lote, $persona)) !== null) {
            throw new EmisionException(EmisionException::DUPLICADO_EN_EVENTO, $m, 409);
        }
    }

    /**
     * Lo que bloquea la operación entera aunque cada certificado esté bien: emisión programada pendiente, plantilla archivada, vista previa de la base sin
     * confirmar (oficiales).
     *
     * @param  array<string,int>  $porGrupo
     * @param  array<string,?Plantilla>  $plantillas
     */
    private function bloqueoGeneral(Lote $lote, array $porGrupo, array $plantillas): ?array
    {
        try {
            CandadoProgramacion::exigirLibre($lote->id);
            foreach ($porGrupo as $grupo => $n) {
                if ($n > 0) {
                    ArchivoPlantillas::exigirVigente($plantillas[$grupo], $grupo === self::QA);
                }
            }
            if ($porGrupo[self::OFICIALES] > 0) {
                $this->vistaPrevia->exigir($lote);
            }
        } catch (EmisionException $e) {
            return $this->error($e->codigo, $e->getMessage(), $e->detalles);
        }

        return null;
    }

    /**
     * @param  array<int,int>  $ids
     * @param  array<string,?string>  $cambios
     * @param  array<string,?Plantilla>  $plantillas
     * @param  list<array<int,mixed>>  $huellas
     */
    private static function huellaPlan(Lote $lote, array $ids, array $cambios, bool $incluirQa, array $plantillas, array $huellas): string
    {
        ksort($cambios);
        $p = fn (?Plantilla $pl) => $pl === null ? null : [$pl->id, ServicioVistaPrevia::plantillaValida($pl) ? ServicioVistaPrevia::huella($pl) : null];

        return hash('sha256', json_encode([$lote->id, (int) $lote->plantilla_id, self::ordenar($lote->datos_comunes), $ids, $cambios, $incluirQa,
            $p($plantillas[self::OFICIALES]), $p($plantillas[self::QA]), $huellas], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /** Resultado de una operación ya aplicada (null si esa clave no se ha usado). @return array<string,mixed>|null */
    private function resultadoGuardado(Lote $lote, string $operacion): ?array
    {
        $creadas = Emision::query()->where('operacion', $operacion)->get();
        if ($creadas->isEmpty()) {
            return null;
        }
        if ($creadas->contains(fn (Emision $e) => (int) $e->lote_id !== $lote->id)) {
            throw new EmisionException('OPERACION_INVALIDA', 'Esa clave de operación pertenece a otra base.', 409);
        }
        $qa = Participante::withTrashed()->whereIn('id', $creadas->pluck('participante_id'))->where('es_control_qa', true)->pluck('id')->all();
        $grupos = [];
        foreach ($creadas as $e) {
            $g = in_array($e->participante_id, $qa) ? self::QA : self::OFICIALES;
            $grupos[$g] ??= ['estado' => 'hecho', 'total' => 0, 'reemplazos' => []];
            $grupos[$g]['total']++;
            $grupos[$g]['reemplazos'][(int) $e->reemplaza_id] = $e->id;
        }

        // Ya se aplicó antes (doble clic o reintento): se devuelve lo guardado. Lo que no se hizo entonces se corrige con una revisión nueva.
        return ['estado' => self::YA_APLICADA, 'operacion' => $operacion, 'ya_aplicada' => true, 'grupos' => $grupos, 'nuevas' => $this->nuevas($lote, $operacion), 'correos_enviados' => 0];
    }

    /** Las versiones nuevas de la operación, para descargarlas. @return list<array<string,mixed>> */
    private function nuevas(Lote $lote, string $operacion): array
    {
        return Emision::query()->where('lote_id', $lote->id)->where('operacion', $operacion)->orderBy('id')->get()
            ->map(fn (Emision $e) => ['id' => $e->id, 'version' => $e->version, 'codigo' => $e->codigo, 'vigente' => $e->vigente(),
                'nombre' => (string) ($e->datos_snapshot['nombre_completo'] ?? ''), 'reemplaza_id' => $e->reemplaza_id])->values()->all();
    }

    private static function claveVistaPrevia(Usuario $usuario, string $huella): string
    {
        return 'credential-flow:editor-certificados:vista-previa:'.$usuario->id.':'.$huella;
    }

    /** @return array{code:string, message:string, detalles:array<int,mixed>} */
    private function error(string $code, string $message, array $detalles = []): array
    {
        return ['code' => $code, 'message' => $message, 'detalles' => array_slice($detalles, 0, 50)];
    }

    private static function ordenar(mixed $valor): mixed
    {
        if (! is_array($valor)) {
            return $valor;
        }
        $o = array_map(fn ($v) => self::ordenar($v), $valor);
        if (! array_is_list($o)) {
            ksort($o);
        }

        return $o;
    }

    /** @param  array<int,string>  $movidos */
    private function limpiar(array $movidos): void
    {
        foreach ($movidos as $ruta) {
            AlmacenEmisiones::borrar($ruta);
        }
    }

    private function cambiaron(): EmisionException
    {
        return new EmisionException(EmisionException::DATOS_CAMBIARON_DURANTE_EMISION, 'Los certificados o sus datos cambiaron mientras se corregían (otra operación o un administrador). Este grupo no se corrigió: vuelve a revisar.', 409);
    }
}
