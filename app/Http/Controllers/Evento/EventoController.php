<?php

namespace App\Http\Controllers\Evento;

use App\Http\Controllers\Controller;
use App\Models\Evento;
use App\Models\ContenidoTematico;
use App\Support\Eventos\AuditoriaEvento;
use App\Support\Eventos\RevisionFechas;
use App\Support\Eventos\VigenciaEvento;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use App\Models\AreaFormacion;
use App\Models\Estado;
use App\Models\Usuario;
use App\Models\PerfilConferencista;
use App\Models\FormularioBase;
use Inertia\Inertia;
use Inertia\Response;
use Illuminate\Support\Str;


class EventoController extends Controller
{
    use SoftDeletes;

    private const MENSAJES_URL_INSCRIPCION = [
        'url_formulario_inscripcion.required' => 'Ingresa la URL del formulario de inscripción.',
        'url_formulario_inscripcion.url' => 'La URL del formulario de inscripción no es válida.',
        'url_formulario_inscripcion.max' => 'La URL del formulario de inscripción no puede superar 255 caracteres.',
    ];

    /**
     * Tipos con asistencia presencial y otra remota: modalidad Híbrido, sede presencial y dos
     * tarifas obligatorias. Cada precio indica cómo se nombra en los mensajes de validación.
     */
    private const DUPLAS_HIBRIDAS = [
        'SEM_DUPLA' => [
            'modalidad' => 'El seminario dupla (presencial y streaming) debe tener modalidad Híbrido.',
            'precios' => [
                'precio_seminario_presencial' => 'del seminario (presencial)',
                'precio_seminario_streaming' => 'del seminario (streaming)',
            ],
        ],
        'JOR_DUPLA' => [
            'modalidad' => 'La jornada dupla (presencial y virtual) debe tener modalidad Híbrido.',
            'precios' => [
                'precio_jornada_presencial' => 'de la jornada (presencial)',
                'precio_jornada_virtual' => 'de la jornada (virtual)',
            ],
        ],
        // La jornada de actualización se asiste de cuatro maneras, pero solo dos existen siempre: la
        // presencial y la virtual completa. El streaming y el módulo suelto se ofrecen cuando el evento
        // los venda, así que no se exigen aquí; si quedan en 0, la página pública no los publica.
        'JOR_ACTUALIZACION' => [
            'modalidad' => 'La jornada de actualización (presencial, streaming y virtual) debe tener modalidad Híbrido.',
            'precios' => [
                'precio_jornada_presencial' => 'de la jornada (presencial)',
                'precio_jornada_virtual' => 'de la jornada (virtual completa)',
            ],
        ],
    ];

    /**
     * Tipos de tarifa única: una sola tarifa obligatoria y mayor que 0, y modalidad libre. Al
     * guardar, las demás tarifas quedan en 0 para que la página pública muestre solo la suya.
     * Cada precio indica cómo se nombra en los mensajes de validación.
     */
    private const TARIFA_UNICA = [
        'MODULO' => ['precio_modulo' => 'del módulo'],
    ];

    private const CAMPOS_PRECIO = [
        'precio_jornada', 'precio_jornada_presencial', 'precio_jornada_virtual', 'precio_jornada_streaming',
        'precio_seminario', 'precio_seminario_presencial', 'precio_seminario_streaming',
        'precio_modulo', 'precio_modulo_virtual', 'precio_cng', 'precio_cng_virtual',
        'precio_curso_intensivo_hibrido', 'precio_curso_intensivo_virtual',
        'precio_diplomado_hibrido', 'precio_diplomado_virtual',
    ];

    private function tarifaUnica(Request $request): ?array
    {
        return self::TARIFA_UNICA[$request->input('tipo_evento')] ?? null;
    }

    private function reglasTarifaUnica(Request $request): array
    {
        return array_map(fn () => 'required|numeric|gt:0', $this->tarifaUnica($request) ?? []);
    }

    private function mensajesTarifaUnica(Request $request): array
    {
        $mensajes = [];
        foreach ($this->tarifaUnica($request) ?? [] as $campo => $nombre) {
            $mensajes["{$campo}.required"] = "Ingresa el precio {$nombre}.";
            $mensajes["{$campo}.gt"] = "El precio {$nombre} debe ser mayor que 0.";
        }

        return $mensajes;
    }

    private function esSinCosto(Request $request): bool
    {
        return in_array($request->input('tipo_evento'), Evento::TIPOS_SIN_COSTO, true);
    }

    /**
     * En los tipos de tarifa única, las tarifas que no son la suya se guardan en 0. En los tipos
     * sin costo se guardan en 0 todas, sin oferta de valor.
     */
    private function retirarOtrasTarifas(Request $request, array $validated): array
    {
        if ($this->esSinCosto($request)) {
            foreach (self::CAMPOS_PRECIO as $campo) {
                $validated[$campo] = 0;
            }
            $validated['tiene_oferta_valor'] = false;
            $validated['oferta_valor'] = null;

            return $validated;
        }

        $tarifa = $this->tarifaUnica($request);
        if ($tarifa === null) {
            return $validated;
        }

        foreach (array_diff(self::CAMPOS_PRECIO, array_keys($tarifa)) as $campo) {
            $validated[$campo] = 0;
        }

        return $validated;
    }

    private function duplaHibrida(Request $request): ?array
    {
        return self::DUPLAS_HIBRIDAS[$request->input('tipo_evento')] ?? null;
    }

    /**
     * Reglas de las duplas híbridas. Para los demás tipos, sus precios son opcionales como el resto.
     */
    private function reglasDuplasHibridas(Request $request): array
    {
        $reglas = [];
        foreach (self::DUPLAS_HIBRIDAS as $dupla) {
            foreach (array_keys($dupla['precios']) as $campo) {
                $reglas[$campo] = 'nullable|numeric|min:0';
            }
        }

        $dupla = $this->duplaHibrida($request);
        if ($dupla === null) {
            return $reglas;
        }

        $reglas['modalidad'] = 'required|string|in:Híbrido';
        $reglas['ubicacion'] = 'required|string|max:255';
        foreach (array_keys($dupla['precios']) as $campo) {
            $reglas[$campo] = 'required|numeric|gt:0';
        }

        return $reglas;
    }

    private function mensajesDuplasHibridas(Request $request): array
    {
        $dupla = $this->duplaHibrida($request);
        if ($dupla === null) {
            return [];
        }

        $mensajes = [
            'modalidad.in' => $dupla['modalidad'],
            'ubicacion.required' => 'Ingresa la sede de la asistencia presencial.',
            'ubicacion.max' => 'La sede no puede superar 255 caracteres.',
        ];
        foreach ($dupla['precios'] as $campo => $nombre) {
            $mensajes["{$campo}.required"] = "Ingresa el precio {$nombre}.";
            $mensajes["{$campo}.gt"] = "El precio {$nombre} debe ser mayor que 0.";
        }

        return $mensajes;
    }

    public function show(): Response
    {
        $eventos = Evento::with([
            'areaFormacion',
            'estado',
            'conferencistas',
            'contenidoTematico',
            'organizador.perfilOrganizador'
        ])
            ->where('estado_id', 1)
            ->latest()
            ->get();

        $organizador = Usuario::whereHas('perfilOrganizador', function ($query) {
            $query->where('rol_id', 3);
        })
            ->with('perfilOrganizador')
            ->get()
            ->map(fn($u) => [
                'id' => $u->id,
                'nombre' => $u->perfilOrganizador
                    ? $u->perfilOrganizador->primer_nombre . ' ' . $u->perfilOrganizador->segundo_nombre . ' ' . $u->perfilOrganizador->primer_apellido
                    : $u->email
            ]);

        $estados = Estado::all();
        $areas = AreaFormacion::all();
        $conferencistas = PerfilConferencista::with('areaEncargada')->get();

        return Inertia::render('Eventos/Eventos', [
            'eventos' => $eventos,
            'areas' => $areas,
            'estados' => $estados,
            'conferencistas' => $conferencistas,
            'formularios' => FormularioBase::all(),
            'organizador' => $organizador
        ]);
    }

    public function calendario(): Response
    {
        $eventos = Evento::with([
            'areaFormacion',
            'estado',
            'conferencistas',
            'contenidoTematico',
            'organizador.perfilOrganizador'
        ])
            ->where('estado_id', 1)
            ->latest()
            ->get();

        $organizador = Usuario::whereHas('perfilOrganizador', function ($query) {
            $query->where('rol_id', 3);
        })
            ->with('perfilOrganizador')
            ->get()
            ->map(fn($u) => [
                'id' => $u->id,
                'nombre' => $u->perfilOrganizador
                    ? $u->perfilOrganizador->primer_nombre . ' ' . $u->perfilOrganizador->segundo_nombre . ' ' . $u->perfilOrganizador->primer_apellido
                    : $u->email
            ]);

        $estados = Estado::all();
        $areas = AreaFormacion::all();
        $conferencistas = PerfilConferencista::with('areaEncargada')->get();

        return Inertia::render('Eventos/Calendario', [
            'eventos' => $eventos,
            'areas' => $areas,
            'estados' => $estados,
            'conferencistas' => $conferencistas,
            'formularios' => FormularioBase::all(),
            'organizador' => $organizador
        ]);
    }

    /**
     * Retira el evento a la papelera. No borra imágenes ni folletos, ni desvincula conferencistas, ni
     * elimina el contenido temático: todo se puede restaurar. El borrado físico no existe en el panel.
     */
    public function destroy(Request $request, Evento $evento)
    {
        $request->validate(
            ['confirmacion' => 'required|in:ELIMINAR'],
            ['confirmacion.*' => 'Escriba ELIMINAR para confirmar.']
        );

        try {
            DB::transaction(function () use ($evento) {
                $actual = Evento::whereKey($evento->getKey())->lockForUpdate()->firstOrFail();
                $antes = AuditoriaEvento::foto($actual);
                $actual->delete();
                AuditoriaEvento::registrar('eliminacion', $actual, 'El usuario eliminó el evento: '.$actual->titulo, [
                    'cambios' => AuditoriaEvento::cambios($antes, []),
                ]);
            });

            return back()->with('success', 'El evento se eliminó. Sus archivos y datos se conservan y se puede restaurar.');

        } catch (\Exception $e) {
            Log::error('Error al eliminar el Evento: '.$e->getMessage());

            return back()->with('error', 'No fue posible eliminar el evento.');
        }
    }

    public function restore($id)
    {
        $evento = DB::transaction(function () use ($id) {
            $evento = Evento::withTrashed()->lockForUpdate()->findOrFail($id);
            if (! $evento->trashed()) {
                return null;
            }
            $evento->restore();
            // Las eliminaciones anteriores a HOME-004 también retiraban el contenido temático.
            $evento->contenidoTematico()->withTrashed()->first()?->restore();
            AuditoriaEvento::registrar('restauracion', $evento, 'Se restauró la jornada: '.$evento->titulo, [
                'faltantes' => $this->elementosFaltantes($evento),
            ]);

            return $evento;
        });

        if ($evento === null) {
            return back()->with('error', 'El evento no está eliminado.');
        }

        return back()->with('success', 'La jornada "'.$evento->titulo.'" ha sido restaurada con éxito.');
    }

    /** Saca el evento de circulación sin tocar nada de su contenido; la ficha pública se conserva. */
    public function archivar(Evento $evento)
    {
        return $this->cambiarArchivo($evento, true);
    }

    public function desarchivar(Evento $evento)
    {
        return $this->cambiarArchivo($evento, false);
    }

    private function cambiarArchivo(Evento $evento, bool $archivar)
    {
        try {
            $hecho = DB::transaction(function () use ($evento, $archivar) {
                $actual = Evento::whereKey($evento->getKey())->lockForUpdate()->firstOrFail();
                if (((int) $actual->estado_id === Evento::ESTADO_ARCHIVADO) === $archivar) {
                    return false;
                }

                $antes = AuditoriaEvento::foto($actual);
                $actual->update(['estado_id' => $archivar ? Evento::ESTADO_ARCHIVADO : AuditoriaEvento::estadoPrevioAlArchivo($actual)]);
                AuditoriaEvento::registrar(
                    $archivar ? 'archivo' : 'desarchivo',
                    $actual,
                    ($archivar ? 'El usuario archivó el evento: ' : 'El usuario recuperó del archivo el evento: ').$actual->titulo,
                    ['cambios' => AuditoriaEvento::cambios($antes, AuditoriaEvento::foto($actual))]
                );

                return true;
            });
        } catch (\Exception $e) {
            Log::error('Error al cambiar el archivo del Evento: '.$e->getMessage());

            return back()->with('error', 'No fue posible completar la acción.');
        }

        if (! $hecho) {
            return back()->with('error', $archivar ? 'El evento ya estaba archivado.' : 'El evento no está archivado.');
        }

        return back()->with('success', $archivar
            ? 'Evento archivado. Su ficha pública y sus archivos se conservan.'
            : 'Evento recuperado del archivo.');
    }

    /** Consulta previa del formulario: las mismas reglas del guardado, sin guardar nada. */
    public function revisarFechas(Request $request)
    {
        $datos = $request->validate([
            'evento_id' => 'nullable|integer|exists:eventos,id',
            'fecha_hora_inicio' => 'nullable|date',
            'fecha_hora_fin' => 'nullable|date',
        ]);
        $actual = isset($datos['evento_id']) ? Evento::find($datos['evento_id']) : null;

        return response()->json(RevisionFechas::evaluar(
            $datos['fecha_hora_inicio'] ?? null,
            $datos['fecha_hora_fin'] ?? null,
            $actual?->fecha_hora_inicio,
            $actual?->fecha_hora_fin
        ));
    }


   public function update(Request $request, Evento $evento)
    {
        try {
            $validated = $request->validate([
                'area_formacion_id' => 'required|exists:areas_formacion,id',
                'tipo_evento' => 'required|string',
                'organizador_id' => 'required|exists:usuarios,id',
                'titulo' => 'required|string|max:255',
                'subtitulo' => 'nullable|string|max:255',
                'modo_evento' => 'required|string|max:150',
                'imagen_relacionada' => 'nullable|file|image',
                'imagen_movil' => 'nullable|file|image',
                'url_folleto' => 'nullable|file|mimes:pdf',
                'url_folleto_secundario' => 'nullable|file|mimes:pdf',
                'fecha_hora_inicio' => 'required|date',
                'fecha_hora_fin' => 'required|date|after_or_equal:fecha_hora_inicio',
                'modalidad' => 'required|string|in:Presencial,Virtual,Híbrido',
                'ubicacion' => 'nullable|string|max:255',
                
                // --- 10 CAMPOS DE PRECIOS ---
                'precio_jornada' => 'nullable|numeric|min:0',
                'precio_seminario' => 'nullable|numeric|min:0',
                'precio_modulo' => 'nullable|numeric|min:0',
                'precio_modulo_virtual' => 'nullable|numeric|min:0',
                'precio_cng' => 'nullable|numeric|min:0',
                'precio_cng_virtual' => 'nullable|numeric|min:0',
                'precio_curso_intensivo_hibrido' => 'nullable|numeric|min:0',
                'precio_curso_intensivo_virtual' => 'nullable|numeric|min:0',
                'precio_diplomado_hibrido' => 'nullable|numeric|min:0',
                'precio_diplomado_virtual' => 'nullable|numeric|min:0',
                // El streaming de la jornada de actualizacion no se exige, pero tiene que poder guardarse:
                // sin esta regla el panel lo escribe, nadie avisa y el importe se pierde al guardar.
                'precio_jornada_streaming' => 'nullable|numeric|min:0',
                ...$this->reglasDuplasHibridas($request),
                ...$this->reglasTarifaUnica($request),

                'tiene_oferta_valor' => 'boolean',
                'oferta_valor' => 'nullable|required_if:tiene_oferta_valor,true|string|max:255',
                'conferencistas' => 'required|array|min:1',
                'conferencistas.*' => 'exists:perfil_conferencistas,id',
                'contenido_tematico' => 'required|array|min:1',
                'contenido_tematico.*.tema' => 'required|string',
                'contenido_tematico.*.subtemas' => 'nullable|array|min:1',
                'contenido_tematico.*.subtemas.*' => 'nullable|string',
                'color_hex_secundario' => 'nullable|string|max:7',
                'texto_dinamico' => 'nullable|string',
                // La columna no admite vacío: al editar también es obligatoria.
                'url_formulario_inscripcion' => 'required|url|max:255',
                'estilo_temario' => 'nullable|string',
                'estilo_expertos' => 'nullable|string',
                'estilo_card' => 'nullable|string',
                'estilo_plantilla' => 'nullable|string',
            ], [...self::MENSAJES_URL_INSCRIPCION, ...$this->mensajesDuplasHibridas($request), ...$this->mensajesTarifaUnica($request)]);

            $validated = $this->retirarOtrasTarifas($request, $validated);

            $modo = strtolower($validated['modo_evento'] ?? '');
            $modoSlug = 'evt';

            if (str_contains($modo, 'jornada')) {
                $modoSlug = 'jor';
            } elseif (str_contains($modo, 'congreso')) {
                preg_match('/^([ixv]+)\s+congreso/i', $validated['modo_evento'], $matches);
                $modoSlug = !empty($matches[1]) ? strtolower($matches[1]) . '-cng' : 'cng';
            } elseif (str_contains($modo, 'módulo') || str_contains($modo, 'modulo')) {
                $modoSlug = 'mod';
            } elseif (str_contains($modo, 'curso')) {
                $modoSlug = 'cur';
            } elseif (str_contains($modo, 'diplomado')) {
                $modoSlug = 'dip';
            } elseif (str_contains($modo, 'seminario')) {
                $modoSlug = 'sem';
            } elseif (str_contains($modo, 'taller')) {
                $modoSlug = 'tll';
            } elseif ($validated['tipo_evento'] === Evento::PUBLICAMENTE_HABLANDO) {
                $modoSlug = 'pub';
            } else {
                $modoSlug = Str::slug(substr($modo, 0, 10));
            }

            $tituloSlug = Str::slug($validated['titulo']);
            $slugParts = explode('-', $evento->slug);
            $shortUuid = (strlen($slugParts[0] ?? '') === 8) ? $slugParts[0] : explode('-', Str::uuid()->toString())[0];

            $validated['slug'] = "{$shortUuid}-{$modoSlug}-{$tituloSlug}";

            DB::transaction(function () use (&$validated, $request, &$evento) {
                // Se compara contra lo que hay guardado en este instante, no contra lo que cargó el formulario.
                $evento = Evento::whereKey($evento->getKey())->lockForUpdate()->firstOrFail();
                $advertencias = RevisionFechas::exigir($validated, $request->input('confirmacion_fechas'), $evento->fecha_hora_inicio, $evento->fecha_hora_fin);
                $antes = AuditoriaEvento::foto($evento);

                $evento->contenidoTematico->update([
                    'modulos' => $validated['contenido_tematico'],
                    'alcance' => $validated['subtitulo'] ?? null
                ]);

                if ($request->hasFile('imagen_relacionada')) {
                    $validated['imagen_relacionada'] = $request->file('imagen_relacionada')->store('eventos/imagenes', 'public');
                } else {
                    unset($validated['imagen_relacionada']);
                }

                if ($request->hasFile('imagen_movil')) {
                    $validated['imagen_movil'] = $request->file('imagen_movil')->store('eventos/imagenes', 'public');
                } else {
                    unset($validated['imagen_movil']);
                }

                if ($request->hasFile('url_folleto')) {
                    $file = $request->file('url_folleto');
                    $originalName = time() . '-' . Str::slug(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)) . '.' . $file->getClientOriginalExtension();
                    $validated['url_folleto'] = $file->storeAs('eventos/folletos', $originalName, 'public');
                } else {
                    unset($validated['url_folleto']);
                }

                if ($request->hasFile('url_folleto_secundario')) {
                    $fileSec = $request->file('url_folleto_secundario');
                    $originalNameSec = time() . '-' . Str::slug(pathinfo($fileSec->getClientOriginalName(), PATHINFO_FILENAME)) . '.' . $fileSec->getClientOriginalExtension();
                    $validated['url_folleto_secundario'] = $fileSec->storeAs('eventos/folletos_secundarios', $originalNameSec, 'public');
                } else {
                    unset($validated['url_folleto_secundario']);
                }

                $validated['oferta_valor'] = $validated['tiene_oferta_valor'] ? ($validated['oferta_valor'] ?? null) : null;

                $evento->update($validated);

                if (!empty($validated['conferencistas'])) {
                    $syncData = [];
                    foreach ($validated['conferencistas'] as $index => $id) {
                        $syncData[$id] = ['orden' => $index];
                    }
                    $evento->conferencistas()->sync($syncData);
                }

                AuditoriaEvento::registrar('actualizacion', $evento, 'El usuario actualizó el evento: '.$evento->titulo, [
                    'cambios' => AuditoriaEvento::cambios($antes, AuditoriaEvento::foto($evento)),
                    'advertencias_aceptadas' => $advertencias,
                ]);
            });

            return back()->with('success', '¡El evento "' . $evento->titulo . '" se ha actualizado correctamente!');

        } catch (ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            // Solo los archivos que esta petición acababa de guardar; los anteriores del evento no se tocan.
            foreach (['imagen_relacionada', 'imagen_movil', 'url_folleto', 'url_folleto_secundario'] as $campo) {
                if ($request->hasFile($campo) && ! empty($validated[$campo]) && is_string($validated[$campo])) {
                    Storage::disk('public')->delete($validated[$campo]);
                }
            }
            Log::error('Error crítico al actualizar el Evento: ' . $e->getMessage());
            return back()->withErrors([
                'general' => 'Ocurrió un error inesperado al actualizar el evento.'
            ]);
        }
    }


    public function store(Request $request)
    {
        try {
            $validated = $request->validate([
                'id_origen_duplicado' => 'nullable|exists:eventos,id',
                'area_formacion_id' => 'required|exists:areas_formacion,id',
                'tipo_evento' => 'required|string',
                'organizador_id' => 'required|exists:usuarios,id',
                'titulo' => 'required|string|max:255',
                'subtitulo' => 'nullable|string|max:255',
                'modo_evento' => 'required|string|max:150',
                'imagen_relacionada' => 'nullable|file|image',
                'imagen_movil' => 'nullable|file|image',
                'fecha_hora_inicio' => 'required|date',
                'fecha_hora_fin' => 'required|date|after_or_equal:fecha_hora_inicio',
                'modalidad' => 'required|string|in:Presencial,Virtual,Híbrido',
                'ubicacion' => 'nullable|string|max:255',
                
                // --- 10 CAMPOS DE PRECIOS ---
                'precio_seminario' => 'nullable|numeric|min:0',
                'precio_jornada' => 'nullable|numeric|min:0',
                'precio_modulo' => 'nullable|numeric|min:0',
                'precio_modulo_virtual' => 'nullable|numeric|min:0',
                'precio_cng' => 'nullable|numeric|min:0',
                'precio_cng_virtual' => 'nullable|numeric|min:0',
                'precio_curso_intensivo_hibrido' => 'nullable|numeric|min:0',
                'precio_curso_intensivo_virtual' => 'nullable|numeric|min:0',
                'precio_diplomado_hibrido' => 'nullable|numeric|min:0',
                'precio_diplomado_virtual' => 'nullable|numeric|min:0',
                // El streaming de la jornada de actualizacion no se exige, pero tiene que poder guardarse:
                // sin esta regla el panel lo escribe, nadie avisa y el importe se pierde al guardar.
                'precio_jornada_streaming' => 'nullable|numeric|min:0',
                ...$this->reglasDuplasHibridas($request),
                ...$this->reglasTarifaUnica($request),

                'tiene_oferta_valor' => 'boolean',
                'oferta_valor' => 'nullable|required_if:tiene_oferta_valor,true|string|max:255',
                'conferencistas' => 'required|array|min:1',
                'conferencistas.*' => 'exists:perfil_conferencistas,id',
                'contenido_tematico' => 'required|array|min:1',
                'contenido_tematico.*.tema' => 'required|string',
                'contenido_tematico.*.subtemas' => 'nullable|array',
                'contenido_tematico.*.subtemas.*' => 'nullable|string',
                'color_hex_secundario' => 'nullable|string|max:7',
                'texto_dinamico' => 'nullable|string',
                'url_folleto' => ($this->esSinCosto($request) ? 'nullable' : 'required').'|file|mimes:pdf',
                'url_folleto_secundario' => 'nullable|file|mimes:pdf',
                'url_formulario_inscripcion' => 'required|url|max:255',
                'estilo_temario' => 'nullable|string',
                'estilo_expertos' => 'nullable|string',
                'estilo_card' => 'nullable|string',
                'estilo_plantilla' => 'nullable|string',
            ], [...self::MENSAJES_URL_INSCRIPCION, ...$this->mensajesDuplasHibridas($request), ...$this->mensajesTarifaUnica($request)]);

            $validated = $this->retirarOtrasTarifas($request, $validated);
            // Antes de copiar archivos: crear y duplicar pasan por las mismas reglas.
            $advertencias = RevisionFechas::exigir($validated, $request->input('confirmacion_fechas'));

            $modo = strtolower($validated['modo_evento'] ?? '');
            $modoSlug = 'evt';

            if (str_contains($modo, 'jornada')) {
                $modoSlug = 'jor';
            } elseif (str_contains($modo, 'congreso')) {
                preg_match('/^([ixv]+)\s+congreso/i', $validated['modo_evento'], $matches);
                $modoSlug = !empty($matches[1]) ? strtolower($matches[1]) . '-cng' : 'cng';
            } elseif (str_contains($modo, 'módulo') || str_contains($modo, 'modulo')) {
                $modoSlug = 'mod';
            } elseif (str_contains($modo, 'curso')) {
                $modoSlug = 'cur';
            } elseif (str_contains($modo, 'diplomado')) {
                $modoSlug = 'dip';
            } elseif (str_contains($modo, 'seminario')) {
                $modoSlug = 'sem';
            } elseif (str_contains($modo, 'taller')) {
                $modoSlug = 'tll';
            } elseif ($validated['tipo_evento'] === Evento::PUBLICAMENTE_HABLANDO) {
                $modoSlug = 'pub';
            } else {
                $modoSlug = Str::slug(substr($modo, 0, 10));
            }

            $tituloSlug = Str::slug($validated['titulo']);
            $shortUuid = explode('-', Str::uuid()->toString())[0];
            $slugGenerado = "{$shortUuid}-{$modoSlug}-{$tituloSlug}";

            $rutaImagen = null;
            $rutaImagenMovil = null;
            $rutaFolleto = null;
            $rutaFolleto_secundario = null;
            $eventoOrigen = null;

            $copyServerFile = function ($path, $folder) use (&$eventoOrigen, $request) {
                if (!$path)
                    return null;
                $cleanPath = str_replace(['/storage/', 'storage/'], '', $path);
                if (Storage::disk('public')->exists($cleanPath)) {
                    $extension = pathinfo($cleanPath, PATHINFO_EXTENSION);
                    $newName = $folder . '/' . Str::random(20) . '.' . $extension;
                    Storage::disk('public')->copy($cleanPath, $newName);
                    return $newName;
                }
                return null;
            };

            if ($request->hasFile('imagen_relacionada')) {
                $rutaImagen = $request->file('imagen_relacionada')->store('eventos/imagenes', 'public');
            } elseif ($request->filled('id_origen_duplicado')) {
                $eventoOrigen = Evento::find($request->id_origen_duplicado);
                $rutaImagen = $copyServerFile($eventoOrigen->imagen_relacionada, 'eventos/imagenes');
            }

            if ($request->hasFile('imagen_movil')) {
                $rutaImagenMovil = $request->file('imagen_movil')->store('eventos/imagenes', 'public');
            } elseif ($request->filled('id_origen_duplicado')) {
                $eventoOrigen = $eventoOrigen ?? Evento::find($request->id_origen_duplicado);
                $rutaImagenMovil = $copyServerFile($eventoOrigen->imagen_movil, 'eventos/imagenes');
            }

            if ($request->hasFile('url_folleto')) {
                $file = $request->file('url_folleto');
                $originalName = time() . '-' . Str::slug(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)) . '.' . $file->getClientOriginalExtension();
                $rutaFolleto = $file->storeAs('eventos/folletos', $originalName, 'public');
            } elseif ($request->filled('id_origen_duplicado')) {
                $eventoOrigen = $eventoOrigen ?? Evento::find($request->id_origen_duplicado);
                $rutaFolleto = $copyServerFile($eventoOrigen->url_folleto, 'eventos/folletos');
            }

            if ($request->hasFile('url_folleto_secundario')) {
                $fileSec = $request->file('url_folleto_secundario');
                $originalNameSec = time() . '-' . Str::slug(pathinfo($fileSec->getClientOriginalName(), PATHINFO_FILENAME)) . '.' . $fileSec->getClientOriginalExtension();
                $rutaFolleto_secundario = $fileSec->storeAs('eventos/folletos_secundarios', $originalNameSec, 'public');
            } elseif ($request->filled('id_origen_duplicado')) {
                $eventoOrigen = $eventoOrigen ?? Evento::find($request->id_origen_duplicado);
                $rutaFolleto_secundario = $copyServerFile($eventoOrigen->url_folleto_secundario, 'eventos/folletos_secundarios');
            }

            $eventoCreado = DB::transaction(function () use ($validated, $request, $advertencias, $rutaImagen, $rutaImagenMovil, $rutaFolleto, $rutaFolleto_secundario, $slugGenerado) {
                $contenido = ContenidoTematico::create([
                    'modulos' => $validated['contenido_tematico'],
                    'alcance' => $validated['subtitulo'] ?? null,
                ]);

                $nuevoEvento = Evento::create([
                    'organizador_id' => $validated['organizador_id'],
                    'contenido_tematico_id' => $contenido->id,
                    'estado_id' => 1,
                    'area_formacion_id' => $validated['area_formacion_id'],
                    'tipo_evento' => $validated['tipo_evento'],
                    'modo_evento' => $validated['modo_evento'],
                    'titulo' => $validated['titulo'],
                    'slug' => $slugGenerado,
                    'subtitulo' => $validated['subtitulo'],
                    'imagen_relacionada' => $rutaImagen,
                    'imagen_movil' => $rutaImagenMovil,
                    'modalidad' => $validated['modalidad'],
                    'url_folleto' => $rutaFolleto,
                    'url_folleto_secundario' => $rutaFolleto_secundario,
                    'url_formulario_inscripcion' => $validated['url_formulario_inscripcion'] ?? null,
                    'ubicacion' => $validated['ubicacion'],
                    'fecha_hora_inicio' => $validated['fecha_hora_inicio'],
                    'fecha_hora_fin' => $validated['fecha_hora_fin'],
                    
                    // --- ASIGNACIÓN DE LOS 10 PRECIOS ---
                    'precio_seminario' => $validated['precio_seminario'] ?? 0,
                    'precio_jornada' => $validated['precio_jornada'] ?? 0,
                    'precio_modulo' => $validated['precio_modulo'] ?? 0,
                    'precio_modulo_virtual' => $validated['precio_modulo_virtual'] ?? 0,
                    'precio_cng' => $validated['precio_cng'] ?? 0,
                    'precio_cng_virtual' => $validated['precio_cng_virtual'] ?? 0,
                    'precio_curso_intensivo_hibrido' => $validated['precio_curso_intensivo_hibrido'] ?? 0,
                    'precio_curso_intensivo_virtual' => $validated['precio_curso_intensivo_virtual'] ?? 0,
                    'precio_diplomado_hibrido' => $validated['precio_diplomado_hibrido'] ?? 0,
                    'precio_diplomado_virtual' => $validated['precio_diplomado_virtual'] ?? 0,
                    'precio_seminario_presencial' => $validated['precio_seminario_presencial'] ?? 0,
                    'precio_seminario_streaming' => $validated['precio_seminario_streaming'] ?? 0,
                    'precio_jornada_presencial' => $validated['precio_jornada_presencial'] ?? 0,
                    'precio_jornada_virtual' => $validated['precio_jornada_virtual'] ?? 0,
                    'precio_jornada_streaming' => $validated['precio_jornada_streaming'] ?? 0,

                    'tiene_oferta_valor' => $validated['tiene_oferta_valor'],
                    'oferta_valor' => $validated['tiene_oferta_valor'] ? $validated['oferta_valor'] : null,
                    'color_hex_secundario' => $validated['color_hex_secundario'],
                    'texto_dinamico' => $validated['texto_dinamico'],
                    'estilo_temario' => $validated['estilo_temario'] ?? 'lista',
                    'estilo_expertos' => $validated['estilo_expertos'] ?? 'lista',
                    'estilo_card' => $validated['estilo_card'] ?? 'minimalista',
                    'estilo_plantilla' => $validated['estilo_plantilla'] ?? 'clasico',
                ]);

                if (!empty($validated['conferencistas'])) {
                    $syncData = [];
                    foreach ($validated['conferencistas'] as $index => $id) {
                        $syncData[$id] = ['orden' => $index];
                    }

                    $nuevoEvento->conferencistas()->sync($syncData);
                }

                $duplicado = $request->filled('id_origen_duplicado');
                AuditoriaEvento::registrar(
                    $duplicado ? 'duplicacion_manual' : 'registro',
                    $nuevoEvento,
                    ($duplicado ? 'El usuario duplicó el evento: ' : 'El usuario creó el evento: ').$nuevoEvento->titulo,
                    ($duplicado ? ['evento_origen_id' => (int) $request->input('id_origen_duplicado')] : [])
                        + ['cambios' => AuditoriaEvento::cambios([], AuditoriaEvento::foto($nuevoEvento)), 'advertencias_aceptadas' => $advertencias]
                );

                return $nuevoEvento;
            });

            return back()->with('success', '¡El evento "' . $eventoCreado->titulo . '" se ha procesado correctamente!');

        } catch (ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            // Todo lo guardado o copiado arriba es nuevo de esta petición; los archivos del evento original no se tocan.
            foreach ([$rutaImagen ?? null, $rutaImagenMovil ?? null, $rutaFolleto ?? null, $rutaFolleto_secundario ?? null] as $ruta) {
                if ($ruta) {
                    Storage::disk('public')->delete($ruta);
                }
            }
            Log::error('Error crítico al procesar el Evento: ' . $e->getMessage());
            return back()->withErrors([
                'general' => 'Ocurrió un error inesperado al procesar el evento.'
            ]);
        }
    }




    /**
     * Eventos eliminados (retiro lógico). Solo lectura: restaurar se hace con una acción aparte, con confirmación.
     * Avisa de lo que ya no existe en los eventos eliminados por la versión anterior, que borraba archivos y vínculos.
     */
    public function papelera(): Response
    {
        $eventos = Evento::onlyTrashed()
            ->with(['conferencistas:id', 'contenidoTematico' => fn ($q) => $q->withTrashed()])
            ->orderByDesc('deleted_at')
            ->get()
            ->map(fn (Evento $e) => [
                'id' => $e->id,
                'titulo' => $e->titulo,
                'slug' => $e->slug,
                'tipo_evento' => $e->tipo_evento,
                'modalidad' => $e->modalidad,
                'fecha_hora_inicio' => $e->fecha_hora_inicio,
                'fecha_hora_fin' => $e->fecha_hora_fin,
                'deleted_at' => $e->deleted_at?->toDateTimeString(),
                'finalizado' => VigenciaEvento::haFinalizado($e),
                'faltantes' => $this->elementosFaltantes($e),
            ])->values();

        return Inertia::render('Eventos/Eliminados', ['eventos' => $eventos]);
    }

    /** @return list<string> Lo que el evento debería tener y ya no tiene (archivos, conferencistas, contenido). */
    private function elementosFaltantes(Evento $evento): array
    {
        $evento->loadMissing(['conferencistas:id', 'contenidoTematico' => fn ($q) => $q->withTrashed()]);
        $existe = fn (?string $ruta) => filled($ruta) && Storage::disk('public')->exists(str_replace(['/storage/', 'storage/'], '', $ruta));
        $faltantes = [];

        if (! $existe($evento->imagen_relacionada)) {
            $faltantes[] = 'imagen';
        }
        if (filled($evento->imagen_movil) && ! $existe($evento->imagen_movil)) {
            $faltantes[] = 'imagen móvil';
        }
        if (! $existe($evento->url_folleto)) {
            $faltantes[] = 'folleto';
        }
        if (filled($evento->url_folleto_secundario) && ! $existe($evento->url_folleto_secundario)) {
            $faltantes[] = 'folleto adicional';
        }
        if ($evento->conferencistas->isEmpty()) {
            $faltantes[] = 'conferencistas';
        }
        if ($evento->contenidoTematico === null || $evento->contenidoTematico->trashed()) {
            $faltantes[] = 'contenido temático';
        }

        return $faltantes;
    }

    public function archivados(): Response
    {
        $eventos = Evento::with([
            'areaFormacion',
            'estado',
            'conferencistas',
            'contenidoTematico',
            'organizador.perfilOrganizador'
        ])
            ->where('estado_id', 5)
            ->latest()
            ->get();


        $organizador = Usuario::whereHas('perfilOrganizador', function ($query) {
            $query->where('rol_id', 3);
        })
            ->with('perfilOrganizador')
            ->get()
            ->map(fn($u) => [
                'id' => $u->id,
                'nombre' => $u->perfilOrganizador
                    ? $u->perfilOrganizador->primer_nombre . ' ' . $u->perfilOrganizador->segundo_nombre . ' ' . $u->perfilOrganizador->primer_apellido
                    : $u->email
            ]);

        return Inertia::render('Eventos/Papelera', [
            'eventos' => $eventos,
            'areas' => AreaFormacion::all(),
            'estados' => Estado::all(),
            'conferencistas' => PerfilConferencista::with('areaEncargada')->get(),
            'formularios' => FormularioBase::all(),
            'organizador' => $organizador
        ]);
    }
}