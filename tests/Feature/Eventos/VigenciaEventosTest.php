<?php

namespace Tests\Feature\Eventos;

use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Inertia;
use PHPUnit\Framework\Attributes\DataProvider;

/** Portada y ficha pública según las fechas (hora de Colombia). */
class VigenciaEventosTest extends EventosTestCase
{
    private function enPortada(): array
    {
        $ids = [];
        $this->get('/')->assertOk()->assertInertia(function (Inertia $p) use (&$ids) {
            $ids = collect($p->toArray()['props']['eventosHero'])->pluck('id')->all();
        });

        return $ids;
    }

    private function ficha(string $slug): array
    {
        $props = [];
        $this->get("/evento/{$slug}")->assertOk()->assertInertia(function (Inertia $p) use (&$props) {
            $props = $p->toArray()['props'];
        });

        return $props;
    }

    public function test_la_portada_muestra_futuros_vigentes_y_los_que_terminan_hoy(): void
    {
        $futuro = $this->evento();
        $vigente = $this->evento(['fecha_hora_inicio' => '2026-12-04 08:00:00', 'fecha_hora_fin' => '2026-12-06 13:00:00']);
        $terminoHoy = $this->evento(['fecha_hora_inicio' => '2026-12-05 07:00:00', 'fecha_hora_fin' => '2026-12-05 09:00:00']);
        $ayer = $this->evento(['fecha_hora_inicio' => '2026-12-03 08:00:00', 'fecha_hora_fin' => '2026-12-04 23:59:59']);

        $ids = $this->enPortada();

        $this->assertEqualsCanonicalizing([$futuro->id, $vigente->id, $terminoHoy->id], $ids);
        $this->assertNotContains($ayer->id, $ids);
    }

    public function test_un_evento_sale_de_la_portada_justo_al_comenzar_el_dia_siguiente_en_colombia(): void
    {
        $evento = $this->evento(['fecha_hora_inicio' => '2026-12-04 08:00:00', 'fecha_hora_fin' => '2026-12-04 13:00:00']);

        // 23:59:59 del día en que termina, en Colombia (ya es día 5 en UTC).
        Carbon::setTestNow(Carbon::parse('2026-12-05 04:59:59', 'UTC'));
        $this->assertSame([$evento->id], $this->enPortada());

        Carbon::setTestNow(Carbon::parse('2026-12-05 05:00:00', 'UTC'));
        $this->assertSame([], $this->enPortada());
    }

    public function test_el_cambio_de_diciembre_a_enero(): void
    {
        $evento = $this->evento(['fecha_hora_inicio' => '2026-12-30 08:00:00', 'fecha_hora_fin' => '2027-01-02 13:00:00']);

        Carbon::setTestNow(Carbon::parse('2027-01-01 00:00:00', 'America/Bogota'));
        $this->assertSame([$evento->id], $this->enPortada());
        $this->assertFalse($this->ficha($evento->slug)['vigencia']['finalizado']);

        Carbon::setTestNow(Carbon::parse('2027-01-03 00:00:00', 'America/Bogota'));
        $this->assertSame([], $this->enPortada());
    }

    public function test_filtrar_la_portada_no_modifica_los_registros(): void
    {
        $evento = $this->evento(['fecha_hora_inicio' => '2026-11-01 08:00:00', 'fecha_hora_fin' => '2026-11-01 13:00:00']);
        $antes = $evento->getAttributes();

        $this->enPortada();
        $this->ficha($evento->slug);

        $this->assertSame($antes, $evento->fresh()->getAttributes());
        $this->assertSame(0, \App\Models\Movimiento::count());
    }

    public function test_los_estados_distintos_de_activo_siguen_fuera_de_la_portada(): void
    {
        $this->evento(['estado_id' => 2]);
        $this->evento(['estado_id' => 5]);

        $this->assertSame([], $this->enPortada());
    }

    public static function instantes(): array
    {
        return [
            'un segundo antes del fin' => ['2026-12-05 09:59:59', false],
            'la hora exacta del fin' => ['2026-12-05 10:00:00', true],
            'después del fin' => ['2026-12-05 10:00:01', true],
        ];
    }

    #[DataProvider('instantes')]
    public function test_la_ficha_se_declara_finalizada_desde_la_hora_exacta(string $ahora, bool $finalizado): void
    {
        $evento = $this->evento(['fecha_hora_inicio' => '2026-12-05 07:00:00', 'fecha_hora_fin' => '2026-12-05 10:00:00']);
        Carbon::setTestNow(Carbon::parse($ahora, 'America/Bogota'));

        $this->assertSame($finalizado, $this->ficha($evento->slug)['vigencia']['finalizado']);
    }

    public function test_la_ficha_finalizada_conserva_el_contenido_y_no_entrega_el_enlace_de_inscripcion(): void
    {
        $evento = $this->evento(['fecha_hora_inicio' => '2026-12-01 08:00:00', 'fecha_hora_fin' => '2026-12-02 13:00:00']);

        $props = $this->ficha($evento->slug);

        $this->assertFalse($props['vigencia']['inscripcion_visible']);
        $this->assertNull($props['evento']['url_formulario_inscripcion']);
        $this->assertSame($evento->url_folleto, $props['evento']['url_folleto']);
        $this->assertSame($evento->imagen_relacionada, $props['evento']['imagen_relacionada']);
        $this->assertCount(1, $props['evento']['conferencistas']);
        $this->assertSame('Tema uno', $props['evento']['contenido_tematico']['modulos'][0]['tema']);
        $this->assertSame('https://inscripcion.example.test/registro', $evento->fresh()->url_formulario_inscripcion);
    }

    public function test_la_ficha_vigente_mantiene_la_inscripcion(): void
    {
        $props = $this->ficha($this->evento()->slug);

        $this->assertSame(['finalizado' => false, 'archivado' => false, 'inscripcion_visible' => true], $props['vigencia']);
        $this->assertSame('https://inscripcion.example.test/registro', $props['evento']['url_formulario_inscripcion']);
    }

    public function test_la_ficha_archivada_sigue_publica_sin_inscripcion(): void
    {
        $props = $this->ficha($this->evento(['estado_id' => 5])->slug);

        $this->assertSame(['finalizado' => false, 'archivado' => true, 'inscripcion_visible' => false], $props['vigencia']);
        $this->assertNull($props['evento']['url_formulario_inscripcion']);
    }
}
