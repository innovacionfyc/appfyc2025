<?php

namespace Tests\Integracion;

use App\Models\Evento;
use App\Models\Movimiento;
use App\Models\Usuario;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Eventos (HOME-004) contra MariaDB real, con CONCURRENCIA REAL: procesos PHP independientes con su propia conexión
 * disparan a la vez las acciones del panel sobre el mismo evento. Se comprueba que las acciones se serializan, que la
 * auditoría describe exactamente lo ocurrido y que un fallo no deja nada a medias. Solo con una base local de pruebas:
 *
 *   DB_HOST=127.0.0.1 DB_PORT=3307 DB_USERNAME=root DB_PASSWORD= DB_DATABASE=home004_dev \
 *   TEST_MYSQL_DATABASE=home004_test vendor/bin/pest tests/Integracion/EventosMariaDbConcurrenciaTest.php
 *
 * La base se recrea con las migraciones reales del proyecto (migrate:fresh), igual que el esquema de producción.
 */
class EventosMariaDbConcurrenciaTest extends TestCase
{
    private const CONEXION = 'mysql_pruebas';

    private static bool $esquemaListo = false;

    private string $base = '';

    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = (string) getenv('TEST_MYSQL_DATABASE');
        $config = config('database.connections.mysql');
        if ($this->base === '' || ! preg_match('/_(dev|test|testing)$/', $this->base) || $this->base === ($config['database'] ?? '')
            || ! in_array($config['host'] ?? '', ['127.0.0.1', 'localhost'], true)) {
            $this->markTestSkipped('Indica TEST_MYSQL_DATABASE con una base local *_test distinta de la de desarrollo.');
        }
        config([
            'database.connections.'.self::CONEXION => [...$config, 'database' => $this->base],
            'database.default' => self::CONEXION,
        ]);
        DB::purge(self::CONEXION);
        $this->assertMatchesRegularExpression('/_(dev|test|testing)$/', DB::connection()->getDatabaseName());

        if (! self::$esquemaListo) {
            $this->assertSame(0, Artisan::call('migrate:fresh', ['--force' => true]), Artisan::output());
            $this->assertSame(0, Artisan::call('db:seed', ['--class' => 'Database\\Seeders\\EstadosSeeder', '--force' => true]));
            foreach (['TipoDocumentosSeeder', 'AreaFormacionSeeder', 'EquipoSeeder', 'RolSeeder', 'UsuarioSeeder'] as $seeder) {
                $this->assertSame(0, Artisan::call('db:seed', ['--class' => 'Database\\Seeders\\'.$seeder, '--force' => true]), $seeder);
            }
            self::$esquemaListo = true;
        }

        $this->limpiar();
        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'eventos_mariadb_'.bin2hex(random_bytes(6));
        mkdir($this->dir, 0777, true);
        Storage::fake('public');
        $this->withoutVite();
        $this->registrarRutasSiFaltan();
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

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        if ($this->dir !== '') {
            File::deleteDirectory($this->dir);
        }
        if (DB::getDefaultConnection() === self::CONEXION) {
            foreach (['falla_mov', 'falla_pivote'] as $trigger) {
                DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
            }
            $this->limpiar();
        }
        parent::tearDown();
    }

    private function limpiar(): void
    {
        $this->assertNotSame(config('database.connections.mysql.database'), DB::connection()->getDatabaseName());
        DB::statement('SET FOREIGN_KEY_CHECKS = 0');
        foreach (['movimientos', 'evento_conferencista', 'eventos', 'contenidos_tematicos'] as $tabla) {
            DB::statement("TRUNCATE TABLE `{$tabla}`");
        }
        DB::statement('SET FOREIGN_KEY_CHECKS = 1');
    }

    private function admin(): Usuario
    {
        return Usuario::where('correo_principal', 'erik@fycconsultores.com')->firstOrFail();
    }

    private function superAdmin(): Usuario
    {
        return Usuario::where('correo_principal', 'jhoann@fycconsultores.com')->firstOrFail();
    }

    private function conferencista(): int
    {
        return DB::table('perfil_conferencistas')->value('id') ?? DB::table('perfil_conferencistas')->insertGetId([
            'primer_nombre' => 'Persona', 'primer_apellido' => 'Ponente', 'telefono' => '0000000',
            'correo' => 'ponente@example.test', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function evento(array $extra = []): Evento
    {
        static $n = 0;
        $n++;
        Storage::disk('public')->put("eventos/imagenes/img{$n}.jpg", 'imagen');
        Storage::disk('public')->put("eventos/folletos/folleto{$n}.pdf", 'folleto');
        $contenido = \App\Models\ContenidoTematico::create(['modulos' => [['tema' => 'Tema uno', 'subtemas' => []]]]);
        $inicio = Carbon::now('America/Bogota')->addDays(10)->setTime(8, 0);

        $evento = Evento::create(array_merge([
            'organizador_id' => $this->admin()->id, 'contenido_tematico_id' => $contenido->id, 'estado_id' => 1,
            'area_formacion_id' => DB::table('areas_formacion')->value('id'), 'tipo_evento' => 'SEMINARIO', 'modo_evento' => 'Seminario',
            'titulo' => "Evento concurrente {$n}", 'slug' => sprintf('cc%06d-sem-evento-concurrente-%d', $n, $n), 'modalidad' => 'Virtual',
            'imagen_relacionada' => "eventos/imagenes/img{$n}.jpg", 'url_folleto' => "eventos/folletos/folleto{$n}.pdf",
            'url_formulario_inscripcion' => 'https://inscripcion.example.test/registro',
            'fecha_hora_inicio' => $inicio->format('Y-m-d H:i:s'), 'fecha_hora_fin' => $inicio->copy()->addDay()->setTime(13, 0)->format('Y-m-d H:i:s'),
            'precio_seminario' => 100000, 'tiene_oferta_valor' => false,
        ], $extra));
        $evento->conferencistas()->sync([$this->conferencista() => ['orden' => 0]]);

        return $evento->fresh();
    }

    private function formulario(Evento $e, array $cambios = []): array
    {
        return array_merge([
            'area_formacion_id' => $e->area_formacion_id, 'tipo_evento' => 'SEMINARIO', 'organizador_id' => $e->organizador_id,
            'titulo' => $e->titulo, 'subtitulo' => null, 'modo_evento' => 'Seminario',
            'fecha_hora_inicio' => Carbon::parse($e->fecha_hora_inicio)->format('Y-m-d H:i:s'), 'fecha_hora_fin' => Carbon::parse($e->fecha_hora_fin)->format('Y-m-d H:i:s'),
            'modalidad' => 'Virtual', 'ubicacion' => null, 'precio_seminario' => 100000, 'tiene_oferta_valor' => false,
            'conferencistas' => [$this->conferencista()], 'contenido_tematico' => [['tema' => 'Tema uno', 'subtemas' => ['Subtema']]],
            'url_formulario_inscripcion' => 'https://inscripcion.example.test/registro',
        ], $cambios);
    }

    /**
     * Lanza un proceso PHP por trabajo, todos esperando una señal común, y devuelve la respuesta de cada uno.
     *
     * @param  list<array{usuario: string, metodo: string, uri: string, datos?: array}>  $trabajos
     * @return list<array{status: int, success: ?string, error: ?string, general: ?string}>
     */
    private function enParalelo(array $trabajos): array
    {
        $raiz = var_export(base_path(), true);
        $go = var_export($this->dir.DIRECTORY_SEPARATOR.'go', true);
        $codigo = <<<PHP
        <?php
        require {$raiz}.'/vendor/autoload.php';
        \$app = require {$raiz}.'/bootstrap/app.php';
        \$kernel = \$app->make(Illuminate\\Contracts\\Http\\Kernel::class);
        \$kernel->bootstrap();
        \$trabajo = json_decode(\$argv[1], true);
        \$usuario = App\\Models\\Usuario::where('correo_principal', \$trabajo['usuario'])->firstOrFail();
        while (! file_exists({$go})) { usleep(1000); }
        \$peticion = Illuminate\\Http\\Request::create(\$trabajo['uri'], \$trabajo['metodo'], \$trabajo['datos'] ?? []);
        \$app->instance('request', \$peticion);
        \$app['auth']->guard('web')->setUser(\$usuario);
        \$respuesta = \$kernel->handle(\$peticion);
        \$sesion = \$app['session.store'];
        \$errores = \$sesion->get('errors');
        echo json_encode([
            'status' => \$respuesta->getStatusCode(), 'success' => \$sesion->get('success'), 'error' => \$sesion->get('error'),
            'general' => \$errores ? \$errores->first('general') : null,
        ]);
        PHP;
        $script = $this->dir.DIRECTORY_SEPARATOR.'trabajador.php';
        file_put_contents($script, $codigo);
        $entorno = array_merge(getenv(), [
            'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => $this->base, 'APP_ENV' => 'testing', 'SESSION_DRIVER' => 'array',
            'CACHE_STORE' => 'array', 'FILESYSTEM_DISK' => 'local', 'LOG_CHANNEL' => 'null',
        ]);

        $procesos = [];
        foreach ($trabajos as $trabajo) {
            $p = proc_open([PHP_BINARY, $script, json_encode($trabajo)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $entorno);
            $this->assertIsResource($p);
            $procesos[] = [$p, $pipes];
        }
        usleep(2_500_000);   // todos arrancados y esperando la señal
        file_put_contents($this->dir.DIRECTORY_SEPARATOR.'go', '1');

        $salidas = [];
        foreach ($procesos as [$p, $pipes]) {
            $salida = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($p);
            $json = json_decode((string) $salida, true);
            $this->assertIsArray($json, "El trabajador no devolvió JSON. stdout={$salida} stderr={$err}");
            $salidas[] = $json;
        }
        @unlink($this->dir.DIRECTORY_SEPARATOR.'go');

        return $salidas;
    }

    private function trabajo(string $metodo, string $uri, string $usuario = 'erik@fycconsultores.com', array $datos = []): array
    {
        return compact('usuario', 'metodo', 'uri', 'datos');
    }

    /** Cada movimiento de un campo debe partir de donde terminó el anterior, y el último debe ser el valor guardado. */
    private function assertCadena(int $eventoId, string $campo, mixed $inicial, mixed $final, array $tipos): void
    {
        $esperado = $inicial;
        foreach (Movimiento::where('modulo', 'eventos')->whereIn('tipo', $tipos)->orderBy('id')->get() as $m) {
            if ((int) ($m->metadata['evento_id'] ?? 0) !== $eventoId || ! isset($m->metadata['cambios'][$campo])) {
                continue;
            }
            $this->assertEquals($esperado, $m->metadata['cambios'][$campo]['antes'], "El movimiento #{$m->id} debe partir de lo que dejó el anterior ({$campo})");
            $esperado = $m->metadata['cambios'][$campo]['despues'];
        }
        $this->assertEquals($final, $esperado, "El último movimiento debe coincidir con lo guardado ({$campo})");
    }

    private function movimientos(string $tipo, int $eventoId): int
    {
        return Movimiento::where('modulo', 'eventos')->where('tipo', $tipo)->get()->filter(fn ($m) => ($m->metadata['evento_id'] ?? null) === $eventoId)->count();
    }

    public function test_el_motor_es_mariadb_10_6_con_repeatable_read(): void
    {
        $version = DB::selectOne('select version() as v')->v;
        $this->assertStringContainsString('MariaDB', $version);
        $this->assertStringStartsWith('10.6.', $version);
        $this->assertSame('REPEATABLE-READ', DB::selectOne('select @@tx_isolation as i')->i);
        $this->assertSame('InnoDB', DB::selectOne("select engine as e from information_schema.tables where table_schema = database() and table_name = 'eventos'")->e);
    }

    public function test_dos_archivados_simultaneos_dejan_un_solo_registro(): void
    {
        foreach (range(1, 4) as $_) {
            $e = $this->evento();
            $r = $this->enParalelo([
                $this->trabajo('PATCH', "/admin/eventos/{$e->id}/archivar"),
                $this->trabajo('PATCH', "/admin/eventos/{$e->id}/archivar", 'jhoann@fycconsultores.com'),
            ]);

            $this->assertSame(1, count(array_filter(array_column($r, 'success'))), 'Solo uno logra archivar: '.json_encode($r));
            $this->assertSame(1, count(array_filter(array_column($r, 'error'))), 'El otro recibe que ya estaba archivado');
            $this->assertSame(1, $this->movimientos('archivo', $e->id));
            $this->assertSame(5, (int) $e->fresh()->estado_id);
        }
    }

    public function test_archivar_y_recuperar_a_la_vez_se_serializan_y_la_auditoria_los_cuenta(): void
    {
        foreach (range(1, 4) as $_) {
            $e = $this->evento();
            $this->enParalelo([
                $this->trabajo('PATCH', "/admin/eventos/{$e->id}/archivar"),
                $this->trabajo('PATCH', "/admin/eventos/{$e->id}/desarchivar", 'jhoann@fycconsultores.com'),
            ]);

            $this->assertCadena($e->id, 'estado_id', 1, (int) $e->fresh()->estado_id, ['archivo', 'desarchivo']);
        }
    }

    public function test_dos_ediciones_simultaneas_dejan_una_cadena_coherente_de_valores_anteriores_y_nuevos(): void
    {
        foreach (range(1, 3) as $_) {
            $e = $this->evento();
            $inicial = Carbon::parse($e->fecha_hora_inicio)->format('Y-m-d H:i:s');
            $a = Carbon::parse($e->fecha_hora_inicio)->addDays(3);
            $b = Carbon::parse($e->fecha_hora_inicio)->addDays(5);
            $r = $this->enParalelo([
                $this->trabajo('PUT', "/admin/eventos/{$e->id}/update", 'erik@fycconsultores.com', $this->formulario($e, [
                    'titulo' => 'Edición A', 'fecha_hora_inicio' => $a->format('Y-m-d H:i:s'), 'fecha_hora_fin' => $a->copy()->addDay()->format('Y-m-d H:i:s'),
                ])),
                $this->trabajo('PUT', "/admin/eventos/{$e->id}/update", 'jhoann@fycconsultores.com', $this->formulario($e, [
                    'titulo' => 'Edición B', 'fecha_hora_inicio' => $b->format('Y-m-d H:i:s'), 'fecha_hora_fin' => $b->copy()->addDay()->format('Y-m-d H:i:s'),
                ])),
            ]);

            $this->assertSame([], array_filter(array_column($r, 'general')), 'Ninguna edición debe fallar: '.json_encode($r));
            $final = $e->fresh();
            $this->assertSame(2, $this->movimientos('actualizacion', $e->id));
            $this->assertCadena($e->id, 'fecha_hora_inicio', $inicial, Carbon::parse($final->fecha_hora_inicio)->format('Y-m-d H:i:s'), ['actualizacion']);
            $this->assertCadena($e->id, 'titulo', $e->titulo, $final->titulo, ['actualizacion']);
            $this->assertContains($final->titulo, ['Edición A', 'Edición B']);
        }
    }

    public function test_editar_y_archivar_a_la_vez_conservan_ambos_cambios(): void
    {
        foreach (range(1, 3) as $_) {
            $e = $this->evento();
            $this->enParalelo([
                $this->trabajo('PUT', "/admin/eventos/{$e->id}/update", 'erik@fycconsultores.com', $this->formulario($e, ['titulo' => 'Editado mientras se archiva'])),
                $this->trabajo('PATCH', "/admin/eventos/{$e->id}/archivar", 'jhoann@fycconsultores.com'),
            ]);

            $final = $e->fresh();
            $this->assertSame(5, (int) $final->estado_id, 'Editar no devuelve el estado que tenía al abrir el formulario');
            $this->assertSame('Editado mientras se archiva', $final->titulo);
            $this->assertSame(1, $this->movimientos('actualizacion', $e->id));
            $this->assertSame(1, $this->movimientos('archivo', $e->id));
        }
    }

    public function test_eliminar_y_editar_a_la_vez_no_dejan_una_edicion_sin_registro(): void
    {
        foreach (range(1, 4) as $_) {
            $e = $this->evento();
            $r = $this->enParalelo([
                $this->trabajo('DELETE', "/admin/eventos/{$e->id}", 'jhoann@fycconsultores.com', ['confirmacion' => 'ELIMINAR']),
                $this->trabajo('PUT', "/admin/eventos/{$e->id}/update", 'erik@fycconsultores.com', $this->formulario($e, ['titulo' => 'Edición sobre un eliminado'])),
            ]);

            $this->assertNotNull(Evento::withTrashed()->find($e->id)->deleted_at, 'Queda eliminado');
            $this->assertSame(1, $this->movimientos('eliminacion', $e->id));
            $editadoOk = (bool) $r[1]['success'];
            $this->assertSame($editadoOk ? 1 : 0, $this->movimientos('actualizacion', $e->id), 'Cada edición que se aplicó tiene su movimiento, y las demás no dejan rastro');
            $this->assertSame($editadoOk ? 'Edición sobre un eliminado' : $e->titulo, Evento::withTrashed()->find($e->id)->titulo);
        }
    }

    public function test_dos_eliminaciones_y_dos_restauraciones_simultaneas_dejan_un_solo_registro(): void
    {
        foreach (range(1, 3) as $_) {
            $e = $this->evento();
            $this->enParalelo([
                $this->trabajo('DELETE', "/admin/eventos/{$e->id}", 'jhoann@fycconsultores.com', ['confirmacion' => 'ELIMINAR']),
                $this->trabajo('DELETE', "/admin/eventos/{$e->id}", 'jhoann@fycconsultores.com', ['confirmacion' => 'ELIMINAR']),
            ]);
            $this->assertSame(1, $this->movimientos('eliminacion', $e->id));

            $r = $this->enParalelo([
                $this->trabajo('POST', "/admin/eventos/{$e->id}/restore", 'jhoann@fycconsultores.com'),
                $this->trabajo('POST', "/admin/eventos/{$e->id}/restore", 'jhoann@fycconsultores.com'),
            ]);
            $this->assertSame(1, count(array_filter(array_column($r, 'success'))), json_encode($r));
            $this->assertSame(1, $this->movimientos('restauracion', $e->id));
            $this->assertNull(Evento::find($e->id)->deleted_at);
        }
    }

    public function test_si_falla_el_registro_de_auditoria_nada_queda_a_medias(): void
    {
        $e = $this->evento();
        DB::unprepared("CREATE TRIGGER falla_mov BEFORE INSERT ON movimientos FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fallo simulado'");
        $this->actingAs($this->admin());

        $this->put(route('eventos.update', $e->id), $this->formulario($e, [
            'titulo' => 'No debe quedar', 'contenido_tematico' => [['tema' => 'Tema cambiado', 'subtemas' => ['x']]],
            'imagen_relacionada' => \Illuminate\Http\UploadedFile::fake()->image('nueva.jpg'),
        ]))->assertSessionHasErrors('general');
        $this->patch(route('eventos.archivar', $e->id))->assertSessionHas('error');
        $this->actingAs($this->superAdmin());
        $this->delete(route('eventos.destroy', $e->id), ['confirmacion' => 'ELIMINAR'])->assertSessionHas('error');

        $despues = $e->fresh();
        $this->assertSame($e->titulo, $despues->titulo);
        $this->assertSame(1, (int) $despues->estado_id);
        $this->assertNull($despues->deleted_at);
        $this->assertSame('Tema uno', $despues->contenidoTematico->modulos[0]['tema'], 'El contenido temático tampoco cambia');
        $this->assertSame(collect([$e->imagen_relacionada, $e->url_folleto])->sort()->values()->all(), collect(Storage::disk('public')->allFiles())->sort()->values()->all(), 'Ni archivos nuevos ni pérdidas');
        $this->assertSame(0, Movimiento::count());
    }

    public function test_si_falla_un_paso_posterior_se_revierte_tambien_la_auditoria(): void
    {
        $e = $this->evento();
        $otro = DB::table('perfil_conferencistas')->insertGetId([
            'primer_nombre' => 'Otra', 'primer_apellido' => 'Persona', 'telefono' => '0000001', 'correo' => 'otra@example.test',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::unprepared("CREATE TRIGGER falla_pivote BEFORE INSERT ON evento_conferencista FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fallo simulado'");

        $this->actingAs($this->admin())->put(route('eventos.update', $e->id), $this->formulario($e, [
            'titulo' => 'Cambio que se revierte', 'conferencistas' => [$otro],
            'contenido_tematico' => [['tema' => 'Otro tema', 'subtemas' => ['x']]],
        ]))->assertSessionHasErrors('general');

        $despues = $e->fresh();
        $this->assertSame($e->titulo, $despues->titulo);
        $this->assertSame('Tema uno', $despues->contenidoTematico->modulos[0]['tema']);
        $this->assertSame([$this->conferencista()], $despues->conferencistas()->pluck('perfil_conferencistas.id')->all());
        $this->assertSame(0, Movimiento::count());
    }

    /** Las fechas son DATETIME en hora de Colombia: ni la zona de la conexión ni la del proceso las desplazan. */
    public function test_la_vigencia_en_el_limite_exacto_y_en_el_cambio_de_dia_no_depende_de_ninguna_zona_horaria(): void
    {
        $e = $this->evento(['fecha_hora_inicio' => '2026-12-03 08:00:00', 'fecha_hora_fin' => '2026-12-04 13:30:00']);
        $diciembreEnero = $this->evento(['fecha_hora_inicio' => '2026-12-31 20:00:00', 'fecha_hora_fin' => '2027-01-02 13:00:00']);
        $zonaPhp = date_default_timezone_get();

        // [instante real (UTC), ¿terminó?, ¿en portada?, ¿en portada el de diciembre-enero?]
        $casos = [
            ['2026-12-04 18:29:59', false, true, true],    // 13:29:59 en Bogotá
            ['2026-12-04 18:30:00', true, true, true],     // 13:30:00: finalizado desde esta hora, aún en portada
            ['2026-12-05 04:59:59', true, true, true],     // 23:59:59 del 4 en Bogotá
            ['2026-12-05 05:00:00', true, false, true],    // 00:00:00 del 5 en Bogotá: sale de la portada
            ['2027-01-03 04:59:59', true, false, true],    // 23:59:59 del 2 de enero en Bogotá
            ['2027-01-03 05:00:00', true, false, false],   // 00:00:00 del 3 de enero: sale
        ];
        foreach (['+00:00', '-12:00', '+13:00', 'America/Bogota'] as $zonaConexion) {
            foreach (['UTC', 'Asia/Tokyo', 'Pacific/Auckland'] as $zonaProceso) {
                if ($zonaConexion === 'America/Bogota') {
                    DB::statement("SET time_zone = '-05:00'");
                } else {
                    DB::statement("SET time_zone = '{$zonaConexion}'");
                }
                date_default_timezone_set($zonaProceso);
                foreach ($casos as [$utc, $termino, $portada, $portadaDicEne]) {
                    Carbon::setTestNow(Carbon::parse($utc, 'UTC'));
                    $etiqueta = "{$utc} UTC, conexión {$zonaConexion}, proceso {$zonaProceso}";
                    $this->assertSame($termino, \App\Support\Eventos\VigenciaEvento::haFinalizado($e->fresh()), "terminó: {$etiqueta}");
                    $enPortada = Evento::enPortada()->pluck('id')->all();
                    $this->assertSame($portada, in_array($e->id, $enPortada, true), "portada: {$etiqueta}");
                    $this->assertSame($portadaDicEne, in_array($diciembreEnero->id, $enPortada, true), "diciembre-enero: {$etiqueta}");
                }
            }
        }
        date_default_timezone_set($zonaPhp);
    }

    public function test_la_ficha_publica_cambia_exactamente_a_la_hora_de_fin(): void
    {
        $e = $this->evento(['fecha_hora_inicio' => '2026-12-03 08:00:00', 'fecha_hora_fin' => '2026-12-04 13:30:00']);

        foreach ([['2026-12-04 18:29:59', false], ['2026-12-04 18:30:00', true]] as [$utc, $finalizado]) {
            Carbon::setTestNow(Carbon::parse($utc, 'UTC'));
            $this->get("/evento/{$e->slug}")->assertOk()->assertInertia(
                fn ($pagina) => $pagina->where('vigencia.finalizado', $finalizado)->where('vigencia.inscripcion_visible', ! $finalizado)
                    ->where('evento.url_formulario_inscripcion', $finalizado ? null : 'https://inscripcion.example.test/registro')
            );
        }
    }
}
