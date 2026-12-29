<?php

namespace Tests\Integracion;

use App\Models\Evento;
use App\Models\PerfilConferencista;
use App\Models\Usuario;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Pruebas de la migración de SEM_DUPLA y de la validación de la URL de inscripción.
 *
 * Necesitan MySQL/MariaDB local (ENUM y SHOW CREATE TABLE no existen en SQLite). Solo se
 * ejecutan si se indica una base local desechable, y solo este archivo:
 *
 *   TEST_MYSQL_DATABASE=appfyc2025_eventos_test php artisan test tests/Integracion/SemDuplaMysqlTest.php
 *
 * No ejecutar la carpeta tests/Integracion completa contra una base con datos: otras pruebas de
 * esa carpeta migran y eliminan tablas.
 *
 * No alteran datos existentes: la migración se prueba sobre tablas propias que se eliminan al
 * terminar, y las peticiones HTTP se ejecutan dentro de una transacción que se revierte.
 */
class SemDuplaMysqlTest extends TestCase
{
    private const CONEXION = 'mysql_pruebas';

    private array $tablasCreadas = [];

    private bool $enTransaccion = false;

    private ?int $conferencistaId = null;

    protected function setUp(): void
    {
        parent::setUp();

        $base = (string) getenv('TEST_MYSQL_DATABASE');
        $config = config('database.connections.mysql');

        if ($base === '' || ! preg_match('/_(dev|test|testing)$/', $base)
            || ! in_array($config['host'] ?? '', ['127.0.0.1', 'localhost'], true)) {
            $this->markTestSkipped('Indica TEST_MYSQL_DATABASE con una base local *_dev o *_test para ejecutar estas pruebas.');
        }

        config([
            'database.connections.'.self::CONEXION => [...$config, 'database' => $base],
            'database.default' => self::CONEXION,
        ]);
        DB::purge(self::CONEXION);
    }

    protected function tearDown(): void
    {
        if ($this->enTransaccion) {
            DB::rollBack();
        }

        foreach ($this->tablasCreadas as $tabla) {
            DB::statement("DROP TABLE IF EXISTS `{$tabla}`");
        }

        parent::tearDown();
    }

    // ── Migración: ampliación del ENUM ───────────────────────────────

    public static function definicionesDeColumna(): array
    {
        return [
            'NOT NULL con valor por defecto' => ["ENUM('SEMINARIO','JORNADA') NOT NULL DEFAULT 'JORNADA'"],
            'nullable con DEFAULT NULL' => ["ENUM('SEMINARIO','JORNADA') NULL DEFAULT NULL"],
            'NOT NULL sin valor por defecto' => ["ENUM('SEMINARIO','JORNADA') NOT NULL"],
            'collation distinta de la tabla y comentario' => [
                "ENUM('SEMINARIO','JORNADA') CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT 'SEMINARIO' COMMENT 'tipo del evento'",
            ],
        ];
    }

    #[DataProvider('definicionesDeColumna')]
    public function test_la_ampliacion_conserva_la_definicion_de_la_columna(string $definicion): void
    {
        $tabla = $this->crearTablaEventos($definicion);
        DB::table($tabla)->insert([
            ['tipo_evento' => 'SEMINARIO', 'precio_seminario' => 500000],
            ['tipo_evento' => 'JORNADA', 'precio_seminario' => null],
        ]);
        $antes = $this->atributos($tabla);
        $filasAntes = DB::table($tabla)->orderBy('id')->get()->toArray();

        $this->migracion($tabla)->up();

        $this->assertSame(['SEMINARIO', 'JORNADA', 'SEM_DUPLA'], $this->valoresEnum($tabla));
        $this->assertEquals($antes, $this->atributos($tabla), 'Nulabilidad, valor por defecto, collation o comentario cambiaron.');
        $this->assertTrue(Schema::hasColumns($tabla, ['precio_seminario_virtual', 'precio_seminario_streaming']));

        $filas = DB::table($tabla)->orderBy('id')->get();
        foreach ($filasAntes as $i => $fila) {
            $this->assertSame($fila->tipo_evento, $filas[$i]->tipo_evento);
            $this->assertSame($fila->precio_seminario, $filas[$i]->precio_seminario);
            $this->assertSame('0.00', $filas[$i]->precio_seminario_virtual);
            $this->assertSame('0.00', $filas[$i]->precio_seminario_streaming);
        }
    }

    public function test_la_ampliacion_es_reejecutable_y_no_duplica_el_valor(): void
    {
        $tabla = $this->crearTablaEventos("ENUM('SEMINARIO','JORNADA') NOT NULL DEFAULT 'JORNADA'");
        $migracion = $this->migracion($tabla);

        $migracion->up();
        $this->assertNull($migracion->planAmpliacion()['sentencia']);
        $migracion->up();

        $this->assertSame(['SEMINARIO', 'JORNADA', 'SEM_DUPLA'], $this->valoresEnum($tabla));
    }

    public function test_el_plan_de_solo_lectura_muestra_la_sentencia_sin_ejecutarla(): void
    {
        $tabla = $this->crearTablaEventos("ENUM('SEMINARIO','JORNADA') CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL DEFAULT NULL COMMENT 'c'");

        $plan = $this->migracion($tabla)->planAmpliacion();

        $this->assertStringContainsString("enum('SEMINARIO','JORNADA','SEM_DUPLA')", $plan['sentencia']);
        $this->assertStringContainsString('utf8mb4_bin', $plan['sentencia']);
        $this->assertStringContainsString("COMMENT 'c'", $plan['sentencia']);
        $this->assertSame(['SEMINARIO', 'JORNADA'], $this->valoresEnum($tabla), 'El plan no debe modificar la tabla.');
    }

    // ── Migración: down() ────────────────────────────────────────────

    public function test_down_no_elimina_columnas_con_importes_aunque_no_haya_eventos_sem_dupla(): void
    {
        $tabla = $this->crearTablaEventos("ENUM('SEMINARIO','JORNADA') NOT NULL DEFAULT 'JORNADA'");
        $migracion = $this->migracion($tabla);
        $migracion->up();
        DB::table($tabla)->insert(['tipo_evento' => 'SEMINARIO', 'precio_seminario_streaming' => 300000]);

        try {
            $migracion->down();
            $this->fail('down() debía negarse a revertir.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('importe en precio_seminario_streaming', $e->getMessage());
        }

        $this->assertTrue(Schema::hasColumns($tabla, ['precio_seminario_virtual', 'precio_seminario_streaming']));
        $this->assertSame('300000.00', DB::table($tabla)->value('precio_seminario_streaming'));
        $this->assertContains('SEM_DUPLA', $this->valoresEnum($tabla));
    }

    public function test_down_no_revierte_si_hay_eventos_sem_dupla_en_la_papelera(): void
    {
        $tabla = $this->crearTablaEventos("ENUM('SEMINARIO','JORNADA') NOT NULL DEFAULT 'JORNADA'");
        $migracion = $this->migracion($tabla);
        $migracion->up();
        DB::table($tabla)->insert(['tipo_evento' => 'SEM_DUPLA', 'deleted_at' => now()]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('tipo_evento = SEM_DUPLA');

        $migracion->down();
    }

    public function test_down_revierte_sin_perder_datos_y_conserva_la_definicion(): void
    {
        $tabla = $this->crearTablaEventos("ENUM('SEMINARIO','JORNADA') CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL DEFAULT NULL COMMENT 'c'");
        $migracion = $this->migracion($tabla);
        $antes = $this->atributos($tabla);
        $migracion->up();
        DB::table($tabla)->insert([
            ['tipo_evento' => 'SEMINARIO', 'precio_seminario' => 500000, 'precio_seminario_virtual' => 0, 'precio_seminario_streaming' => null],
        ]);

        $migracion->down();

        $this->assertSame(['SEMINARIO', 'JORNADA'], $this->valoresEnum($tabla));
        $this->assertEquals($antes, $this->atributos($tabla));
        $this->assertFalse(Schema::hasColumn($tabla, 'precio_seminario_virtual'));
        $this->assertFalse(Schema::hasColumn($tabla, 'precio_seminario_streaming'));
        $this->assertSame('500000.00', DB::table($tabla)->value('precio_seminario'));
    }

    // ── Validación de la URL de inscripción ──────────────────────────

    public function test_editar_borrando_la_url_de_inscripcion_da_error_de_validacion(): void
    {
        $this->iniciarTransaccionHttp();
        $evento = $this->crearEventoPorHttp('SEMINARIO', ['precio_seminario' => 500000, 'modalidad' => 'Presencial', 'ubicacion' => 'Bogotá']);

        $respuesta = $this->editarPorHttp($evento, 'SEMINARIO', [
            'precio_seminario' => 500000, 'modalidad' => 'Presencial', 'ubicacion' => 'Bogotá',
            'url_formulario_inscripcion' => '',
        ]);

        $respuesta->assertRedirect('/admin/eventos/data');
        $respuesta->assertSessionHasErrors(['url_formulario_inscripcion' => 'Ingresa la URL del formulario de inscripción.']);
        $respuesta->assertSessionDoesntHaveErrors('general');
        $this->assertSame('https://example.com/inscripcion-prueba', $evento->fresh()->url_formulario_inscripcion);
    }

    public function test_editar_con_url_de_inscripcion_invalida_da_error_de_validacion(): void
    {
        $this->iniciarTransaccionHttp();
        $evento = $this->crearEventoPorHttp('JORNADA', ['precio_jornada' => 200000]);

        $this->editarPorHttp($evento, 'JORNADA', ['precio_jornada' => 200000, 'url_formulario_inscripcion' => 'no-es-una-url'])
            ->assertSessionHasErrors(['url_formulario_inscripcion' => 'La URL del formulario de inscripción no es válida.']);
    }

    public static function tiposExistentes(): array
    {
        return [
            'SEMINARIO' => ['SEMINARIO', ['precio_seminario' => 500000, 'modalidad' => 'Presencial', 'ubicacion' => 'Bogotá']],
            'JORNADA' => ['JORNADA', ['precio_jornada' => 200000]],
            'MODULO' => ['MODULO', ['precio_modulo' => 480000, 'modalidad' => 'Virtual']],
            'CNG_DUPLA' => ['CNG_DUPLA', ['precio_cng' => 900000, 'precio_cng_virtual' => 600000, 'modalidad' => 'Híbrido']],
            'MOD_DUPLA' => ['MOD_DUPLA', ['precio_modulo' => 300000, 'precio_modulo_virtual' => 250000]],
            'SEM_DUPLA' => ['SEM_DUPLA', [
                'precio_seminario_presencial' => 350000, 'precio_seminario_streaming' => 250000,
                'modalidad' => 'Híbrido', 'ubicacion' => 'Sede de prueba',
            ]],
            'JOR_MOD' => ['JOR_MOD', ['precio_jornada' => 400000, 'precio_modulo' => 450000, 'modalidad' => 'Híbrido']],
            'JOR_DUPLA' => ['JOR_DUPLA', [
                'precio_jornada_presencial' => 310000, 'precio_jornada_virtual' => 210000,
                'modalidad' => 'Híbrido', 'ubicacion' => 'Sede de prueba',
            ]],
        ];
    }

    #[DataProvider('tiposExistentes')]
    public function test_crear_y_editar_cada_tipo_sigue_funcionando(string $tipo, array $precios): void
    {
        $this->iniciarTransaccionHttp();

        $evento = $this->crearEventoPorHttp($tipo, $precios);
        $this->assertSame($tipo, $evento->tipo_evento);
        foreach ($precios as $campo => $valor) {
            if (str_starts_with($campo, 'precio_')) {
                $this->assertEquals($valor, (float) $evento->{$campo}, "{$campo} al crear");
            }
        }

        $editados = array_map(fn ($v) => is_int($v) ? $v + 1000 : $v, $precios);
        $this->editarPorHttp($evento, $tipo, [...$editados, 'url_formulario_inscripcion' => 'https://example.com/inscripcion-editada'])
            ->assertSessionHasNoErrors();

        $evento->refresh();
        $this->assertSame('https://example.com/inscripcion-editada', $evento->url_formulario_inscripcion);
        foreach ($editados as $campo => $valor) {
            if (str_starts_with($campo, 'precio_')) {
                $this->assertEquals($valor, (float) $evento->{$campo}, "{$campo} al editar");
            }
        }
    }

    // ── SEM_DUPLA: asistencia presencial y por streaming ─────────────

    public function test_sem_dupla_guarda_modalidad_hibrida_sede_y_ambas_tarifas(): void
    {
        $this->iniciarTransaccionHttp();

        $evento = $this->crearEventoPorHttp('SEM_DUPLA', [
            'precio_seminario_presencial' => 120000, 'precio_seminario_streaming' => 80000,
            'modalidad' => 'Híbrido', 'ubicacion' => 'Bogotá, sede de prueba',
        ]);

        $this->assertSame('Híbrido', $evento->modalidad);
        $this->assertSame('Bogotá, sede de prueba', $evento->ubicacion);
        $this->assertSame('120000.00', (string) $evento->precio_seminario_presencial);
        $this->assertSame('80000.00', (string) $evento->precio_seminario_streaming);
        $this->assertSame('0.00', (string) DB::table('eventos')->where('id', $evento->id)->value('precio_seminario_virtual'),
            'la columna virtual heredada no se usa para SEM_DUPLA');
    }

    public static function semDuplaInvalidos(): array
    {
        return [
            'modalidad Virtual' => [['modalidad' => 'Virtual'], 'modalidad', 'El seminario dupla (presencial y streaming) debe tener modalidad Híbrido.'],
            'modalidad Presencial' => [['modalidad' => 'Presencial'], 'modalidad', 'El seminario dupla (presencial y streaming) debe tener modalidad Híbrido.'],
            'sin sede' => [['ubicacion' => ''], 'ubicacion', 'Ingresa la sede de la asistencia presencial.'],
            'sin tarifa presencial' => [['precio_seminario_presencial' => ''], 'precio_seminario_presencial', 'Ingresa el precio del seminario (presencial).'],
            'tarifa presencial en 0' => [['precio_seminario_presencial' => 0], 'precio_seminario_presencial', 'El precio del seminario (presencial) debe ser mayor que 0.'],
            'sin tarifa streaming' => [['precio_seminario_streaming' => ''], 'precio_seminario_streaming', 'Ingresa el precio del seminario (streaming).'],
        ];
    }

    #[DataProvider('semDuplaInvalidos')]
    public function test_sem_dupla_rechaza_datos_invalidos(array $cambios, string $campo, string $mensaje): void
    {
        $this->iniciarTransaccionHttp();
        $antes = Evento::withTrashed()->count();

        $validos = [
            'precio_seminario_presencial' => 120000, 'precio_seminario_streaming' => 80000,
            'modalidad' => 'Híbrido', 'ubicacion' => 'Sede de prueba',
        ];
        $datos = $this->datosEvento('SEM_DUPLA', [...$validos, ...$cambios]);
        $datos['url_folleto'] = UploadedFile::fake()->create('folleto.pdf', 10, 'application/pdf');

        $this->from('/admin/eventos/data')->post(route('eventos.store'), $datos)
            ->assertSessionHasErrors([$campo => $mensaje]);

        $this->assertSame($antes, Evento::withTrashed()->count());
    }

    public function test_los_demas_tipos_no_exigen_sede_ni_modalidad_hibrida(): void
    {
        $this->iniciarTransaccionHttp();

        $evento = $this->crearEventoPorHttp('CNG_DUPLA', [
            'precio_cng' => 900000, 'precio_cng_virtual' => 600000, 'modalidad' => 'Presencial', 'ubicacion' => 'O 100% Virtual',
        ]);
        $this->assertSame('Presencial', $evento->modalidad);

        $jornada = $this->crearEventoPorHttp('JORNADA', ['precio_jornada' => 200000, 'modalidad' => 'Virtual', 'ubicacion' => null]);
        $this->assertNull($jornada->ubicacion);
    }

    // ── Migración: tarifa presencial ─────────────────────────────────

    public function test_migracion_presencial_anade_la_columna_sin_tocar_la_tarifa_virtual(): void
    {
        $tabla = $this->crearTablaEventos("ENUM('SEMINARIO','SEM_DUPLA') NOT NULL DEFAULT 'SEMINARIO'");
        DB::statement("ALTER TABLE `{$tabla}` ADD `precio_seminario_virtual` decimal(10,2) NULL DEFAULT 0, ADD `precio_seminario_streaming` decimal(10,2) NULL DEFAULT 0");
        DB::table($tabla)->insert([
            ['tipo_evento' => 'SEM_DUPLA', 'precio_seminario' => null, 'precio_seminario_virtual' => 120000, 'precio_seminario_streaming' => 80000],
            ['tipo_evento' => 'SEMINARIO', 'precio_seminario' => 500000, 'precio_seminario_virtual' => 0, 'precio_seminario_streaming' => 0],
        ]);
        $antes = DB::table($tabla)->orderBy('id')->get(['id', 'precio_seminario', 'precio_seminario_virtual', 'precio_seminario_streaming'])->toArray();

        $migracion = $this->migracionPresencial($tabla);
        $migracion->up();
        $migracion->up();

        $columnas = array_column(DB::select("SHOW COLUMNS FROM `{$tabla}`"), 'Field');
        $this->assertSame('precio_seminario_presencial', $columnas[array_search('precio_seminario', $columnas) + 1]);
        $this->assertEquals($antes, DB::table($tabla)->orderBy('id')->get(['id', 'precio_seminario', 'precio_seminario_virtual', 'precio_seminario_streaming'])->toArray());
        $this->assertSame(['0.00', '0.00'], DB::table($tabla)->orderBy('id')->pluck('precio_seminario_presencial')->all(),
            'no se copia la tarifa virtual a presencial');
    }

    public function test_migracion_presencial_down_no_elimina_importes(): void
    {
        $tabla = $this->crearTablaEventos("ENUM('SEMINARIO','SEM_DUPLA') NOT NULL DEFAULT 'SEMINARIO'");
        $migracion = $this->migracionPresencial($tabla);
        $migracion->up();
        DB::table($tabla)->insert(['tipo_evento' => 'SEM_DUPLA', 'precio_seminario_presencial' => 120000, 'deleted_at' => now()]);

        try {
            $migracion->down();
            $this->fail('down() debía negarse a revertir.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('importe en precio_seminario_presencial', $e->getMessage());
        }
        $this->assertTrue(Schema::hasColumn($tabla, 'precio_seminario_presencial'));

        DB::table($tabla)->update(['precio_seminario_presencial' => 0]);
        $migracion->down();
        $this->assertFalse(Schema::hasColumn($tabla, 'precio_seminario_presencial'));
    }

    // ── JOR_DUPLA: jornada presencial y virtual ──────────────────────

    public function test_jor_dupla_guarda_modalidad_hibrida_sede_y_ambas_tarifas_sin_tocar_otros_precios(): void
    {
        $this->iniciarTransaccionHttp();

        $evento = $this->crearEventoPorHttp('JOR_DUPLA', [
            'precio_jornada_presencial' => 755000, 'precio_jornada_virtual' => 638000,
            'modalidad' => 'Híbrido', 'ubicacion' => 'Bogotá, sede de prueba',
        ]);

        $this->assertSame('JOR_DUPLA', $evento->tipo_evento);
        $this->assertSame('Híbrido', $evento->modalidad);
        $this->assertSame('Bogotá, sede de prueba', $evento->ubicacion);
        $this->assertSame('755000.00', (string) $evento->precio_jornada_presencial);
        $this->assertSame('638000.00', (string) $evento->precio_jornada_virtual);
        $this->assertSame('0.00', (string) $evento->precio_jornada, 'precio_jornada (jornada completa) no se usa');
        $this->assertSame('0.00', (string) $evento->precio_modulo, 'precio_modulo no se usa');

        $this->editarPorHttp($evento, 'JOR_DUPLA', [
            'precio_jornada_presencial' => 760000, 'precio_jornada_virtual' => 640000,
            'modalidad' => 'Híbrido', 'ubicacion' => 'Bogotá, sede editada',
        ])->assertSessionHasNoErrors();

        $evento->refresh();
        $this->assertSame('760000.00', (string) $evento->precio_jornada_presencial);
        $this->assertSame('640000.00', (string) $evento->precio_jornada_virtual);
        $this->assertSame('Bogotá, sede editada', $evento->ubicacion);
    }

    public static function jorDuplaInvalidos(): array
    {
        $modalidad = 'La jornada dupla (presencial y virtual) debe tener modalidad Híbrido.';

        return [
            'modalidad Virtual' => [['modalidad' => 'Virtual'], 'modalidad', $modalidad],
            'modalidad Presencial' => [['modalidad' => 'Presencial'], 'modalidad', $modalidad],
            'sin sede' => [['ubicacion' => ''], 'ubicacion', 'Ingresa la sede de la asistencia presencial.'],
            'sin tarifa presencial' => [['precio_jornada_presencial' => ''], 'precio_jornada_presencial', 'Ingresa el precio de la jornada (presencial).'],
            'tarifa presencial en 0' => [['precio_jornada_presencial' => 0], 'precio_jornada_presencial', 'El precio de la jornada (presencial) debe ser mayor que 0.'],
            'tarifa virtual negativa' => [['precio_jornada_virtual' => -1], 'precio_jornada_virtual', 'El precio de la jornada (virtual) debe ser mayor que 0.'],
            'tarifa virtual no numérica' => [['precio_jornada_virtual' => 'abc'], 'precio_jornada_virtual', null],
        ];
    }

    #[DataProvider('jorDuplaInvalidos')]
    public function test_jor_dupla_rechaza_datos_invalidos(array $cambios, string $campo, ?string $mensaje): void
    {
        $this->iniciarTransaccionHttp();
        $antes = Evento::withTrashed()->count();

        $validos = [
            'precio_jornada_presencial' => 755000, 'precio_jornada_virtual' => 638000,
            'modalidad' => 'Híbrido', 'ubicacion' => 'Sede de prueba',
        ];
        $datos = $this->datosEvento('JOR_DUPLA', [...$validos, ...$cambios]);
        $datos['url_folleto'] = UploadedFile::fake()->create('folleto.pdf', 10, 'application/pdf');

        $respuesta = $this->from('/admin/eventos/data')->post(route('eventos.store'), $datos);
        $mensaje === null
            ? $respuesta->assertSessionHasErrors($campo)
            : $respuesta->assertSessionHasErrors([$campo => $mensaje]);

        $this->assertSame($antes, Evento::withTrashed()->count());
    }

    public function test_jornada_y_jor_mod_no_exigen_sede_ni_tarifas_de_jornada_dupla(): void
    {
        $this->iniciarTransaccionHttp();

        $jornada = $this->crearEventoPorHttp('JORNADA', ['precio_jornada' => 200000, 'modalidad' => 'Virtual']);
        $this->assertSame('200000.00', (string) $jornada->precio_jornada);
        $this->assertSame('0.00', (string) $jornada->precio_jornada_presencial);

        $jorMod = $this->crearEventoPorHttp('JOR_MOD', ['precio_jornada' => 638000, 'precio_modulo' => 755000, 'modalidad' => 'Híbrido']);
        $this->assertNull($jorMod->ubicacion);
        $this->assertSame('638000.00', (string) $jorMod->precio_jornada);
        $this->assertSame('755000.00', (string) $jorMod->precio_modulo);
        $this->assertSame('0.00', (string) $jorMod->precio_jornada_virtual);
    }

    // ── MODULO: tarifa única ─────────────────────────────────────────

    public function test_modulo_guarda_una_sola_tarifa_con_la_modalidad_elegida(): void
    {
        $this->iniciarTransaccionHttp();

        foreach (['Virtual', 'Presencial', 'Híbrido'] as $modalidad) {
            $evento = $this->crearEventoPorHttp('MODULO', ['precio_modulo' => 480000, 'modalidad' => $modalidad]);

            $this->assertSame('MODULO', $evento->tipo_evento);
            $this->assertSame($modalidad, $evento->modalidad, 'la modalidad se elige libremente');
            $this->assertSame('480000.00', (string) $evento->precio_modulo);
            $this->assertNull($evento->ubicacion, 'no exige sede');
        }

        $this->editarPorHttp($evento, 'MODULO', ['precio_modulo' => 481000, 'modalidad' => 'Virtual'])->assertSessionHasNoErrors();
        $evento->refresh();
        $this->assertSame('481000.00', (string) $evento->precio_modulo, 'al editar recupera y guarda su precio');
        $this->assertSame('Virtual', $evento->modalidad);
    }

    public function test_modulo_deja_en_cero_las_demas_tarifas_aunque_lleguen_con_importe(): void
    {
        $this->iniciarTransaccionHttp();

        $evento = $this->crearEventoPorHttp('MODULO', [
            'precio_modulo' => 480000, 'precio_jornada' => 990000, 'precio_modulo_virtual' => 120000, 'precio_jornada_virtual' => 1,
        ]);

        $this->assertSame('480000.00', (string) $evento->precio_modulo);
        foreach (['precio_jornada', 'precio_modulo_virtual', 'precio_jornada_virtual', 'precio_seminario', 'precio_cng'] as $campo) {
            $this->assertSame('0.00', (string) $evento->{$campo}, "{$campo} no se publica en un módulo");
        }
    }

    public function test_pasar_de_jor_mod_a_modulo_retira_la_tarifa_de_jornada_y_conserva_lo_demas(): void
    {
        $this->iniciarTransaccionHttp();

        $evento = $this->crearEventoPorHttp('JOR_MOD', [
            'precio_jornada' => 638000, 'precio_modulo' => 455000, 'modalidad' => 'Virtual',
            'modo_evento' => 'Jornada virtual de prueba',
        ]);
        $antes = $evento->only(['slug', 'titulo', 'modalidad', 'fecha_hora_inicio', 'fecha_hora_fin', 'url_formulario_inscripcion', 'url_folleto', 'estado_id']);

        // El formulario envía la tarifa de jornada que tenía cargada; el servidor la retira igualmente.
        $this->editarPorHttp($evento, 'MODULO', [
            'precio_jornada' => 638000, 'precio_modulo' => 455000, 'modalidad' => 'Virtual',
            'modo_evento' => 'Jornada virtual de prueba', 'titulo' => $evento->titulo,
        ])->assertSessionHasNoErrors();

        $evento->refresh();
        $this->assertSame('MODULO', $evento->tipo_evento);
        $this->assertSame('455000.00', (string) $evento->precio_modulo);
        $this->assertSame('0.00', (string) $evento->precio_jornada);
        $this->assertSame($antes, $evento->only(array_keys($antes)), 'slug, título, modalidad, fechas, folleto y formulario externo se conservan');
    }

    public static function moduloInvalidos(): array
    {
        return [
            'sin tarifa' => [['precio_modulo' => ''], 'Ingresa el precio del módulo.'],
            'tarifa en 0' => [['precio_modulo' => 0], 'El precio del módulo debe ser mayor que 0.'],
            'tarifa negativa' => [['precio_modulo' => -5], 'El precio del módulo debe ser mayor que 0.'],
        ];
    }

    #[DataProvider('moduloInvalidos')]
    public function test_modulo_exige_su_tarifa(array $cambios, string $mensaje): void
    {
        $this->iniciarTransaccionHttp();
        $antes = Evento::withTrashed()->count();

        $datos = $this->datosEvento('MODULO', ['precio_jornada' => 400000, ...$cambios]);
        $datos['url_folleto'] = UploadedFile::fake()->create('folleto.pdf', 10, 'application/pdf');

        $this->from('/admin/eventos/data')->post(route('eventos.store'), $datos)
            ->assertSessionHasErrors(['precio_modulo' => $mensaje]);
        $this->assertSame($antes, Evento::withTrashed()->count());
    }

    public function test_jor_mod_mod_dupla_y_jornada_conservan_sus_tarifas(): void
    {
        $this->iniciarTransaccionHttp();

        $jorMod = $this->crearEventoPorHttp('JOR_MOD', ['precio_jornada' => 638000, 'precio_modulo' => 455000, 'modalidad' => 'Virtual']);
        $this->assertSame('638000.00', (string) $jorMod->precio_jornada);
        $this->assertSame('455000.00', (string) $jorMod->precio_modulo);

        $modDupla = $this->crearEventoPorHttp('MOD_DUPLA', ['precio_modulo' => 300000, 'precio_modulo_virtual' => 250000]);
        $this->assertSame('300000.00', (string) $modDupla->precio_modulo);
        $this->assertSame('250000.00', (string) $modDupla->precio_modulo_virtual);

        $jornada = $this->crearEventoPorHttp('JORNADA', ['precio_jornada' => 200000, 'precio_modulo' => 0]);
        $this->assertSame('200000.00', (string) $jornada->precio_jornada);
    }

    // ── Migración: JOR_DUPLA ─────────────────────────────────────────

    public function test_migracion_jor_dupla_amplia_el_enum_conservando_la_definicion_y_los_datos(): void
    {
        $tabla = $this->crearTablaEventos("ENUM('JORNADA','JOR_MOD','SEM_DUPLA') CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT 'JORNADA' COMMENT 'tipo'");
        DB::statement("ALTER TABLE `{$tabla}` ADD `precio_jornada` decimal(10,2) NULL AFTER `precio_seminario`, ADD `precio_modulo` decimal(10,2) NULL");
        DB::table($tabla)->insert([
            ['tipo_evento' => 'JOR_MOD', 'precio_jornada' => 638000, 'precio_modulo' => 755000],
            ['tipo_evento' => 'JORNADA', 'precio_jornada' => 200000, 'precio_modulo' => null],
        ]);
        $antes = $this->atributos($tabla);
        $filas = DB::table($tabla)->orderBy('id')->get(['id', 'tipo_evento', 'precio_jornada', 'precio_modulo'])->toArray();

        $migracion = $this->migracionJorDupla($tabla);
        $migracion->up();
        $migracion->up();

        $this->assertSame(['JORNADA', 'JOR_MOD', 'SEM_DUPLA', 'JOR_DUPLA'], $this->valoresEnum($tabla));
        $this->assertEquals($antes, $this->atributos($tabla));
        $columnas = array_column(DB::select("SHOW COLUMNS FROM `{$tabla}`"), 'Field');
        $i = array_search('precio_jornada', $columnas);
        $this->assertSame(['precio_jornada_presencial', 'precio_jornada_virtual'], [$columnas[$i + 1], $columnas[$i + 2]]);
        $this->assertEquals($filas, DB::table($tabla)->orderBy('id')->get(['id', 'tipo_evento', 'precio_jornada', 'precio_modulo'])->toArray(),
            'JOR_MOD y JORNADA conservan sus importes; no se trasladan a las columnas nuevas');
        $this->assertSame(['0.00', '0.00'], DB::table($tabla)->orderBy('id')->pluck('precio_jornada_presencial')->all());
    }

    public function test_migracion_jor_dupla_down_protege_eventos_e_importes(): void
    {
        $tabla = $this->crearTablaEventos("ENUM('JORNADA','JOR_MOD') NOT NULL DEFAULT 'JORNADA'");
        DB::statement("ALTER TABLE `{$tabla}` ADD `precio_jornada` decimal(10,2) NULL AFTER `precio_seminario`");
        $migracion = $this->migracionJorDupla($tabla);
        $migracion->up();

        DB::table($tabla)->insert(['tipo_evento' => 'JORNADA', 'precio_jornada_virtual' => 638000]);
        try {
            $migracion->down();
            $this->fail('down() debía negarse a revertir con importes.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('importe en precio_jornada_virtual', $e->getMessage());
        }

        DB::table($tabla)->update(['precio_jornada_virtual' => 0, 'tipo_evento' => 'JOR_DUPLA', 'deleted_at' => now()]);
        try {
            $migracion->down();
            $this->fail('down() debía negarse a revertir con eventos JOR_DUPLA en la papelera.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('tipo_evento = JOR_DUPLA', $e->getMessage());
        }
        $this->assertContains('JOR_DUPLA', $this->valoresEnum($tabla));
        $this->assertTrue(Schema::hasColumns($tabla, ['precio_jornada_presencial', 'precio_jornada_virtual']));
    }

    // ── PUB_HABLANDO: Públicamente Hablando, sin costo ───────────────

    public function test_publicamente_hablando_se_guarda_sin_tarifas_sede_ni_folleto(): void
    {
        $this->iniciarTransaccionHttp();

        // Aunque el formulario envíe importes u oferta de valor, una edición sin costo se guarda sin ellos.
        $datos = $this->datosEvento('PUB_HABLANDO', [
            'precio_seminario' => 900000, 'precio_jornada' => 638000, 'precio_modulo_virtual' => 1,
            'tiene_oferta_valor' => true, 'oferta_valor' => '20% de descuento',
            'fecha_hora_inicio' => '2026-11-27 08:30:00', 'fecha_hora_fin' => '2026-11-27 09:30:00',
            'imagen_relacionada' => UploadedFile::fake()->image('banner.png', 2000, 960),
            'imagen_movil' => UploadedFile::fake()->image('banner-movil.jpg', 1080, 1408),
        ]);
        $this->from('/admin/eventos/data')->post(route('eventos.store'), $datos)->assertSessionHasNoErrors();

        $evento = Evento::where('titulo', 'PRUEBA INTEGRACION PUB_HABLANDO')->latest('id')->firstOrFail();
        $this->assertSame('PUB_HABLANDO', $evento->tipo_evento);
        $this->assertSame('Virtual', $evento->modalidad);
        $this->assertNull($evento->ubicacion, 'no exige sede física');
        $this->assertNull($evento->url_folleto, 'no exige folleto');
        $this->assertFalse((bool) $evento->tiene_oferta_valor);
        $this->assertNull($evento->oferta_valor);
        foreach (['precio_seminario', 'precio_jornada', 'precio_modulo_virtual', 'precio_cng', 'precio_jornada_presencial'] as $campo) {
            $this->assertSame('0.00', (string) $evento->{$campo}, "{$campo} queda en 0");
        }
        $this->assertStringContainsString('-pub-', $evento->slug);
        Storage::disk('public')->assertExists($evento->imagen_relacionada);
        Storage::disk('public')->assertExists($evento->imagen_movil);

        $movil = $evento->imagen_movil;
        $this->editarPorHttp($evento, 'PUB_HABLANDO', [
            'fecha_hora_inicio' => '2027-01-29 08:30:00', 'fecha_hora_fin' => '2027-01-29 09:30:00', 'precio_cng' => 5,
        ])->assertSessionHasNoErrors();
        $evento->refresh();
        $this->assertSame('2027-01-29 08:30:00', (string) $evento->fecha_hora_inicio);
        $this->assertSame('0.00', (string) $evento->precio_cng);
        $this->assertSame($movil, $evento->imagen_movil, 'al editar sin subir otro, conserva el banner para celular');
    }

    /**
     * Las cuatro tarifas de la jornada de actualización tienen que llegar a la base. Comprobar
     * solo las dos obligatorias dejaría pasar una tarifa que el controlador ignora: el panel la
     * escribe, el formulario la acepta sin avisar y el importe se pierde al guardar.
     */
    public function test_la_jornada_de_actualizacion_guarda_sus_cuatro_tarifas(): void
    {
        $this->iniciarTransaccionHttp();

        $evento = $this->crearEventoPorHttp("JOR_ACTUALIZACION", [
            "fecha_hora_inicio" => "2027-01-21 08:00:00",
            "fecha_hora_fin" => "2027-01-29 17:00:00",
            "modalidad" => "Híbrido",
            "ubicacion" => "Bogotá D.C.",
            "precio_jornada_presencial" => 1590000,
            "precio_jornada_virtual" => 1350000,
            "precio_jornada_streaming" => 1350000,
            "precio_modulo_virtual" => 490000,
        ]);

        $fila = DB::table("eventos")->find($evento->id);

        $this->assertSame("1590000.00", $fila->precio_jornada_presencial, "la tarifa presencial");
        $this->assertSame("1350000.00", $fila->precio_jornada_virtual, "la tarifa virtual completa");
        $this->assertSame("1350000.00", $fila->precio_jornada_streaming, "la tarifa por streaming, que el panel ofrece y hay que poder cobrar");
        $this->assertSame("490000.00", $fila->precio_modulo_virtual, "la tarifa del módulo suelto");
    }

    public function test_los_tipos_de_pago_siguen_exigiendo_folleto(): void
    {
        $this->iniciarTransaccionHttp();
        $antes = Evento::withTrashed()->count();

        $this->from('/admin/eventos/data')
            ->post(route('eventos.store'), $this->datosEvento('SEMINARIO', ['precio_seminario' => 900000]))
            ->assertSessionHasErrors('url_folleto');
        $this->assertSame($antes, Evento::withTrashed()->count());

        $seminario = $this->crearEventoPorHttp('SEMINARIO', ['precio_seminario' => 900000]);
        $this->assertSame('900000.00', (string) $seminario->precio_seminario, 'las tarifas de pago no cambian');
    }

    public function test_migracion_publicamente_hablando_amplia_el_enum_y_anade_el_banner_para_celular(): void
    {
        $tabla = $this->crearTablaEventos("ENUM('JORNADA','JOR_MOD','JOR_DUPLA') CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT 'JORNADA' COMMENT 'tipo'");
        DB::statement("ALTER TABLE `{$tabla}` ADD `imagen_relacionada` varchar(255) NULL AFTER `precio_seminario`, ADD `titulo` varchar(255) NULL");
        DB::table($tabla)->insert([['tipo_evento' => 'JOR_MOD', 'imagen_relacionada' => 'eventos/imagenes/a.png', 'titulo' => 'A']]);
        $antes = $this->atributos($tabla);
        $filas = DB::table($tabla)->get(['id', 'tipo_evento', 'imagen_relacionada', 'titulo'])->toArray();

        $migracion = $this->migracionPublicamenteHablando($tabla);
        $migracion->up();
        $migracion->up();

        $this->assertSame(['JORNADA', 'JOR_MOD', 'JOR_DUPLA', 'PUB_HABLANDO'], $this->valoresEnum($tabla));
        $this->assertEquals($antes, $this->atributos($tabla));
        $columnas = array_column(DB::select("SHOW COLUMNS FROM `{$tabla}`"), 'Field');
        $this->assertSame('imagen_movil', $columnas[array_search('imagen_relacionada', $columnas) + 1]);
        $this->assertEquals($filas, DB::table($tabla)->get(['id', 'tipo_evento', 'imagen_relacionada', 'titulo'])->toArray());
        $this->assertNull(DB::table($tabla)->value('imagen_movil'));
    }

    public function test_migracion_publicamente_hablando_down_protege_ediciones_y_banners(): void
    {
        $tabla = $this->crearTablaEventos("ENUM('JORNADA','JOR_DUPLA') NOT NULL DEFAULT 'JORNADA'");
        DB::statement("ALTER TABLE `{$tabla}` ADD `imagen_relacionada` varchar(255) NULL AFTER `precio_seminario`");
        $migracion = $this->migracionPublicamenteHablando($tabla);
        $migracion->up();

        DB::table($tabla)->insert(['tipo_evento' => 'JORNADA', 'imagen_movil' => 'eventos/imagenes/movil.jpg']);
        try {
            $migracion->down();
            $this->fail('down() debía negarse a revertir con banners para celular guardados.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('archivo en imagen_movil', $e->getMessage());
        }

        DB::table($tabla)->update(['imagen_movil' => null, 'tipo_evento' => 'PUB_HABLANDO', 'deleted_at' => now()]);
        try {
            $migracion->down();
            $this->fail('down() debía negarse a revertir con ediciones en la papelera.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('tipo_evento = PUB_HABLANDO', $e->getMessage());
        }
        $this->assertContains('PUB_HABLANDO', $this->valoresEnum($tabla));
        $this->assertTrue(Schema::hasColumn($tabla, 'imagen_movil'));

        DB::table($tabla)->delete();
        $migracion->down();
        $this->assertSame(['JORNADA', 'JOR_DUPLA'], $this->valoresEnum($tabla));
        $this->assertFalse(Schema::hasColumn($tabla, 'imagen_movil'));
    }

    // ── Utilidades ───────────────────────────────────────────────────

    private function migracionPublicamenteHablando(string $tabla): object
    {
        $migracion = require database_path('migrations/2026_11_25_100000_add_publicamente_hablando_to_eventos_table.php');
        $migracion->tabla = $tabla;

        return $migracion;
    }

    private function migracionJorDupla(string $tabla): object
    {
        $migracion = require database_path('migrations/2026_10_23_100000_add_jor_dupla_to_eventos_table.php');
        $migracion->tabla = $tabla;

        return $migracion;
    }

    private function migracionPresencial(string $tabla): object
    {
        $migracion = require database_path('migrations/2026_09_29_150000_add_precio_seminario_presencial_to_eventos_table.php');
        $migracion->tabla = $tabla;

        return $migracion;
    }

    private function crearTablaEventos(string $definicionTipo): string
    {
        $tabla = 'tmp_prueba_semdupla_'.Str::lower(Str::random(8));
        $this->tablasCreadas[] = $tabla;

        DB::statement("CREATE TABLE `{$tabla}` (
            `id` bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `precio_seminario` decimal(10,2) NULL,
            `tipo_evento` {$definicionTipo},
            `deleted_at` timestamp NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        return $tabla;
    }

    private function migracion(string $tabla): object
    {
        $migracion = require database_path('migrations/2026_09_28_120000_add_sem_dupla_to_eventos_table.php');
        $migracion->tabla = $tabla;

        return $migracion;
    }

    private function valoresEnum(string $tabla): array
    {
        $tipo = DB::table('information_schema.columns')
            ->where('table_schema', DB::getDatabaseName())->where('table_name', $tabla)->where('column_name', 'tipo_evento')
            ->value('column_type');
        preg_match_all("/'((?:[^']|'')*)'/", $tipo, $valores);

        return $valores[1];
    }

    private function atributos(string $tabla): array
    {
        return (array) DB::table('information_schema.columns')
            ->where('table_schema', DB::getDatabaseName())->where('table_name', $tabla)->where('column_name', 'tipo_evento')
            ->first(['IS_NULLABLE', 'COLUMN_DEFAULT', 'CHARACTER_SET_NAME', 'COLLATION_NAME', 'COLUMN_COMMENT']);
    }

    private function iniciarTransaccionHttp(): void
    {
        // routes/web.php carga los archivos con require_once: a partir de la segunda aplicación
        // creada en el mismo proceso de pruebas las rutas de eventos ya no se registran.
        if (! Route::has('eventos.store')) {
            Route::middleware('web')->group(base_path('routes/web/Eventos/evento.php'));
            Route::getRoutes()->refreshNameLookups();
        }

        Storage::fake('public');
        DB::beginTransaction();
        $this->enTransaccion = true;

        $admin = Usuario::whereHas('perfilOrganizador.rol', fn ($q) => $q->where('slug', 'super-admin'))->first();
        if ($admin === null) {
            $this->markTestSkipped('La base no tiene un usuario super-admin para las pruebas HTTP.');
        }
        $this->actingAs($admin);
    }

    private function datosEvento(string $tipo, array $cambios): array
    {
        $this->conferencistaId ??= PerfilConferencista::create([
            'primer_nombre' => 'PRUEBA', 'primer_apellido' => 'INTEGRACION', 'telefono' => '0000000000',
            'correo' => 'prueba.integracion.'.Str::random(6).'@appfyc2025.test', 'areas_encargadas' => [1], 'url_hv' => 'prueba',
        ])->id;

        $precios = array_fill_keys(['precio_jornada', 'precio_jornada_presencial', 'precio_jornada_virtual', 'precio_seminario', 'precio_seminario_presencial', 'precio_seminario_streaming',
            'precio_modulo', 'precio_modulo_virtual', 'precio_cng', 'precio_cng_virtual', 'precio_curso_intensivo_hibrido',
            'precio_curso_intensivo_virtual', 'precio_diplomado_hibrido', 'precio_diplomado_virtual'], 0);

        return [
            ...$precios,
            'area_formacion_id' => DB::table('areas_formacion')->value('id'),
            'organizador_id' => auth()->id(),
            'tipo_evento' => $tipo,
            'titulo' => "PRUEBA INTEGRACION {$tipo}",
            'subtitulo' => null,
            'modo_evento' => 'Seminario de actualización',
            'fecha_hora_inicio' => '2026-11-10 08:00:00',
            'fecha_hora_fin' => '2026-11-10 17:00:00',
            'modalidad' => 'Virtual',
            'ubicacion' => null,
            'tiene_oferta_valor' => false,
            'color_hex_secundario' => '#4F46E5',
            'texto_dinamico' => null,
            'url_formulario_inscripcion' => 'https://example.com/inscripcion-prueba',
            'conferencistas' => [$this->conferencistaId],
            'contenido_tematico' => [['tema' => 'Tema de prueba', 'subtemas' => ['Subtema']]],
            ...$cambios,
        ];
    }

    private function crearEventoPorHttp(string $tipo, array $precios): Evento
    {
        $datos = $this->datosEvento($tipo, $precios);
        $datos['url_folleto'] = UploadedFile::fake()->create('folleto.pdf', 10, 'application/pdf');

        $this->from('/admin/eventos/data')->post(route('eventos.store'), $datos)->assertSessionHasNoErrors();

        return Evento::where('titulo', "PRUEBA INTEGRACION {$tipo}")->latest('id')->firstOrFail();
    }

    private function editarPorHttp(Evento $evento, string $tipo, array $cambios)
    {
        return $this->from('/admin/eventos/data')
            ->put(route('eventos.update', $evento->id), $this->datosEvento($tipo, $cambios));
    }
}
