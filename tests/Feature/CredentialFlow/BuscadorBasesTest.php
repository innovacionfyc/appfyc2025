<?php

namespace Tests\Feature\CredentialFlow;

use App\Models\CredentialFlow\EventoCertificacion;
use App\Models\CredentialFlow\Lote;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Buscador de «Bases de participantes»: filtra en el servidor TODAS las bases visibles (no solo la página), sin distinguir mayúsculas ni acentos, por número,
 * nombre, descripción, evento, fecha, plantilla y evento de certificación; conserva el filtro de estado, el orden y la paginación; no escribe nada.
 * Datos 100 % ficticios.
 */
class BuscadorBasesTest extends CredentialFlowTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate', ['--path' => [
            'database/migrations/2026_10_06_100000_cf_eventos_table.php',
            'database/migrations/2026_10_06_100100_add_evento_id_to_cf_lotes_table.php',
        ], '--force' => true])->assertExitCode(0);
        $this->plantillaComun = $this->crearPlantilla(['nombre' => 'Plantilla común']);
    }

    private $plantillaComun;

    private function base(string $nombre, array $comunes = [], array $extra = []): Lote
    {
        return Lote::create(['plantilla_id' => $extra['plantilla_id'] ?? $this->plantillaComun->id, 'nombre' => $nombre, 'descripcion' => $extra['descripcion'] ?? null,
            'datos_comunes' => $comunes + ['evento' => 'EVENTO FICTICIO', 'fecha' => '1 de enero de 2026', 'intensidad_horaria' => '8 horas']]
            + array_intersect_key($extra, array_flip(['evento_id', 'estado_operativo'])));
    }

    private function buscar(array $query = [], $usuario = null): TestResponse
    {
        return $this->actingAs($usuario ?? $this->admin())->get(route('credential-flow.lotes.index', $query));
    }

    /** @return list<int> ids de la página */
    private function ids(TestResponse $r): array
    {
        return array_column($r->viewData('page')['props']['lotes']['data'], 'id');
    }

    public function test_busca_por_nombre_descripcion_evento_fecha_plantilla_y_evento_de_certificacion(): void
    {
        $plantilla = $this->crearPlantilla(['nombre' => 'Plantilla Diplomado Ficticio']);
        $evento = EventoCertificacion::create(['nombre' => 'Congreso Ficticio de Tesorería', 'nombre_normalizado' => 'CONGRESO FICTICIO DE TESORERIA']);
        $a = $this->base('Grupo mañana', ['evento' => 'SEMINARIO FICTICIO DE CARTERA', 'fecha' => '29 y 30 de octubre de 2026']);
        $b = $this->base('Base B', [], ['descripcion' => 'Lista enviada por la secretaría académica']);
        $c = $this->base('Base C', [], ['plantilla_id' => $plantilla->id]);
        $d = $this->base('Base D', [], ['evento_id' => $evento->id]);
        $this->base('Otra base sin relación');

        $this->assertSame([$a->id], $this->ids($this->buscar(['q' => 'cartera'])));
        $this->assertSame([$a->id], $this->ids($this->buscar(['q' => 'mañana'])));
        $this->assertSame([$a->id], $this->ids($this->buscar(['q' => 'octubre'])));
        $this->assertSame([$b->id], $this->ids($this->buscar(['q' => 'secretaria'])));
        $this->assertSame([$c->id], $this->ids($this->buscar(['q' => 'diplomado'])));
        $this->assertSame([$d->id], $this->ids($this->buscar(['q' => 'tesoreria'])));
    }

    public function test_ignora_mayusculas_y_acentos_y_exige_todas_las_palabras(): void
    {
        $a = $this->base('Gestión de Cartera — Bogotá');
        $this->base('Gestión documental');

        foreach (['gestion cartera', 'GESTIÓN CARTERA', 'bogota', 'Bogotá', '  cartera   gestión '] as $q) {
            $this->assertSame([$a->id], $this->ids($this->buscar(['q' => $q])), "Búsqueda «{$q}»");
        }
        $this->assertCount(2, $this->ids($this->buscar(['q' => 'gestion'])));
    }

    public function test_busca_por_numero_de_base_sin_confundirlo_con_un_ano(): void
    {
        $bases = [];
        for ($i = 1; $i <= 12; $i++) {
            $bases[$i] = $this->base("Base número {$i}", ['fecha' => '15 de marzo de 2026']);
        }
        $objetivo = $bases[12];

        $this->assertSame([$objetivo->id], $this->ids($this->buscar(['q' => '#'.$objetivo->id])));
        $this->assertContains($objetivo->id, $this->ids($this->buscar(['q' => (string) $objetivo->id])));
        // Un número como palabra completa: «20» no coincide con «2026».
        $this->assertSame([], $this->ids($this->buscar(['q' => '20'])));
        $this->assertCount(12, $this->buscar(['q' => '2026'])->viewData('page')['props']['lotes']['data']);
    }

    public function test_busca_en_todas_las_bases_no_solo_en_la_pagina_visible_y_conserva_el_orden(): void
    {
        $vieja = $this->base('Base histórica del contador');
        DB::table('cf_lotes')->where('id', $vieja->id)->update(['created_at' => now()->subYear()]);
        for ($i = 1; $i <= 20; $i++) {
            $this->base("Relleno {$i}");
        }

        $sin = $this->buscar();
        $this->assertNotContains($vieja->id, $this->ids($sin), 'Sin búsqueda, la base vieja está en otra página');

        $con = $this->buscar(['q' => 'contador']);
        $this->assertSame([$vieja->id], $this->ids($con));
        $this->assertSame(1, $con->viewData('page')['props']['lotes']['total']);
    }

    public function test_la_paginacion_conserva_la_busqueda_en_la_url(): void
    {
        for ($i = 1; $i <= 20; $i++) {
            $this->base("Jornada ficticia {$i}");
        }
        $this->base('Otra cosa');

        $p1 = $this->buscar(['q' => 'jornada'])->viewData('page')['props'];
        $this->assertSame(20, $p1['lotes']['total']);
        $this->assertCount(15, $p1['lotes']['data']);
        $this->assertStringContainsString('q=jornada', (string) $p1['lotes']['next_page_url']);
        $this->assertSame('jornada', $p1['filtros']['q']);

        $p2 = $this->buscar(['q' => 'jornada', 'page' => 2])->viewData('page')['props'];
        $this->assertCount(5, $p2['lotes']['data']);
        // Mismo orden que el listado normal (más recientes primero), sin repetir ni perder ninguna.
        $orden = Lote::query()->where('nombre', 'like', 'Jornada%')->latest()->orderByDesc('id')->pluck('id')->all();
        $this->assertSame($orden, [...$this->ids($this->buscar(['q' => 'jornada'])), ...array_column($p2['lotes']['data'], 'id')]);
    }

    public function test_respeta_el_filtro_de_estado_y_cuenta_las_coincidencias_de_cada_pestana(): void
    {
        $activa = $this->base('Taller ficticio activo');
        $archivada = $this->base('Taller ficticio viejo', [], ['estado_operativo' => Lote::ARCHIVADA]);
        $this->base('Otra activa');

        $r = $this->buscar(['q' => 'taller'])->viewData('page')['props'];
        $this->assertSame([$activa->id], array_column($r['lotes']['data'], 'id'));
        $this->assertSame(1, $r['estados']['activa']);
        $this->assertSame(1, $r['estados']['archivada']);

        $this->assertSame([$archivada->id], $this->ids($this->buscar(['q' => 'taller', 'estado' => Lote::ARCHIVADA])));
        // Sin búsqueda, las pestañas cuentan todas las bases como siempre.
        $this->assertSame(2, $this->buscar()->viewData('page')['props']['estados']['activa']);
    }

    public function test_sin_coincidencias_devuelve_vacio_con_la_busqueda_y_la_pantalla_lo_dice(): void
    {
        $this->base('Base ficticia');

        $this->buscar(['q' => 'zzz inexistente'])->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('CredentialFlow/Lotes/Index')
            ->where('lotes.total', 0)
            ->where('filtros.q', 'zzz inexistente'));
        // Una búsqueda vacía o solo de espacios es el listado normal.
        $this->assertSame(1, $this->buscar(['q' => '   '])->viewData('page')['props']['lotes']['total']);
    }

    public function test_permisos_limites_y_no_escribe_nada(): void
    {
        $this->base('Base ficticia protegida');
        $antes = DB::table('cf_lotes')->orderBy('id')->get()->toArray();

        $this->actingAs($this->comercial())->get(route('credential-flow.lotes.index', ['q' => 'base']))->assertForbidden();
        $this->buscar(['q' => 'base'], $this->superAdmin())->assertOk();
        // Un texto enorme se recorta (no se rechaza ni se convierte en una consulta costosa).
        $largo = $this->buscar(['q' => str_repeat('a', 500)])->assertOk()->viewData('page')['props']['filtros']['q'];
        $this->assertSame(100, mb_strlen($largo));
        // Caracteres comodín de SQL se buscan literalmente.
        $this->assertSame(0, $this->buscar(['q' => '%'])->viewData('page')['props']['lotes']['total']);

        $this->assertEquals($antes, DB::table('cf_lotes')->orderBy('id')->get()->toArray());
    }
}
