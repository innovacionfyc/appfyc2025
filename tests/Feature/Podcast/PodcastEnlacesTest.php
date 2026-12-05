<?php

namespace Tests\Feature\Podcast;

use App\Models\PodcastComentario;
use App\Models\PodcastEpisodio;
use App\Models\PodcastReaccion;
use App\Support\EstadoResolver;
use Illuminate\Support\Facades\DB;

/**
 * Estabilidad de las URL públicas del podcast: al cambiar el título (o número o temporada) de un
 * episodio, sus direcciones anteriores siguen llevando a él. Datos ficticios, SQLite en memoria.
 */
class PodcastEnlacesTest extends PodcastTestCase
{
    public function test_al_cambiar_el_titulo_la_url_anterior_redirige_de_forma_permanente(): void
    {
        $episodio = $this->episodio();

        $this->editar($episodio, ['titulo' => 'Compliance y propósito']);

        $this->assertSame('t1-e02-compliance-y-proposito', $episodio->fresh()->slug);
        $this->get('/podcast/'.self::SLUG_ORIGINAL)
            ->assertStatus(301)
            ->assertRedirect('/podcast/t1-e02-compliance-y-proposito');
        $this->get('/podcast/t1-e02-compliance-y-proposito')->assertOk();
    }

    public function test_tras_varios_cambios_cada_url_antigua_apunta_directamente_a_la_vigente(): void
    {
        $episodio = $this->episodio();

        $this->editar($episodio, ['titulo' => 'Segundo título']);
        $this->editar($episodio, ['titulo' => 'Tercer título']);

        foreach ([self::SLUG_ORIGINAL, 't1-e02-segundo-titulo'] as $antiguo) {
            $this->get('/podcast/'.$antiguo)->assertStatus(301)->assertRedirect('/podcast/t1-e02-tercer-titulo');
        }
    }

    public function test_volver_a_un_titulo_anterior_no_crea_un_bucle(): void
    {
        $episodio = $this->episodio();

        $this->editar($episodio, ['titulo' => 'Segundo título']);
        $this->editar($episodio, ['titulo' => 'Título original']);

        $this->get('/podcast/'.self::SLUG_ORIGINAL)->assertOk();
        $this->get('/podcast/t1-e02-segundo-titulo')->assertStatus(301)->assertRedirect('/podcast/'.self::SLUG_ORIGINAL);
    }

    public function test_la_redireccion_conserva_los_parametros_y_no_se_almacena(): void
    {
        $episodio = $this->episodio();
        $this->editar($episodio, ['titulo' => 'Segundo título']);

        $respuesta = $this->get('/podcast/'.self::SLUG_ORIGINAL.'?utm_source=boletin&utm_medium=correo');

        $respuesta->assertStatus(301)->assertRedirect('/podcast/t1-e02-segundo-titulo?utm_medium=correo&utm_source=boletin');
        $this->assertStringContainsString('no-store', (string) $respuesta->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('max-age', (string) $respuesta->headers->get('Cache-Control'));
    }

    public function test_cambiar_el_numero_tambien_conserva_la_url_anterior(): void
    {
        $episodio = $this->episodio();

        $this->editar($episodio, ['numero' => 5]);

        $this->get('/podcast/'.self::SLUG_ORIGINAL)->assertStatus(301)->assertRedirect('/podcast/t1-e05-titulo-original');
    }

    public function test_guardar_sin_cambiar_la_identidad_no_registra_historial(): void
    {
        $episodio = $this->episodio();

        $this->editar($episodio, ['titulo' => 'TÍTULO ORIGINAL', 'descripcion' => 'Otra descripción']);

        $this->assertSame(self::SLUG_ORIGINAL, $episodio->fresh()->slug);
        $this->assertSame(0, DB::table('slug_historial')->count());
    }

    public function test_un_episodio_no_publico_no_se_revela_por_su_url_antigua(): void
    {
        $episodio = $this->episodio();
        $this->editar($episodio, ['titulo' => 'Segundo título', 'estado_id' => EstadoResolver::borrador()]);

        $this->get('/podcast/'.self::SLUG_ORIGINAL)->assertNotFound();

        $this->editar($episodio, ['titulo' => 'Segundo título', 'estado_id' => EstadoResolver::activo()]);
        $episodio->fresh()->delete();

        $this->get('/podcast/'.self::SLUG_ORIGINAL)->assertNotFound();
    }

    public function test_una_url_que_nunca_existio_sigue_dando_404(): void
    {
        $this->episodio();

        $this->get('/podcast/t1-e09-no-existe')->assertNotFound();
    }

    public function test_un_episodio_nuevo_no_puede_apropiarse_de_una_url_antigua_de_otro(): void
    {
        $episodio = $this->episodio();
        $this->editar($episodio, ['numero' => 5]);

        $this->actingAs($this->admin())
            ->post(route('podcast.episodios.store'), $this->datos(['numero' => 2, 'titulo' => 'Título original']))
            ->assertSessionHasNoErrors();

        $nuevo = PodcastEpisodio::where('numero', 2)->firstOrFail();

        $this->assertSame(self::SLUG_ORIGINAL.'-2', $nuevo->slug);
        $this->get('/podcast/'.self::SLUG_ORIGINAL)->assertStatus(301)->assertRedirect('/podcast/t1-e05-titulo-original');
    }

    public function test_renombrar_conserva_comentarios_reacciones_y_demas_datos(): void
    {
        $episodio = $this->episodio(['destacado' => true, 'duracion_segundos' => 1798]);
        $comentario = PodcastComentario::create([
            'episodio_id' => $episodio->id, 'nombre' => 'Visitante', 'contenido' => 'Comentario de prueba local',
            'estado_moderacion' => PodcastComentario::APROBADO,
        ]);
        $reaccion = PodcastReaccion::create(['episodio_id' => $episodio->id, 'tipo' => PodcastReaccion::ME_GUSTA, 'fingerprint' => str_repeat('a', 64)]);

        $this->editar($episodio, ['titulo' => 'Segundo título', 'destacado' => true, 'duracion_segundos' => 1798]);

        $despues = $episodio->fresh();
        $this->assertTrue($despues->destacado);
        $this->assertSame(1798, $despues->duracion_segundos);
        $this->assertSame($episodio->estado_id, $despues->estado_id);
        $this->assertSame($episodio->id, $comentario->fresh()->episodio_id);
        $this->assertSame($episodio->id, $reaccion->fresh()->episodio_id);
    }

    public function test_una_pestana_abierta_con_la_url_antigua_puede_seguir_comentando_y_reaccionando(): void
    {
        $episodio = $this->episodio();
        $this->editar($episodio, ['titulo' => 'Segundo título']);
        auth()->logout();

        $this->postJson('/podcast/'.self::SLUG_ORIGINAL.'/reaccion', ['accion' => 'dar'])->assertOk()->assertJson(['total' => 1]);
        $this->postJson('/podcast/'.self::SLUG_ORIGINAL.'/comentarios', ['nombre' => 'Visitante', 'contenido' => 'Comentario de prueba local'])->assertCreated();
        $this->getJson('/podcast/'.self::SLUG_ORIGINAL.'/comentarios')->assertOk();

        $this->assertSame(1, PodcastComentario::where('episodio_id', $episodio->id)->count());
    }
}
