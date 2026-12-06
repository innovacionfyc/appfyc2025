<?php

namespace Tests\Feature\Eventos;

use App\Models\ContenidoTematico;
use App\Models\Evento;
use App\Models\Movimiento;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

/** Auditoría con valores anteriores y nuevos, archivo reversible y eliminación sin pérdida. */
class ArchivoAuditoriaEventosTest extends EventosTestCase
{
    private function archivos(Evento $e): array
    {
        return array_filter([$e->imagen_relacionada, $e->imagen_movil, $e->url_folleto, $e->url_folleto_secundario]);
    }

    private function assertIntacto(Evento $antes): void
    {
        $despues = Evento::withTrashed()->findOrFail($antes->id);
        foreach ($this->archivos($antes) as $ruta) {
            Storage::disk('public')->assertExists($ruta);
        }
        foreach (['slug', 'titulo', 'fecha_hora_inicio', 'fecha_hora_fin', 'texto_dinamico', 'imagen_relacionada', 'imagen_movil', 'url_folleto', 'url_folleto_secundario', 'url_formulario_inscripcion'] as $campo) {
            $this->assertSame($antes->{$campo}, $despues->{$campo}, $campo);
        }
        $this->assertSame(1, DB::table('evento_conferencista')->where('evento_id', $antes->id)->count());
        $this->assertNull(ContenidoTematico::withTrashed()->find($antes->contenido_tematico_id)->deleted_at);
    }

    public function test_editar_registra_valores_anteriores_y_nuevos_solo_de_lo_que_cambio(): void
    {
        $evento = $this->evento();

        $this->actingAs($this->admin())->put(route('eventos.update', $evento->id), $this->formulario($evento, [
            'titulo' => 'Título nuevo', 'fecha_hora_fin' => '2026-12-12 13:00:00',
        ]))->assertSessionHasNoErrors();

        $m = $this->movimientos('actualizacion')->sole()->metadata;
        $this->assertSame($evento->id, $m['evento_id']);
        $this->assertEqualsCanonicalizing(['titulo', 'slug', 'fecha_hora_fin'], array_keys($m['cambios']));
        $this->assertSame(['antes' => '2026-12-11 13:00:00', 'despues' => '2026-12-12 13:00:00'], $m['cambios']['fecha_hora_fin']);
        $this->assertSame(['antes' => $evento->titulo, 'despues' => 'Título nuevo'], $m['cambios']['titulo']);
        $this->assertSame([], $m['advertencias_aceptadas']);
        // Nada de contenido ni datos de contacto: solo identificador, cambios, advertencias y el rastro que ya tenían los movimientos.
        $this->assertEqualsCanonicalizing(['ip', 'ua', 'evento_id', 'cambios', 'advertencias_aceptadas'], array_keys($m));
    }

    public function test_guardar_sin_cambiar_esos_campos_no_inventa_cambios(): void
    {
        $evento = $this->evento();
        $datos = $this->formulario($evento, ['ubicacion' => 'Otra sede']);

        $this->actingAs($this->admin())->put(route('eventos.update', $evento->id), $datos)->assertSessionHasNoErrors();
        $evento->refresh();
        $this->put(route('eventos.update', $evento->id), $this->formulario($evento))->assertSessionHasNoErrors();

        $ultimo = $this->movimientos('actualizacion')->last()->metadata;
        $this->assertSame([], $ultimo['cambios']);
    }

    public function test_una_edicion_que_cruza_con_otra_registra_el_valor_que_habia_al_guardar(): void
    {
        $evento = $this->evento();
        $datos = $this->formulario($evento, ['titulo' => 'Mi título']);
        $cruzada = false;
        Evento::retrieved(function (Evento $e) use (&$cruzada) {
            if (! $cruzada) {
                $cruzada = true;
                DB::table('eventos')->where('id', $e->id)->update(['titulo' => 'Título de otra persona']);
            }
        });

        $this->actingAs($this->admin())->put(route('eventos.update', $evento->id), $datos)->assertSessionHasNoErrors();

        $this->assertSame('Título de otra persona', $this->movimientos('actualizacion')->sole()->metadata['cambios']['titulo']['antes']);
    }

    public function test_si_la_auditoria_falla_el_cambio_no_se_guarda(): void
    {
        $evento = $this->evento();
        DB::unprepared("CREATE TRIGGER falla_mov BEFORE INSERT ON movimientos BEGIN SELECT RAISE(ABORT, 'fallo simulado'); END");

        $this->actingAs($this->admin())->put(route('eventos.update', $evento->id), $this->formulario($evento, ['titulo' => 'No debe quedar']))
            ->assertSessionHasErrors('general');
        $this->patch(route('eventos.archivar', $evento->id));

        $this->assertSame($evento->titulo, $evento->fresh()->titulo);
        $this->assertSame(1, (int) $evento->fresh()->estado_id);
    }

    public function test_archivar_conserva_todo_y_la_ficha_publica(): void
    {
        $evento = $this->evento();

        $this->actingAs($this->admin())->patch(route('eventos.archivar', $evento->id))->assertSessionHas('success');

        $this->assertSame(5, (int) $evento->fresh()->estado_id);
        $this->assertNull($evento->fresh()->deleted_at);
        $this->assertIntacto($evento);
        $this->get("/evento/{$evento->slug}")->assertOk();
        $this->assertSame(['antes' => 1, 'despues' => 5], $this->movimientos('archivo')->sole()->metadata['cambios']['estado_id']);
    }

    public function test_archivar_dos_veces_no_duplica_el_registro(): void
    {
        $evento = $this->evento();

        $this->actingAs($this->admin())->patch(route('eventos.archivar', $evento->id));
        $this->patch(route('eventos.archivar', $evento->id))->assertSessionHas('error');

        $this->assertCount(1, $this->movimientos('archivo'));
    }

    public function test_recuperar_devuelve_el_estado_anterior(): void
    {
        $evento = $this->evento(['estado_id' => 2]);
        $this->actingAs($this->admin())->patch(route('eventos.archivar', $evento->id));

        $this->patch(route('eventos.desarchivar', $evento->id))->assertSessionHas('success');

        $this->assertSame(2, (int) $evento->fresh()->estado_id);
        $this->assertIntacto($evento);
        $this->assertSame(['antes' => 5, 'despues' => 2], $this->movimientos('desarchivo')->sole()->metadata['cambios']['estado_id']);
        $this->patch(route('eventos.desarchivar', $evento->id))->assertSessionHas('error');
    }

    public function test_un_archivado_sin_registro_previo_vuelve_a_activo(): void
    {
        $evento = $this->evento(['estado_id' => 5]);

        $this->actingAs($this->admin())->patch(route('eventos.desarchivar', $evento->id));

        $this->assertSame(1, (int) $evento->fresh()->estado_id);
    }

    public function test_recuperar_un_evento_finalizado_no_lo_devuelve_a_la_portada(): void
    {
        $evento = $this->evento(['estado_id' => 5, 'fecha_hora_inicio' => '2026-11-01 08:00:00', 'fecha_hora_fin' => '2026-11-01 13:00:00']);

        $this->actingAs($this->admin())->patch(route('eventos.desarchivar', $evento->id));

        $this->assertSame(0, Evento::enPortada()->count());
    }

    public function test_eliminar_exige_super_admin_y_la_palabra_de_confirmacion(): void
    {
        $evento = $this->evento();

        $this->actingAs($this->admin())->delete(route('eventos.destroy', $evento->id), ['confirmacion' => 'ELIMINAR'])->assertForbidden();
        $this->actingAs($this->superAdmin())->delete(route('eventos.destroy', $evento->id))->assertSessionHasErrors('confirmacion');

        $this->assertNull($evento->fresh()->deleted_at);
        $this->assertSame(0, Movimiento::count());
    }

    public function test_eliminar_retira_el_evento_sin_destruir_nada_y_queda_registrado(): void
    {
        $evento = $this->evento();

        $this->actingAs($this->superAdmin())->delete(route('eventos.destroy', $evento->id), ['confirmacion' => 'ELIMINAR'])->assertSessionHas('success');

        $this->assertSoftDeleted('eventos', ['id' => $evento->id]);
        $this->assertIntacto($evento);
        $this->get("/evento/{$evento->slug}")->assertNotFound();
        $m = $this->movimientos('eliminacion')->sole();
        $this->assertSame($evento->id, $m->metadata['evento_id']);
        $this->assertSame($evento->titulo, $m->metadata['cambios']['titulo']['antes']);

        $this->post(route('eventos.restore', $evento->id))->assertSessionHas('success');
        $this->assertNull($evento->fresh()->deleted_at);
        $this->assertIntacto($evento);
        $this->get("/evento/{$evento->slug}")->assertOk();
        $this->assertSame($evento->id, $this->movimientos('restauracion')->sole()->metadata['evento_id']);
    }

    public function test_restaurar_recupera_el_contenido_de_una_eliminacion_antigua(): void
    {
        $evento = $this->evento();
        $evento->contenidoTematico->delete();
        $evento->delete();

        $this->actingAs($this->superAdmin())->post(route('eventos.restore', $evento->id))->assertSessionHas('success');

        $this->assertNotNull(Evento::find($evento->id)->contenidoTematico);
    }

    public function test_archivar_y_recuperar_exigen_rol_administrativo(): void
    {
        $evento = $this->evento();

        foreach (['eventos.archivar', 'eventos.desarchivar'] as $ruta) {
            $this->patch(route($ruta, $evento->id))->assertRedirect(route('login'));
            $this->actingAs($this->comercial())->patch(route($ruta, $evento->id))->assertForbidden();
            auth()->logout();
        }
        $this->assertSame(1, (int) $evento->fresh()->estado_id);
    }

    /** Si aparece otra ruta que escriba eventos, debe pasar por las mismas reglas y la misma auditoría. */
    public function test_solo_el_controlador_de_eventos_escribe_eventos_del_panel(): void
    {
        $escritura = collect(Route::getRoutes())
            ->filter(fn ($r) => array_intersect($r->methods(), ['POST', 'PUT', 'PATCH', 'DELETE'])
                && preg_match('/(Evento|Certificados|Configuraciones|Memorias|Programas)\\\\\w+Controller/', $r->getActionName())
                && ! str_contains($r->getActionName(), 'CredentialFlow'))
            ->map(fn ($r) => $r->getActionName())->unique()->values()->all();

        $this->assertNotEmpty($escritura);
        foreach ($escritura as $accion) {
            $this->assertStringContainsString('Controllers\\Evento\\EventoController@', $accion);
        }
    }
}
