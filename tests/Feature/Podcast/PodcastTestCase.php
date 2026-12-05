<?php

namespace Tests\Feature\Podcast;

use App\Models\PodcastEpisodio;
use App\Models\PodcastTemporada;
use App\Models\Usuario;
use App\Support\EstadoResolver;
use Database\Seeders\AreaFormacionSeeder;
use Database\Seeders\EquipoSeeder;
use Database\Seeders\EstadosSeeder;
use Database\Seeders\RolSeeder;
use Database\Seeders\TipoDocumentosSeeder;
use Database\Seeders\UsuarioSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Base de las pruebas del podcast. Igual que en Credential Flow, no usa RefreshDatabase: algunas
 * migraciones de `eventos` solo corren en MySQL. Se migran únicamente las tablas necesarias.
 */
abstract class PodcastTestCase extends TestCase
{
    protected const SLUG_ORIGINAL = 't1-e02-titulo-original';

    private const MIGRACIONES = [
        'database/migrations/2026_02_23_173914_estado_table.php',
        'database/migrations/2026_02_23_174005_tipos_documento_table.php',
        'database/migrations/2026_02_23_174030_roles_table.php',
        'database/migrations/2026_02_23_174108_areas_formacion_table.php',
        'database/migrations/2026_02_23_174226_equipos_fyc_table.php',
        'database/migrations/2026_02_23_174318_usuarios_table.php',
        'database/migrations/2026_02_23_174423_perfil_organizadores_table.php',
        'database/migrations/2026_02_23_174512_perfil_conferencistas_table.php',
        'database/migrations/2026_02_26_205405_create_movimientos_table.php',
        'database/migrations/2026_09_22_210001_podcast_temporadas_table.php',
        'database/migrations/2026_09_22_210002_podcast_episodios_table.php',
        'database/migrations/2026_09_22_210003_podcast_comentarios_table.php',
        'database/migrations/2026_09_22_210004_podcast_reacciones_table.php',
        'database/migrations/2026_12_06_100000_slug_historial_table.php',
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
        EstadoResolver::limpiarCache();

        $this->artisan('migrate', ['--path' => self::MIGRACIONES, '--force' => true])->assertExitCode(0);

        $this->seed([
            EstadosSeeder::class,
            TipoDocumentosSeeder::class,
            AreaFormacionSeeder::class,
            EquipoSeeder::class,
            RolSeeder::class,
            UsuarioSeeder::class,
        ]);
    }

    /** routes/web.php usa require_once: en la segunda aplicación del proceso hay que recargarlas. */
    private function registrarRutasSiFaltan(): void
    {
        if (Route::has('podcast.show')) {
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

    /** Rol `admin`. */
    protected function admin(): Usuario
    {
        return Usuario::where('correo_principal', 'erik@fycconsultores.com')->firstOrFail();
    }

    protected function temporada(): PodcastTemporada
    {
        return PodcastTemporada::firstOrCreate(
            ['numero' => 1],
            ['titulo' => 'Temporada de prueba', 'slug' => 'temporada-de-prueba', 'estado_id' => EstadoResolver::activo()]
        );
    }

    protected function episodio(array $extra = []): PodcastEpisodio
    {
        return PodcastEpisodio::create(array_merge([
            'temporada_id' => $this->temporada()->id,
            'numero' => 2,
            'titulo' => 'Título original',
            'slug' => self::SLUG_ORIGINAL,
            'invitado_nombre' => 'Persona Invitada',
            'descripcion' => 'Descripción de prueba',
            'youtube_video_id' => 'DEMO0000002',
            'youtube_url' => 'https://www.youtube.com/watch?v=DEMO0000002',
            'estado_id' => EstadoResolver::activo(),
        ], $extra));
    }

    protected function datos(array $cambios = []): array
    {
        return array_merge([
            'temporada_id' => $this->temporada()->id,
            'numero' => 2,
            'titulo' => 'Título original',
            'invitado_nombre' => 'Persona Invitada',
            'descripcion' => 'Descripción de prueba',
            'youtube_url' => 'https://www.youtube.com/watch?v=DEMO0000002',
            'estado_id' => EstadoResolver::activo(),
        ], $cambios);
    }

    /** Edita por el flujo real del panel. */
    protected function editar(PodcastEpisodio $episodio, array $cambios): void
    {
        $actual = $episodio->fresh();

        $this->actingAs($this->admin())
            ->put(route('podcast.episodios.update', $episodio->id), $this->datos(array_merge(
                ['numero' => $actual->numero, 'titulo' => $actual->titulo],
                $cambios
            )))
            ->assertSessionHasNoErrors();
    }
}
