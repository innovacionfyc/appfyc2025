<?php

namespace Tests\Feature\Eventos;

use App\Models\ContenidoTematico;
use App\Models\Evento;
use App\Models\Movimiento;
use App\Models\Usuario;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Preflight HOME-004: permisos por rol, recuperación de eventos eliminados, conservación de lo
 * archivado y atomicidad entre el cambio del evento, sus archivos y la auditoría.
 */
class EliminadosYPermisosTest extends EventosTestCase
{
    private function ficheros(Evento $e): array
    {
        return array_values(array_filter([$e->imagen_relacionada, $e->imagen_movil, $e->url_folleto, $e->url_folleto_secundario]));
    }

    /** Usuario con cuenta pero sin perfil de organizador (por ejemplo, un conferencista o un participante). */
    private function sinRol(): Usuario
    {
        return Usuario::create([
            'estado_id' => 1, 'perfil_completo' => false, 'correo_principal' => 'sin.rol@example.test',
            'numero_documento' => '1000000099', 'contrasena' => 'no-se-usa',
        ]);
    }

    /** @return array<string, array{0: string, 1: string}> nombre de ruta y método HTTP */
    public static function rutas(): array
    {
        return [
            'lista' => ['eventos.dashboard', 'get'],
            'archivados' => ['eventos.archivados', 'get'],
            'calendario' => ['eventos.calendario', 'get'],
            'eliminados' => ['eventos.papelera', 'get'],
            'revisar fechas' => ['eventos.revisar-fechas', 'post'],
            'crear' => ['eventos.store', 'post'],
            'editar' => ['eventos.update', 'put'],
            'archivar' => ['eventos.archivar', 'patch'],
            'desarchivar' => ['eventos.desarchivar', 'patch'],
            'eliminar' => ['eventos.destroy', 'delete'],
            'restaurar' => ['eventos.restore', 'post'],
        ];
    }

    private function llamar(string $ruta, string $metodo, Evento $evento): \Illuminate\Testing\TestResponse
    {
        $conId = in_array($ruta, ['eventos.update', 'eventos.archivar', 'eventos.desarchivar', 'eventos.destroy', 'eventos.restore'], true);

        return $this->{$metodo}($conId ? route($ruta, $evento->id) : route($ruta), $conId ? ['confirmacion' => 'ELIMINAR'] : []);
    }

    /** Estas rutas son solo del super-admin: el administrador común queda fuera. */
    private const SOLO_SUPER_ADMIN = ['eventos.papelera', 'eventos.destroy', 'eventos.restore'];

    public function test_la_matriz_de_permisos_por_rol(): void
    {
        $evento = $this->evento();
        $sinRol = $this->sinRol();

        foreach (self::rutas() as [$ruta, $metodo]) {
            auth()->logout();
            $this->llamar($ruta, $metodo, $evento)->assertRedirect(route('login'));

            foreach ([$this->comercial(), $sinRol] as $sinPermiso) {
                $this->actingAs($sinPermiso);
                $this->llamar($ruta, $metodo, $evento)->assertForbidden();
                auth()->logout();
            }

            $this->actingAs($this->admin());
            $r = $this->llamar($ruta, $metodo, $evento);
            in_array($ruta, self::SOLO_SUPER_ADMIN, true)
                ? $r->assertForbidden()
                : $this->assertNotContains($r->getStatusCode(), [401, 403, 404], "El administrador debe poder usar {$ruta}");
            auth()->logout();
        }

        // Nada de lo anterior debió cambiar el evento: solo quien podía actuar (y con datos inválidos) fue rechazado.
        $this->assertNull($evento->fresh()->deleted_at);
        $this->assertSame(0, $this->movimientos('eliminacion')->count());
    }

    public function test_el_super_admin_puede_usar_todo(): void
    {
        $evento = $this->evento();
        $this->actingAs($this->superAdmin());

        $this->get(route('eventos.papelera'))->assertOk();
        $this->patch(route('eventos.archivar', $evento->id))->assertSessionHas('success');
        $this->patch(route('eventos.desarchivar', $evento->id))->assertSessionHas('success');
        $this->delete(route('eventos.destroy', $evento->id), ['confirmacion' => 'ELIMINAR'])->assertSessionHas('success');
        $this->post(route('eventos.restore', $evento->id))->assertSessionHas('success');
    }

    public function test_la_pagina_de_eliminados_solo_lista_eliminados_y_avisa_de_lo_que_falta(): void
    {
        $activo = $this->evento(['titulo' => 'Activo']);
        $archivado = $this->evento(['titulo' => 'Archivado', 'estado_id' => 5]);
        $intacto = $this->evento(['titulo' => 'Eliminado completo']);
        $viejo = $this->evento(['titulo' => 'Eliminado con la versión anterior']);

        // La versión anterior borraba archivos, desvinculaba conferencistas y eliminaba el contenido.
        foreach ($this->ficheros($viejo) as $ruta) {
            Storage::disk('public')->delete($ruta);
        }
        $viejo->conferencistas()->detach();
        $viejo->contenidoTematico->delete();
        $viejo->delete();
        $intacto->delete();

        $this->actingAs($this->superAdmin())->get(route('eventos.papelera'))
            ->assertInertia(function ($pagina) use ($intacto, $viejo, $activo, $archivado) {
                $pagina->component('Eventos/Eliminados');
                $eventos = collect($pagina->toArray()['props']['eventos'])->keyBy('id');
                $this->assertEqualsCanonicalizing([$intacto->id, $viejo->id], $eventos->keys()->all());
                $this->assertNotContains($activo->id, $eventos->keys()->all());
                $this->assertNotContains($archivado->id, $eventos->keys()->all());
                $this->assertSame([], $eventos[$intacto->id]['faltantes']);
                $this->assertEqualsCanonicalizing(
                    ['imagen', 'imagen móvil', 'folleto', 'folleto adicional', 'conferencistas', 'contenido temático'],
                    $eventos[$viejo->id]['faltantes']
                );
            });
    }

    public function test_solo_el_super_admin_restaura_y_dos_veces_no_duplica_el_registro(): void
    {
        $evento = $this->evento();
        $evento->delete();

        $this->actingAs($this->admin())->post(route('eventos.restore', $evento->id))->assertForbidden();
        $this->assertNotNull(Evento::withTrashed()->find($evento->id)->deleted_at);

        $this->actingAs($this->superAdmin())->post(route('eventos.restore', $evento->id))->assertSessionHas('success');
        $this->post(route('eventos.restore', $evento->id))->assertSessionHas('error');

        $this->assertNull(Evento::find($evento->id)->deleted_at);
        $this->assertSame(1, $this->movimientos('restauracion')->count());
    }

    public function test_restaurar_un_evento_que_no_existe_no_deja_rastro(): void
    {
        $this->actingAs($this->superAdmin())->post(route('eventos.restore', 99999))->assertNotFound();
        $this->assertSame(0, Movimiento::count());
    }

    public function test_el_ciclo_archivar_recuperar_eliminar_restaurar_no_destruye_nada(): void
    {
        $evento = $this->evento();
        $antes = (array) DB::table('eventos')->where('id', $evento->id)->first();
        $conferencistas = DB::table('evento_conferencista')->where('evento_id', $evento->id)->orderBy('id')->get()->map(fn ($f) => (array) $f)->all();
        $contenido = ContenidoTematico::find($evento->contenido_tematico_id)->only(['modulos', 'alcance']);
        $archivos = collect($this->ficheros($evento))->mapWithKeys(fn ($r) => [$r => md5(Storage::disk('public')->get($r))])->all();

        $this->actingAs($this->superAdmin());
        $this->patch(route('eventos.archivar', $evento->id));
        $this->patch(route('eventos.desarchivar', $evento->id));
        $this->delete(route('eventos.destroy', $evento->id), ['confirmacion' => 'ELIMINAR']);
        $this->post(route('eventos.restore', $evento->id));

        $despues = (array) DB::table('eventos')->where('id', $evento->id)->first();
        foreach (['updated_at', 'update_by'] as $campo) {
            unset($antes[$campo], $despues[$campo]);
        }
        $this->assertSame($antes, $despues, 'La fila del evento queda igual (incluido deleted_at y estado)');
        $this->assertSame($conferencistas, DB::table('evento_conferencista')->where('evento_id', $evento->id)->orderBy('id')->get()->map(fn ($f) => (array) $f)->all());
        $this->assertEquals($contenido, ContenidoTematico::find($evento->contenido_tematico_id)->only(['modulos', 'alcance']));
        foreach ($archivos as $ruta => $huella) {
            $this->assertSame($huella, md5(Storage::disk('public')->get($ruta)), $ruta);
        }
        $this->assertSame(['archivo', 'desarchivo', 'eliminacion', 'restauracion'], Movimiento::where('modulo', 'eventos')->orderBy('id')->pluck('tipo')->all());
    }

    public function test_si_la_auditoria_falla_eliminar_y_restaurar_no_cambian_nada(): void
    {
        $evento = $this->evento();
        DB::unprepared("CREATE TRIGGER falla_mov BEFORE INSERT ON movimientos BEGIN SELECT RAISE(ABORT, 'fallo simulado'); END");

        $this->actingAs($this->superAdmin())->delete(route('eventos.destroy', $evento->id), ['confirmacion' => 'ELIMINAR'])->assertSessionHas('error');
        $this->assertNull($evento->fresh()->deleted_at);

        DB::unprepared('DROP TRIGGER falla_mov');
        $evento->delete();
        DB::unprepared("CREATE TRIGGER falla_mov BEFORE INSERT ON movimientos BEGIN SELECT RAISE(ABORT, 'fallo simulado'); END");

        try {
            $this->post(route('eventos.restore', $evento->id));
        } catch (\Throwable) {
            // La excepción llega al cliente como error del servidor; lo que importa es lo que quedó guardado.
        }
        $this->assertNotNull(Evento::withTrashed()->find($evento->id)->deleted_at);
    }

    public function test_si_la_auditoria_falla_al_crear_no_quedan_ni_registros_ni_archivos(): void
    {
        DB::unprepared("CREATE TRIGGER falla_mov BEFORE INSERT ON movimientos BEGIN SELECT RAISE(ABORT, 'fallo simulado'); END");

        $this->actingAs($this->admin())->post(route('eventos.store'), $this->formulario(null, [
            'titulo' => 'No debe existir',
            'imagen_relacionada' => UploadedFile::fake()->image('portada.jpg'),
            'url_folleto' => $this->folleto(),
        ]))->assertSessionHasErrors('general');

        $this->assertSame(0, Evento::count());
        $this->assertSame(0, ContenidoTematico::count());
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_si_la_auditoria_falla_al_editar_se_borran_solo_los_archivos_nuevos(): void
    {
        $evento = $this->evento();
        $previos = Storage::disk('public')->allFiles();
        DB::unprepared("CREATE TRIGGER falla_mov BEFORE INSERT ON movimientos BEGIN SELECT RAISE(ABORT, 'fallo simulado'); END");

        $this->actingAs($this->admin())->put(route('eventos.update', $evento->id), $this->formulario($evento, [
            'titulo' => 'No debe quedar',
            'imagen_relacionada' => UploadedFile::fake()->image('nueva.jpg'),
            'url_folleto' => $this->folleto(),
        ]))->assertSessionHasErrors('general');

        $this->assertEqualsCanonicalizing($previos, Storage::disk('public')->allFiles());
        $this->assertSame($evento->titulo, $evento->fresh()->titulo);
        $this->assertSame($evento->imagen_relacionada, $evento->fresh()->imagen_relacionada);
    }

    public function test_duplicar_con_fallo_no_borra_los_archivos_del_evento_original(): void
    {
        $origen = $this->evento();
        $previos = Storage::disk('public')->allFiles();
        DB::unprepared("CREATE TRIGGER falla_mov BEFORE INSERT ON movimientos BEGIN SELECT RAISE(ABORT, 'fallo simulado'); END");

        $this->actingAs($this->admin())->post(route('eventos.store'), $this->formulario($origen, [
            'id_origen_duplicado' => $origen->id,
            'titulo' => 'Copia que falla',
            'url_folleto' => $this->folleto(),
        ]))->assertSessionHasErrors('general');

        $this->assertEqualsCanonicalizing($previos, Storage::disk('public')->allFiles());
        foreach ($this->ficheros($origen) as $ruta) {
            Storage::disk('public')->assertExists($ruta);
        }
    }
}
