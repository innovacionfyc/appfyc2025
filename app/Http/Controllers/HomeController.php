<?php

namespace App\Http\Controllers;

use App\Models\Evento;
use App\Support\Eventos\VigenciaEvento;
use Inertia\Inertia;
use Carbon\Carbon;

class HomeController extends Controller
{
    /**
     * Muestra la página de bienvenida.
     */
   public function show()
{
    $eventosDb = Evento::with(['estado', 'areaFormacion'])
        ->enPortada()
        ->orderBy('fecha_hora_inicio', 'asc')
        ->get();

    $eventosMapeados = $eventosDb->map(function ($evento) {
        return [
            'id' => $evento->id,
            'title' => $evento->titulo,
            'mode' => $evento->modo_evento,
            'subtitle' => $evento->subtitulo ?? $evento->areaFormacion->nombre,
            
            'fecha_hora_inicio' => $evento->fecha_hora_inicio,
            'fecha_hora_fin' => $evento->fecha_hora_fin,
            
            'mode_event' => $evento->modalidad === 'Virtual' ? 'Virtual' : ($evento->modalidad ?? 'Por definir'),
            'city' => $evento->modalidad === 'Virtual' ? 'Virtual' : ($evento->ubicacion ?? 'Por definir'),
            'imageThumb' => $evento->imagen_relacionada ? '/storage/' . $evento->imagen_relacionada : '/images/default-bg.webp',
            'imageBg' => $evento->imagen_relacionada ? '/storage/' . $evento->imagen_relacionada : '/images/default-bg.webp',
            'imageMobile' => $evento->imagen_movil ? '/storage/' . $evento->imagen_movil : null,
            // El banner es un arte con título, fecha y llamado a inscribirse: se muestra completo, sin recortes.
            'arte' => $evento->tipo_evento === Evento::PUBLICAMENTE_HABLANDO && $evento->imagen_relacionada !== null,
            'cta_text' => 'Inscribirme',
            'cta_url' => route('evento.show', $evento->slug),
            'badge' => $evento->modalidad,
            'rating' => 5,
            'hex_principal' => $evento->areaFormacion->color_hex_principal,
            'area' => $evento->areaFormacion->nombre
        ];
    });

    return Inertia::render('Home/Welcome', [
        'eventosHero' => $eventosMapeados->isEmpty() ? [] : $eventosMapeados
    ]);
}

    public function showPlantilla($slug)
    {
        $evento = Evento::with([
            'areaFormacion',
            // Solo los campos que la ficha pública pinta. El perfil del conferencista guarda además su
            // teléfono, su correo y la dirección de su hoja de vida, que no se muestran en ningún sitio
            // de la página y que, cargando la relación entera, viajaban igualmente hasta el navegador de
            // cualquier visitante. El panel sigue viéndolos: los consulta por su propio camino.
            'conferencistas' => fn ($consulta) => $consulta->select([
                'perfil_conferencistas.id',
                'primer_nombre',
                'segundo_nombre',
                'primer_apellido',
                'segundo_apellido',
                'foto',
                'biografia',
            ]),
            'contenidoTematico',
            'formularioBase',
            // El organizador NO se carga: la ficha pública no pinta ni un campo suyo, y su perfil guarda
            // el teléfono corporativo, el correo principal y el número de documento, que viajaban hasta el
            // navegador de cualquier visitante por el solo hecho de venir en la relación. Un número de
            // documento identifica a una persona: no es un dato de contacto, y no tiene nada que hacer aquí.
        ])
        ->where('slug', $slug)
        ->firstOrFail();

        // La ficha se conserva aunque el evento haya terminado o esté archivado; solo se retira la inscripción.
        $vigencia = VigenciaEvento::estadoPublico($evento);
        if (! $vigencia['inscripcion_visible']) {
            $evento->url_formulario_inscripcion = null;
        }

        return Inertia::render('Home/Plantilla', [
            'evento' => $evento,
            'vigencia' => $vigencia,
        ]);
    }
}