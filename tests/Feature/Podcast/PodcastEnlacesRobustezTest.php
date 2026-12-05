<?php

namespace Tests\Feature\Podcast;

use App\Models\PodcastComentario;
use App\Models\PodcastEpisodio;
use App\Models\PodcastReaccion;
use App\Support\EstadoResolver;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Preflight de las URL históricas: concurrencia, visibilidad, interacciones y la ventana de
 * despliegue en la que el código ya está publicado pero la migración todavía no corrió.
 */
class PodcastEnlacesRobustezTest extends PodcastTestCase
{
    /* ---------------- Concurrencia, colisiones y conservación ---------------- */

    public function test_dos_copias_del_mismo_episodio_no_pierden_ninguna_url_intermedia(): void
    {
        $episodio = $this->episodio();
        $primera = PodcastEpisodio::findOrFail($episodio->id);
        $segunda = PodcastEpisodio::findOrFail($episodio->id); // leída antes de que la primera guarde

        $primera->update(['slug' => 't1-e02-intermedia']);
        $segunda->update(['slug' => 't1-e02-final']);

        $this->assertEqualsCanonicalizing(
            [self::SLUG_ORIGINAL, 't1-e02-intermedia'],
            DB::table('slug_historial')->pluck('slug')->all()
        );
    }

    public function test_una_edicion_que_cruza_con_otra_deja_titulo_y_url_coherentes(): void
    {
        $episodio = $this->episodio();
        $cruzada = false;

        // Justo después de que la petición carga el episodio, "otra persona" guarda un título nuevo.
        PodcastEpisodio::retrieved(function (PodcastEpisodio $e) use (&$cruzada) {
            if (! $cruzada) {
                $cruzada = true;
                DB::table('podcast_episodios')->where('id', $e->id)
                    ->update(['titulo' => 'Título de otra persona', 'slug' => 't1-e02-titulo-de-otra-persona']);
            }
        });

        $this->actingAs($this->admin())
            ->put(route('podcast.episodios.update', $episodio->id), $this->datos())
            ->assertSessionHasNoErrors();

        $final = $episodio->fresh();
        $this->assertSame('Título original', $final->titulo);
        $this->assertSame(self::SLUG_ORIGINAL, $final->slug);
        $this->get('/podcast/t1-e02-titulo-de-otra-persona')->assertStatus(301)->assertRedirect('/podcast/'.self::SLUG_ORIGINAL);
    }

    public function test_si_la_actualizacion_falla_no_queda_historial_a_medias(): void
    {
        $episodio = $this->episodio();
        DB::unprepared("CREATE TRIGGER falla_historial BEFORE INSERT ON slug_historial BEGIN SELECT RAISE(ABORT, 'fallo simulado'); END");

        $this->actingAs($this->admin())
            ->put(route('podcast.episodios.update', $episodio->id), $this->datos(['titulo' => 'Segundo título']))
            ->assertSessionHasErrors('general');

        $this->assertSame(self::SLUG_ORIGINAL, $episodio->fresh()->slug);
        $this->assertSame('Título original', $episodio->fresh()->titulo);
        $this->assertSame(0, DB::table('slug_historial')->count());
    }

    public function test_la_base_de_datos_impide_que_una_url_antigua_tenga_dos_duenos(): void
    {
        $fila = ['modelo_tipo' => PodcastEpisodio::class, 'modelo_id' => 1, 'slug' => 'repetida'];
        DB::table('slug_historial')->insert($fila);

        $this->expectException(QueryException::class);
        DB::table('slug_historial')->insert(array_merge($fila, ['modelo_id' => 2]));
    }

    public function test_el_historial_sobrevive_a_la_papelera_y_a_la_restauracion(): void
    {
        $episodio = $this->episodio();
        $this->editar($episodio, ['numero' => 5]);
        $episodio->fresh()->delete();

        // Mientras está en la papelera, su URL antigua sigue reservada.
        $this->actingAs($this->admin())
            ->post(route('podcast.episodios.store'), $this->datos(['numero' => 2]))
            ->assertSessionHasNoErrors();
        $this->assertSame(self::SLUG_ORIGINAL.'-2', PodcastEpisodio::where('numero', 2)->value('slug'));

        $this->actingAs($this->admin())->post(route('podcast.episodios.restore', $episodio->id));

        $this->get('/podcast/'.self::SLUG_ORIGINAL)->assertStatus(301)->assertRedirect('/podcast/t1-e05-titulo-original');
    }

    /* ---------------- Visibilidad ---------------- */

    /** @return array<string, array{string}> */
    public static function ocultamientos(): array
    {
        return [
            'borrador' => ['borrador'], 'archivado' => ['archivado'], 'eliminado' => ['eliminado'],
            'temporada inactiva' => ['temporada_inactiva'], 'temporada eliminada' => ['temporada_eliminada'],
        ];
    }

    #[DataProvider('ocultamientos')]
    public function test_un_episodio_oculto_no_se_revela_por_ninguna_ruta_antigua(string $caso): void
    {
        $episodio = $this->episodio();
        $this->editar($episodio, ['titulo' => 'Secreto reservado']);
        auth()->logout();
        PodcastComentario::create(['episodio_id' => $episodio->id, 'nombre' => 'Visitante', 'contenido' => 'Comentario aprobado de prueba', 'estado_moderacion' => PodcastComentario::APROBADO]);

        $e = $episodio->fresh();
        match ($caso) {
            'borrador' => $e->update(['estado_id' => EstadoResolver::borrador()]),
            'archivado' => $e->update(['estado_id' => EstadoResolver::archivado()]),
            'eliminado' => $e->delete(),
            'temporada_inactiva' => $e->temporada->update(['estado_id' => EstadoResolver::borrador()]),
            'temporada_eliminada' => $e->temporada->delete(),
        };

        foreach ([self::SLUG_ORIGINAL, 't1-e02-secreto-reservado'] as $slug) {
            $pagina = $this->get('/podcast/'.$slug)->assertNotFound();
            $this->assertNull($pagina->headers->get('Location'));
            $this->getJson("/podcast/{$slug}/comentarios")->assertNotFound()->assertDontSee('Comentario aprobado');
            $this->postJson("/podcast/{$slug}/comentarios", ['nombre' => 'Visitante', 'contenido' => 'Otro comentario de prueba'])->assertNotFound();
            $this->postJson("/podcast/{$slug}/reaccion", ['accion' => 'dar'])->assertNotFound();
        }

        $this->assertSame(0, PodcastReaccion::count());
        $this->assertSame(1, PodcastComentario::count());
    }

    public function test_la_redireccion_no_se_guarda_en_caches_compartidas(): void
    {
        $episodio = $this->episodio();
        $this->editar($episodio, ['titulo' => 'Segundo título']);

        $cache = (string) $this->get('/podcast/'.self::SLUG_ORIGINAL)->assertStatus(301)->headers->get('Cache-Control');

        $this->assertStringContainsString('private', $cache);
        $this->assertStringContainsString('no-store', $cache);
        $this->assertStringNotContainsString('public', $cache);
    }

    /* ---------------- Comentarios y reacciones desde enlaces anteriores ---------------- */

    public function test_la_url_antigua_y_la_nueva_comparten_reacciones_y_comentarios_sin_duplicar(): void
    {
        $episodio = $this->episodio();
        $this->editar($episodio, ['titulo' => 'Segundo título']);
        auth()->logout();
        PodcastComentario::create(['episodio_id' => $episodio->id, 'nombre' => 'Visitante', 'contenido' => 'Comentario aprobado de prueba', 'estado_moderacion' => PodcastComentario::APROBADO]);

        $cookie = $this->postJson('/podcast/'.self::SLUG_ORIGINAL.'/reaccion', ['accion' => 'dar'])
            ->assertOk()->getCookie('podcast_visitante');
        $this->withCredentials()->withCookie('podcast_visitante', $cookie->getValue());

        $this->postJson('/podcast/t1-e02-segundo-titulo/reaccion', ['accion' => 'dar'])->assertJson(['total' => 1, 'activo' => true]);
        $this->postJson('/podcast/'.self::SLUG_ORIGINAL.'/reaccion', ['accion' => 'quitar'])->assertJson(['total' => 0, 'activo' => false]);

        $antiguos = $this->getJson('/podcast/'.self::SLUG_ORIGINAL.'/comentarios')->assertOk()->json();
        $this->assertSame($antiguos, $this->getJson('/podcast/t1-e02-segundo-titulo/comentarios')->json());
        $this->assertSame(1, $antiguos['total']);

        $envio = ['nombre' => 'Visitante', 'contenido' => 'El mismo texto enviado dos veces'];
        $this->postJson('/podcast/'.self::SLUG_ORIGINAL.'/comentarios', $envio)->assertCreated();
        $this->postJson('/podcast/t1-e02-segundo-titulo/comentarios', $envio)->assertStatus(422);
    }

    /* ---------------- Ventana de despliegue: código publicado, migración pendiente ---------------- */

    public function test_sin_la_tabla_las_paginas_publicas_funcionan_igual_que_antes(): void
    {
        $this->episodio();
        Schema::drop('slug_historial');

        $this->get('/podcast')->assertOk();
        $this->get('/podcast/'.self::SLUG_ORIGINAL)->assertOk();
        $this->get('/podcast/t1-e09-no-existe')->assertNotFound();
        $this->getJson('/podcast/t1-e09-no-existe/comentarios')->assertNotFound();
        $this->postJson('/podcast/t1-e09-no-existe/reaccion', ['accion' => 'dar'])->assertNotFound();
        $this->postJson('/podcast/'.self::SLUG_ORIGINAL.'/reaccion', ['accion' => 'dar'])->assertOk();
    }

    public function test_sin_la_tabla_el_panel_guarda_los_cambios_sin_tocar_la_url_publica(): void
    {
        $episodio = $this->episodio();
        Schema::drop('slug_historial');

        $this->editar($episodio, ['titulo' => 'Segundo título']);

        $this->assertSame('Segundo título', $episodio->fresh()->titulo);
        $this->assertSame(self::SLUG_ORIGINAL, $episodio->fresh()->slug);
        $this->get('/podcast/'.self::SLUG_ORIGINAL)->assertOk();

        $this->actingAs($this->admin())
            ->post(route('podcast.episodios.store'), $this->datos(['numero' => 3, 'titulo' => 'Tercero']))
            ->assertSessionHasNoErrors();
        $this->assertSame('t1-e03-tercero', PodcastEpisodio::where('numero', 3)->value('slug'));
    }
}
