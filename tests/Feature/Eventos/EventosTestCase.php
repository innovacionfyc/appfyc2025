<?php

namespace Tests\Feature\Eventos;

use App\Models\Evento;
use App\Models\Usuario;
use Database\Seeders\AreaFormacionSeeder;
use Database\Seeders\EquipoSeeder;
use Database\Seeders\EstadosSeeder;
use Database\Seeders\RolSeeder;
use Database\Seeders\TipoDocumentosSeeder;
use Database\Seeders\UsuarioSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Base de las pruebas de eventos. No usa RefreshDatabase: la ampliación del enum `tipo_evento`
 * solo corre en MySQL. Se migran las tablas necesarias y en SQLite el tipo queda como texto.
 */
abstract class EventosTestCase extends TestCase
{
    protected const AHORA = '2026-12-05 10:00:00';

    private const MIGRACIONES = [
        'database/migrations/2026_02_23_173914_estado_table.php',
        'database/migrations/2026_02_23_174005_tipos_documento_table.php',
        'database/migrations/2026_02_23_174030_roles_table.php',
        'database/migrations/2026_02_23_174108_areas_formacion_table.php',
        'database/migrations/2026_02_23_174226_equipos_fyc_table.php',
        'database/migrations/2026_02_23_174318_usuarios_table.php',
        'database/migrations/2026_02_23_174423_perfil_organizadores_table.php',
        'database/migrations/2026_02_23_174512_perfil_conferencistas_table.php',
        'database/migrations/2026_02_23_174552_contenidos_tematicos_table.php',
        'database/migrations/2026_02_23_174632_formulario_base_table.php',
        'database/migrations/2026_02_23_174733_eventos_table.php',
        'database/migrations/2026_02_23_174808_evento_conferencista_table.php',
        'database/migrations/2026_02_26_205405_create_movimientos_table.php',
        'database/migrations/2026_05_29_231430_add_estilo_card_and_estilo_plantilla_to_eventos_table.php',
        'database/migrations/2026_07_16_094539_add_columns_to_conferencistas_and_evento_conferencista_tables.php',
        'database/migrations/2026_08_05_121246_add_columns_eventos.php',
        'database/migrations/2026_09_28_120000_add_sem_dupla_to_eventos_table.php',
        'database/migrations/2026_09_29_150000_add_precio_seminario_presencial_to_eventos_table.php',
        'database/migrations/2026_10_23_100000_add_jor_dupla_to_eventos_table.php',
        'database/migrations/2026_11_25_100000_add_publicamente_hablando_to_eventos_table.php',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        // Salvaguarda: estas pruebas nunca deben tocar la base local (MySQL).
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        $this->registrarRutasSiFaltan();
        $this->withoutVite();
        Storage::fake('public');
        Carbon::setTestNow(Carbon::parse(self::AHORA, 'America/Bogota'));

        $this->artisan('migrate', ['--path' => self::MIGRACIONES, '--force' => true])->assertExitCode(0);
        Schema::table('eventos', function (Blueprint $table) {
            $table->string('tipo_evento')->default('JORNADA')->change();
        });

        $this->seed([
            EstadosSeeder::class,
            TipoDocumentosSeeder::class,
            AreaFormacionSeeder::class,
            EquipoSeeder::class,
            RolSeeder::class,
            UsuarioSeeder::class,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** routes/web.php usa require_once: en la segunda aplicación del proceso hay que recargarlas. */
    private function registrarRutasSiFaltan(): void
    {
        if (Route::has('eventos.store')) {
            return;
        }

        Route::middleware('web')->group(function () {
            foreach (File::allFiles(base_path('routes/web')) as $archivo) {
                require $archivo->getPathname();
            }
        });

        $rutas = app('router')->getRoutes();
        $rutas->refreshNameLookups();
        $rutas->refreshActionLookups();
    }

    protected function admin(): Usuario
    {
        return Usuario::where('correo_principal', 'erik@fycconsultores.com')->firstOrFail();
    }

    protected function superAdmin(): Usuario
    {
        return Usuario::where('correo_principal', 'jhoann@fycconsultores.com')->firstOrFail();
    }

    protected function comercial(): Usuario
    {
        return Usuario::where('correo_principal', 'ale@fycconsultores.com')->firstOrFail();
    }

    protected function conferencistaId(): int
    {
        return DB::table('perfil_conferencistas')->value('id') ?? DB::table('perfil_conferencistas')->insertGetId([
            'primer_nombre' => 'Persona', 'primer_apellido' => 'Ponente',
            'telefono' => '0000000', 'correo' => 'ponente@example.test',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** Evento completo: con folleto, imagen, contenido temático y conferencista. */
    protected function evento(array $extra = []): Evento
    {
        static $n = 0;
        $n++;

        Storage::disk('public')->put("eventos/imagenes/img{$n}.jpg", 'imagen');
        Storage::disk('public')->put("eventos/imagenes/movil{$n}.jpg", 'imagen-movil');
        Storage::disk('public')->put("eventos/folletos/folleto{$n}.pdf", 'folleto');
        Storage::disk('public')->put("eventos/folletos_secundarios/anexo{$n}.pdf", 'anexo');

        $contenido = \App\Models\ContenidoTematico::create(['modulos' => [['tema' => 'Tema uno', 'subtemas' => []]]]);

        $evento = Evento::create(array_merge([
            'organizador_id' => $this->admin()->id,
            'contenido_tematico_id' => $contenido->id,
            'estado_id' => 1,
            'area_formacion_id' => DB::table('areas_formacion')->value('id'),
            'tipo_evento' => 'SEMINARIO',
            'modo_evento' => 'Seminario',
            'titulo' => "Evento de prueba {$n}",
            'slug' => sprintf('abcd%04d-sem-evento-de-prueba-%d', $n, $n),
            'modalidad' => 'Virtual',
            'imagen_relacionada' => "eventos/imagenes/img{$n}.jpg",
            'imagen_movil' => "eventos/imagenes/movil{$n}.jpg",
            'url_folleto' => "eventos/folletos/folleto{$n}.pdf",
            'url_folleto_secundario' => "eventos/folletos_secundarios/anexo{$n}.pdf",
            'url_formulario_inscripcion' => 'https://inscripcion.example.test/registro',
            'fecha_hora_inicio' => '2026-12-10 08:00:00',
            'fecha_hora_fin' => '2026-12-11 13:00:00',
            'precio_seminario' => 100000,
            'tiene_oferta_valor' => false,
        ], $extra));

        $evento->conferencistas()->sync([$this->conferencistaId() => ['orden' => 0]]);

        return $evento->fresh();
    }

    /** Datos del formulario del panel, partiendo de un evento guardado. */
    protected function formulario(?Evento $evento = null, array $cambios = []): array
    {
        $e = $evento?->fresh();

        return array_merge([
            'area_formacion_id' => $e->area_formacion_id ?? DB::table('areas_formacion')->value('id'),
            'tipo_evento' => 'SEMINARIO',
            'organizador_id' => $this->admin()->id,
            'titulo' => $e->titulo ?? 'Evento nuevo',
            'subtitulo' => $e->subtitulo ?? null,
            'modo_evento' => $e->modo_evento ?? 'Seminario',
            'fecha_hora_inicio' => $e->fecha_hora_inicio ?? '2026-12-10 08:00:00',
            'fecha_hora_fin' => $e->fecha_hora_fin ?? '2026-12-11 13:00:00',
            'modalidad' => 'Virtual',
            'ubicacion' => null,
            'precio_seminario' => 100000,
            'tiene_oferta_valor' => false,
            'oferta_valor' => null,
            'color_hex_secundario' => null,
            'texto_dinamico' => null,
            'conferencistas' => [$this->conferencistaId()],
            'contenido_tematico' => [['tema' => 'Tema uno', 'subtemas' => ['Subtema']]],
            'url_formulario_inscripcion' => 'https://inscripcion.example.test/registro',
        ], $cambios);
    }

    protected function folleto(): \Illuminate\Http\Testing\File
    {
        return \Illuminate\Http\UploadedFile::fake()->create('programa.pdf', 10, 'application/pdf');
    }

    protected function movimientos(string $tipo): \Illuminate\Support\Collection
    {
        return \App\Models\Movimiento::where('modulo', 'eventos')->where('tipo', $tipo)->orderBy('id')->get();
    }
}
