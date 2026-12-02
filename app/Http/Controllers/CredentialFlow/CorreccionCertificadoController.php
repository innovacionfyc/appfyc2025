<?php

namespace App\Http\Controllers\CredentialFlow;

use App\Http\Controllers\Controller;
use App\Models\CredentialFlow\Emision;
use App\Models\CredentialFlow\Lote;
use App\Models\CredentialFlow\Participante;
use App\Support\CredentialFlow\Correcciones\CamposCorregibles;
use App\Support\CredentialFlow\Correcciones\CorreccionInvalida;
use App\Support\CredentialFlow\Correcciones\EditorCertificados;
use App\Support\CredentialFlow\DisenoSchema;
use App\Support\CredentialFlow\Emisiones\AlmacenEmisiones;
use App\Support\CredentialFlow\Emisiones\EmisionException;
use App\Support\CredentialFlow\Emisiones\GeneradorZip;
use App\Support\CredentialFlow\Generacion\GeneracionCredencialException;
use App\Support\CredentialFlow\LogSeguro;
use App\Support\CredentialFlow\Participantes\DatosDeParticipante;
use App\Support\CredentialFlow\Participantes\ModalidadImpresa;
use App\Support\CredentialFlow\Qa\ServicioQa;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Editor de certificados emitidos (ver EditorCertificados): buscar un certificado, revisar antes y después, ver el PDF, confirmar y descargar el corregido.
 * Revisar y ver PDF no escriben nada; nada de esto envía correos.
 */
class CorreccionCertificadoController extends Controller
{
    private const RESULTADOS_MAX = 50;

    public function __construct(private readonly EditorCertificados $editor, private readonly GeneradorZip $zip) {}

    /** Buscar certificados VIGENTES por persona, documento, código, base o evento. */
    public function index(Request $request): Response
    {
        $q = trim((string) $request->query('q', ''));
        $resultados = [];
        if (mb_strlen($q) >= 3) {
            $like = '%'.addcslashes($q, '%_\\').'%';
            $digitos = preg_replace('/\D/', '', $q);
            $resultados = Emision::query()
                ->from('cf_emisiones as e')
                ->join('cf_participantes as p', 'p.id', '=', 'e.participante_id')
                ->join('cf_lotes as l', 'l.id', '=', 'e.lote_id')
                ->leftJoin('cf_eventos as ev', 'ev.id', '=', 'l.evento_id')
                ->where('e.estado', Emision::EMITIDA)
                ->whereNull('p.deleted_at')
                ->where(fn ($w) => $w->where('p.nombre_completo', 'like', $like)->orWhere('p.documento', 'like', $like)
                    ->when(strlen((string) $digitos) >= 4, fn ($x) => $x->orWhere('p.documento_clave', 'like', '%'.$digitos.'%'))
                    ->orWhere('e.codigo', strtoupper($q))->orWhere('l.nombre', 'like', $like)->orWhere('ev.nombre', 'like', $like))
                ->orderByDesc('e.id')
                ->limit(self::RESULTADOS_MAX)
                ->get(['e.id', 'e.version', 'e.codigo', 'e.emitido_at', 'e.datos_snapshot', 'e.lote_id', 'l.nombre as lote_nombre', 'p.es_control_qa', 'p.id as participante_id'])
                ->map(fn ($e) => [
                    'id' => $e->id,
                    'version' => (int) $e->version,
                    'codigo' => $e->codigo,
                    'emitido_at' => $e->emitido_at?->toIso8601String(),
                    'nombre' => (string) ($e->datos_snapshot['nombre_completo'] ?? ''),
                    'documento' => (string) ($e->datos_snapshot['documento'] ?? ''),
                    'evento' => (string) ($e->datos_snapshot['evento'] ?? ''),
                    'fecha' => (string) ($e->datos_snapshot['fecha'] ?? ''),
                    'lote_id' => (int) $e->lote_id,
                    'lote' => (string) $e->lote_nombre,
                    'qa' => (bool) $e->es_control_qa,
                ])->values()->all();
        }

        return Inertia::render('CredentialFlow/Correcciones/Index', [
            'filtros' => ['q' => $q],
            'resultados' => $resultados,
            'limite' => self::RESULTADOS_MAX,
            'permisos' => EditorCertificados::permisos($request->user()),
        ]);
    }

    /** El editor de UNA base: sus certificados vigentes para elegir, los datos de la base y lo que imprime su plantilla. */
    public function editor(Request $request, Lote $lote): Response
    {
        $general = (string) (($lote->datos_comunes ?? [])['modalidad'] ?? '');
        $certificados = Emision::query()->where('lote_id', $lote->id)->where('estado', Emision::EMITIDA)->orderBy('id')->get()
            ->map(function (Emision $e) use ($general) {
                $p = Participante::find($e->participante_id);
                if ($p === null) {
                    return null;
                }
                $propia = DatosDeParticipante::modalidadPropia($p);

                return [
                    'id' => $e->id,
                    'version' => (int) $e->version,
                    'codigo' => $e->codigo,
                    'emitido_at' => $e->emitido_at?->toIso8601String(),
                    'participante_id' => $p->id,
                    'nombre' => (string) ($e->datos_snapshot['nombre_completo'] ?? $p->nombre_completo),
                    'documento' => (string) ($e->datos_snapshot['documento'] ?? $p->documento),
                    'qa' => (bool) $p->es_control_qa,
                    'virtual' => ModalidadImpresa::esVirtual($propia ?? $general),
                    'impreso' => array_diff_key((array) $e->datos_snapshot, ['lote_nombre' => 1, 'plantilla_nombre' => 1]),
                    // Lo que esta persona tiene propio (distinto de la base): se puede volver al de la base.
                    'propios' => array_filter(['intensidad_horaria' => $p->intensidad_horaria ?: null, 'modalidad' => $propia] + DatosDeParticipante::datosPropios($p)),
                ];
            })->filter()->values();

        $impresos = $lote->plantilla && is_array($lote->plantilla->diseno) ? DisenoSchema::camposUsados($lote->plantilla->diseno) : [];

        return Inertia::render('CredentialFlow/Correcciones/Editor', [
            'lote' => [
                'id' => $lote->id,
                'nombre' => $lote->nombre,
                'datos_comunes' => $lote->datos_comunes,
                'plantilla' => $lote->plantilla ? ['id' => $lote->plantilla->id, 'nombre' => $lote->plantilla->nombre] : null,
                'tiene_variante_qa' => app(ServicioQa::class)->plantillaPara($lote) !== null,
            ],
            'certificados' => $certificados,
            'preseleccion' => array_values(array_filter(array_map('intval', (array) $request->query('emision', [])))),
            'campos' => array_map(fn (string $c) => [
                'campo' => $c,
                'etiqueta' => CamposCorregibles::ETIQUETAS[$c],
                'identidad' => in_array($c, CamposCorregibles::IDENTIDAD, true),
                'restaurable' => ! in_array($c, CamposCorregibles::IDENTIDAD, true),
                // ¿La plantilla oficial de la base imprime este dato? (si no, corregirlo no cambiaría el PDF)
                'impreso' => array_intersect(CamposCorregibles::IMPRESOS[$c], $impresos) !== [],
            ], CamposCorregibles::TODOS),
            'permisos' => EditorCertificados::permisos($request->user()),
            'limites' => ['motivo_min' => EditorCertificados::MOTIVO_MIN, 'motivo_max' => EditorCertificados::MOTIVO_MAX, 'por_grupo' => EditorCertificados::LIMITE],
        ]);
    }

    public function plan(Request $request, Lote $lote): JsonResponse
    {
        return $this->ejecutar(function () use ($request, $lote) {
            [$ids, $cambios, $incluirQa] = $this->entrada($request);
            EditorCertificados::exigirPermiso($request->user(), count($ids), $cambios);

            // La clave de la operación nace con la revisión: confirmar dos veces la misma revisión nunca corrige dos veces.
            return response()->json(['plan' => $this->editor->planear($lote, $ids, $cambios, $incluirQa), 'operacion' => (string) Str::uuid()]);
        });
    }

    /** El PDF vigente tal como está guardado (verificado contra su huella), para verlo en pantalla. No cuenta como descarga. */
    public function anterior(Lote $lote, Emision $emision): HttpResponse
    {
        abort_if($this->editor->participanteDe($lote, $emision) === null, 404);

        return $this->ejecutar(fn () => $this->pdf(AlmacenEmisiones::leerVerificado($emision), "anterior-{$emision->id}-v{$emision->version}.pdf"));
    }

    /** El PDF que saldría con los cambios (en memoria). Abrirlo es la vista previa obligatoria antes de confirmar. */
    public function propuesto(Request $request, Lote $lote): HttpResponse
    {
        return $this->ejecutar(function () use ($request, $lote) {
            [$ids, $cambios] = $this->entrada($request);
            EditorCertificados::exigirPermiso($request->user(), count($ids), $cambios);
            $id = (int) $request->input('emision_id');
            abort_unless(in_array($id, $ids, true), 404);
            $emision = Emision::find($id) ?? abort(404);

            return $this->pdf($this->editor->pdfPropuesto($lote, $emision, $cambios, $request->user(), $request->input('huella')), "propuesto-{$emision->id}.pdf");
        });
    }

    public function aplicar(Request $request, Lote $lote): JsonResponse
    {
        return $this->ejecutar(function () use ($request, $lote) {
            [$ids, $cambios, $incluirQa] = $this->entrada($request);
            $request->validate([
                'huella' => ['required', 'string', 'size:64'],
                'operacion' => ['required', 'uuid'],
                'motivo' => ['required', 'string', 'min:'.EditorCertificados::MOTIVO_MIN, 'max:'.EditorCertificados::MOTIVO_MAX],
                'confirmo' => ['accepted'],
                'confirmo_identidad' => [CamposCorregibles::tocaIdentidad($cambios) ? 'accepted' : 'nullable'],
            ], [
                'motivo.required' => 'Escribe el motivo de la corrección.',
                'motivo.min' => 'El motivo debe tener al menos '.EditorCertificados::MOTIVO_MIN.' caracteres.',
                'motivo.max' => 'El motivo no puede superar los '.EditorCertificados::MOTIVO_MAX.' caracteres.',
                'confirmo.accepted' => 'Marca la casilla para confirmar que los certificados anteriores quedarán reemplazados.',
                'confirmo_identidad.accepted' => 'Confirma que verificaste la identidad de la persona con un soporte antes de cambiar su nombre o documento.',
            ]);

            return response()->json($this->editor->aplicar($lote, $ids, $cambios, $incluirQa, (string) $request->input('huella'),
                (string) $request->input('operacion'), (string) $request->input('motivo'), $request->user()));
        });
    }

    /** ZIP solo con las versiones nuevas (y aún vigentes) de una corrección. */
    public function zip(Lote $lote, string $operacion): HttpResponse
    {
        abort_unless(Str::isUuid($operacion), 404);

        return $this->ejecutar(fn () => $this->zip->paraOperacion($lote, $operacion));
    }

    /** Todas las versiones del certificado de esa persona, con lo que cambió en cada una. */
    public function historial(Emision $emision): JsonResponse
    {
        return response()->json(['versiones' => $this->editor->historial($emision)]);
    }

    // ── Internos ─────────────────────────────────────────────────────────────

    /**
     * @return array{0:list<int>, 1:array<string,?string>, 2:bool}
     *
     * @throws ValidationException
     */
    private function entrada(Request $request): array
    {
        $request->validate([
            'emisiones' => ['required', 'array', 'min:1', 'max:'.(EditorCertificados::LIMITE * 2)],
            'emisiones.*' => ['integer', 'min:1'],
            'cambios' => ['required', 'array'],
            'incluir_qa' => ['nullable', 'boolean'],
        ], [
            'emisiones.required' => 'Selecciona al menos un certificado.',
            'emisiones.min' => 'Selecciona al menos un certificado.',
            'emisiones.max' => 'Selecciona como máximo '.(EditorCertificados::LIMITE * 2).' certificados.',
            'cambios.required' => 'Elige al menos un dato para corregir.',
        ]);
        $n = CamposCorregibles::normalizar($request->input('cambios'));
        if ($n['errores'] !== []) {
            throw ValidationException::withMessages(array_map(fn ($m) => [$m], $n['errores']));
        }
        $ids = array_values(array_unique(array_map('intval', (array) $request->input('emisiones'))));
        if (CamposCorregibles::tocaIdentidad($n['cambios']) && count($ids) > 1) {
            throw ValidationException::withMessages(['cambios' => ['El nombre y el documento se corrigen de una persona a la vez.']]);
        }

        return [$ids, $n['cambios'], $request->boolean('incluir_qa')];
    }

    private function pdf(string $bytes, string $nombre): HttpResponse
    {
        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$nombre.'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @param  Closure(): HttpResponse  $accion */
    private function ejecutar(Closure $accion): HttpResponse
    {
        try {
            return $accion();
        } catch (ValidationException $e) {
            throw $e;
        } catch (EmisionException $e) {
            Log::warning('Credential Flow: corrección de certificados rechazada', ['codigo' => $e->codigo]);

            return response()->json(['error' => ['code' => $e->codigo, 'message' => $e->getMessage(), 'detalles' => array_slice($e->detalles, 0, 50)]], $e->estadoHttp);
        } catch (CorreccionInvalida $e) {
            return response()->json(['error' => ['code' => 'DATO_INVALIDO', 'message' => $e->getMessage(), 'detalles' => []]], 422);
        } catch (GeneracionCredencialException $e) {
            return response()->json(['error' => ['code' => $e->codigo, 'message' => $e->getMessage(), 'detalles' => []]], 422);
        } catch (Throwable $e) {
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }
            Log::error('Credential Flow: error inesperado en el editor de certificados', ['error' => LogSeguro::resumen($e)]);

            return response()->json(['error' => ['code' => 'ERROR_INESPERADO', 'message' => 'No se pudo completar la operación. Inténtalo de nuevo; si continúa, avisa al equipo técnico.', 'detalles' => []]], 500);
        }
    }
}
