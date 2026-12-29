<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Support\Eventos\VigenciaEvento;
use App\Traits\HasAuditFields;

class Evento extends Model
{
    use SoftDeletes, HasAuditFields;

    protected $table = 'eventos';

    /**
     * «Públicamente Hablando»: serie de encuentros gratuitos con previa inscripción. Su banner es un arte con
     * el título, la fecha y el llamado a inscribirse, por eso se muestra completo en la Home.
     */
    public const PUBLICAMENTE_HABLANDO = 'PUB_HABLANDO';

    /**
     * Tipos sin costo: se guardan sin tarifas ni oferta de valor y no exigen folleto.
     */
    public const TIPOS_SIN_COSTO = [self::PUBLICAMENTE_HABLANDO];

    /** Ids de la tabla `estados` que usa el ciclo de vida de un evento. */
    public const ESTADO_ACTIVO = 1;

    public const ESTADO_ARCHIVADO = 5;

    /** Activos que no han terminado, o que terminan hoy (hora de Colombia). */
    public function scopeEnPortada($query)
    {
        return $query->where('estado_id', self::ESTADO_ACTIVO)
            ->whereRaw('COALESCE(fecha_hora_fin, fecha_hora_inicio) >= ?', [VigenciaEvento::limitePortada()]);
    }

    protected $fillable = [
        'organizador_id',
        'formulario_base_id',
        'contenido_tematico_id',
        'estado_id',
        'area_formacion_id',
        'modo_evento',
        'titulo',
        'slug',
        'subtitulo',
        'imagen_relacionada',
        'imagen_movil',
        'modalidad',
        'url_folleto',
        'url_folleto_secundario',
        'url_formulario_inscripcion',
        'ubicacion',
        'fecha_hora_inicio',
        'fecha_hora_fin',

        'precio_jornada',
        'precio_jornada_presencial',
        'precio_jornada_virtual',
        'precio_jornada_streaming',
        'precio_seminario',
        'precio_seminario_presencial',
        'precio_seminario_streaming',
        'precio_modulo',
        'precio_modulo_virtual',
        'precio_cng',
        'precio_cng_virtual',
        'precio_curso_intensivo_hibrido',
        'precio_curso_intensivo_virtual',
        'precio_diplomado',
        'precio_diplomado_hibrido',
        'precio_diplomado_virtual',

        'tipo_evento',
        'texto_dinamico',
        'color_hex_secundario',
        'tiene_oferta_valor',
        'oferta_valor',
        'estilo_temario',
        'estilo_expertos',
        'estilo_card',
        'estilo_plantilla'

    ];

    protected $casts = [
        'fecha_hora' => 'datetime',
        'precio_jornada' => 'decimal:2',
        'precio_modulo' => 'decimal:2',
    ];

    public function organizador()
    {
        return $this->belongsTo(Usuario::class, 'organizador_id');
    }

    public function perfilOrganizador()
    {
        return $this->belongsTo(PerfilOrganizador::class, 'usuario_id');
    }

    public function estado()
    {
        return $this->belongsTo(Estado::class, 'estado_id');
    }

    public function conferencistas()
    {
        return $this->belongsToMany(
            PerfilConferencista::class,
            'evento_conferencista',
            'evento_id',
            'conferencista_id'
        )->withTimestamps()->withPivot('orden')
            ->orderByPivot('orden', 'asc');
        ;
    }

    public function formularioInscripcion()
    {
        return $this->belongsTo(FormularioInscripcion::class, 'formulario_base_id');
    }

    public function contenidoTematico()
    {
        return $this->belongsTo(ContenidoTematico::class, 'contenido_tematico_id');
    }

    public function areaFormacion()
    {
        return $this->belongsTo(AreaFormacion::class, 'area_formacion_id');
    }

    public function formularioBase()
    {
        return $this->belongsTo(FormularioBase::class, 'formulario_base_id');
    }

}