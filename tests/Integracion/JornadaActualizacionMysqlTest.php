<?php

namespace Tests\Integracion;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Pruebas de la migración de JOR_ACTUALIZACION: la columna del precio por streaming y el valor
 * nuevo del enum de tipo_evento.
 *
 * Necesitan MySQL/MariaDB local (ENUM y SHOW CREATE TABLE no existen en SQLite). Solo se ejecutan
 * si se indica una base local desechable, y solo este archivo:
 *
 *   TEST_MYSQL_DATABASE=appfyc2025_jornadas_test php artisan test tests/Integracion/JornadaActualizacionMysqlTest.php
 *
 * No alteran datos existentes: todo ocurre sobre tablas propias que se eliminan al terminar.
 */
class JornadaActualizacionMysqlTest extends TestCase
{
    /** Conexión propia, para no tocar la que use el resto de la suite. */
    private const CONEXION = 'mysql_jornadas_test';

    private array $tablasCreadas = [];

    /** Los tipos que ya existían y que la ampliación no puede perder. */
    private const TIPOS_PREVIOS = ['SEMINARIO', 'JORNADA', 'MODULO', 'SEM_DUPLA', 'JOR_DUPLA', 'PUB_HABLANDO'];

    protected function setUp(): void
    {
        parent::setUp();

        $base = (string) getenv('TEST_MYSQL_DATABASE');
        $config = config('database.connections.mysql');

        // Misma guarda que las demás pruebas de esta carpeta: solo una base local y desechable, nunca
        // una de verdad ni un host remoto.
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
        foreach ($this->tablasCreadas as $tabla) {
            DB::statement("DROP TABLE IF EXISTS `{$tabla}`");
        }

        $this->tablasCreadas = [];

        parent::tearDown();
    }

    public function test_anade_la_columna_de_streaming_y_el_tipo_nuevo(): void
    {
        $tabla = $this->crearTablaEventos();
        $this->migracion($tabla)->up();

        $this->assertTrue(
            $this->tieneColumna($tabla, 'precio_jornada_streaming'),
            'debe crearse la columna del precio por streaming'
        );
        $this->assertContains('JOR_ACTUALIZACION', $this->valoresDelEnum($tabla));
    }

    public function test_conserva_todos_los_tipos_anteriores(): void
    {
        // El resguardo de los eventos históricos: ampliar el enum no puede dejar fuera un valor en uso,
        // porque los eventos que lo tengan dejarían de poder guardarse.
        $tabla = $this->crearTablaEventos();
        $this->migracion($tabla)->up();

        $valores = $this->valoresDelEnum($tabla);

        foreach (self::TIPOS_PREVIOS as $tipo) {
            $this->assertContains($tipo, $valores, "el tipo {$tipo} no puede perderse al ampliar el enum");
        }
    }

    public function test_un_evento_historico_sigue_guardandose_despues_de_la_ampliacion(): void
    {
        $tabla = $this->crearTablaEventos();
        DB::table($tabla)->insert(['tipo_evento' => 'SEM_DUPLA', 'precio_jornada_virtual' => '1350000.00']);

        $this->migracion($tabla)->up();

        $fila = DB::table($tabla)->first();
        $this->assertSame('SEM_DUPLA', $fila->tipo_evento, 'el tipo del evento histórico debe seguir intacto');
        $this->assertSame('1350000.00', $fila->precio_jornada_virtual, 'su importe debe seguir intacto');
        $this->assertSame('0.00', $fila->precio_jornada_streaming, 'y la columna nueva nace en 0, que no se publica');
    }

    public function test_es_reejecutable_y_no_duplica_nada(): void
    {
        $tabla = $this->crearTablaEventos();
        $migracion = $this->migracion($tabla);

        $migracion->up();
        $migracion->up();

        $valores = $this->valoresDelEnum($tabla);
        $this->assertSame(1, count(array_keys($valores, 'JOR_ACTUALIZACION', true)), 'el tipo no puede quedar repetido');
        $this->assertTrue($this->tieneColumna($tabla, 'precio_jornada_streaming'));
    }

    public function test_down_no_revierte_si_hay_importes_de_streaming(): void
    {
        $tabla = $this->crearTablaEventos();
        $migracion = $this->migracion($tabla);
        $migracion->up();

        DB::table($tabla)->insert(['tipo_evento' => 'JORNADA', 'precio_jornada_streaming' => '1350000.00']);

        $this->expectException(\RuntimeException::class);
        $migracion->down();
    }

    public function test_down_no_revierte_si_hay_eventos_del_tipo_nuevo_en_la_papelera(): void
    {
        $tabla = $this->crearTablaEventos();
        $migracion = $this->migracion($tabla);
        $migracion->up();

        DB::table($tabla)->insert([
            'tipo_evento' => 'JOR_ACTUALIZACION',
            'deleted_at' => now(),
        ]);

        $this->expectException(\RuntimeException::class);
        $migracion->down();
    }

    public function test_down_revierte_cuando_no_hay_nada_que_perder(): void
    {
        $tabla = $this->crearTablaEventos();
        $migracion = $this->migracion($tabla);
        $migracion->up();
        $migracion->down();

        $this->assertFalse($this->tieneColumna($tabla, 'precio_jornada_streaming'));
        $this->assertNotContains('JOR_ACTUALIZACION', $this->valoresDelEnum($tabla));

        foreach (self::TIPOS_PREVIOS as $tipo) {
            $this->assertContains($tipo, $this->valoresDelEnum($tabla), "revertir tampoco puede perder {$tipo}");
        }
    }

    public function test_la_ampliacion_es_aditiva_y_no_quita_ninguna_columna(): void
    {
        // De esta propiedad depende que el orden de despliegue correcto siga siéndolo: la migración puede
        // correr con el código viejo todavía en línea porque solo añade. Si alguien la cambia y empieza a
        // quitar o vaciar, el orden deja de ser seguro y conviene enterarse aquí y no en el servidor.
        $tabla = $this->crearTablaEventos();
        $antes = $this->columnas($tabla);

        $this->migracion($tabla)->up();

        $despues = $this->columnas($tabla);

        foreach ($antes as $columna => $tipo) {
            $this->assertArrayHasKey($columna, $despues, "la columna {$columna} no puede desaparecer");
            $this->assertSame($tipo, $despues[$columna], "el tipo de {$columna} no puede cambiar, salvo el enum que se amplía");
        }

        $this->assertSame(
            ['precio_jornada_streaming'],
            array_values(array_diff(array_keys($despues), array_keys($antes))),
            'la migración solo debe añadir esa columna'
        );
    }

    public function test_el_codigo_de_la_migracion_no_contiene_sentencias_destructivas(): void
    {
        // Resguardo para el futuro: lo de arriba comprueba esta migración tal como está hoy; esto avisa si
        // mañana alguien le añade algo que borre, aunque las demás pruebas siguieran en verde.
        $codigo = file_get_contents(
            database_path('migrations/2026_12_29_100000_add_jor_actualizacion_to_eventos_table.php')
        );

        $arriba = substr($codigo, strpos($codigo, 'public function up('), strpos($codigo, 'public function down(') - strpos($codigo, 'public function up('));

        foreach (['DROP TABLE', 'TRUNCATE', 'DELETE FROM', 'dropColumn', 'dropIfExists'] as $peligrosa) {
            $this->assertStringNotContainsStringIgnoringCase(
                $peligrosa,
                $arriba,
                "up() no puede contener {$peligrosa}: dejaría de ser aditiva y de poder correr antes que el código"
            );
        }
    }

    private function columnas(string $tabla): array
    {
        $columnas = [];

        foreach (DB::select("SHOW COLUMNS FROM `{$tabla}`") as $fila) {
            $columnas[$fila->Field] = $fila->Field === 'tipo_evento' ? 'enum' : $fila->Type;
        }

        return $columnas;
    }

    private function crearTablaEventos(): string
    {
        $tabla = 'tmp_prueba_jornadas_'.Str::lower(Str::random(8));
        $this->tablasCreadas[] = $tabla;

        $tipos = "'".implode("','", self::TIPOS_PREVIOS)."'";

        DB::statement("CREATE TABLE `{$tabla}` (
            `id` bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `precio_jornada` decimal(10,2) NULL DEFAULT 0.00,
            `precio_jornada_virtual` decimal(10,2) NULL DEFAULT 0.00,
            `tipo_evento` enum({$tipos}) NOT NULL DEFAULT 'SEMINARIO',
            `deleted_at` timestamp NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        return $tabla;
    }

    private function migracion(string $tabla): object
    {
        $migracion = require database_path('migrations/2026_12_29_100000_add_jor_actualizacion_to_eventos_table.php');
        $migracion->tabla = $tabla;

        return $migracion;
    }

    private function tieneColumna(string $tabla, string $columna): bool
    {
        return Schema::hasColumn($tabla, $columna);
    }

    private function valoresDelEnum(string $tabla): array
    {
        $fila = DB::selectOne("SHOW COLUMNS FROM `{$tabla}` LIKE 'tipo_evento'");

        preg_match_all("/'((?:[^']|'')*)'/", $fila->Type, $coincidencias);

        return array_map(fn ($v) => str_replace("''", "'", $v), $coincidencias[1]);
    }
}
