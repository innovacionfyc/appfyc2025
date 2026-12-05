<?php

namespace Tests\Feature\Eventos;

use App\Models\Evento;
use App\Support\Eventos\RevisionFechas;
use PHPUnit\Framework\Attributes\DataProvider;

/** Advertencias y bloqueos de fechas, y su aplicación al crear, editar y duplicar. */
class RevisionFechasTest extends EventosTestCase
{
    private function codigos(array $revision): array
    {
        return array_column($revision['advertencias'], 'codigo');
    }

    public static function reglas(): array
    {
        return [
            'evento normal de dos días' => ['2026-12-10 08:00', '2026-12-11 13:00', []],
            'años distintos' => ['2026-12-10 08:00', '2027-02-01 13:00', ['anios_distintos', 'duracion_larga']],
            'diciembre a enero seguidos es legítimo' => ['2026-12-28 08:00', '2027-01-05 13:00', []],
            '31 días calendario se admiten' => ['2027-01-01 08:00', '2027-01-31 13:00', []],
            '32 días calendario se advierten' => ['2027-01-01 08:00', '2027-02-01 13:00', ['duracion_larga']],
            'inicio anterior a la hora actual' => ['2026-12-05 09:59', '2026-12-06 13:00', ['inicio_pasado']],
            'antes de las 6:00' => ['2026-12-10 05:59', '2026-12-10 13:00', ['horario_inusual']],
            'las 6:00 y las 22:00 se admiten' => ['2026-12-10 06:00', '2026-12-10 22:00', []],
            'después de las 22:00' => ['2026-12-10 08:00', '2026-12-10 22:01', ['horario_inusual']],
            'todo el día (00:00 a 00:00)' => ['2026-12-10 00:00', '2026-12-11 00:00', []],
            'inicio igual al fin' => ['2026-12-10 08:00', '2026-12-10 08:00', ['inicio_igual_fin']],
            'justo a 12 meses' => ['2027-12-05 08:00', '2027-12-05 10:00', []],
            'a más de 12 meses' => ['2027-12-06 08:00', '2027-12-06 13:00', ['mas_de_12_meses']],
        ];
    }

    #[DataProvider('reglas')]
    public function test_advertencias(string $inicio, string $fin, array $esperadas): void
    {
        $revision = RevisionFechas::evaluar($inicio, $fin);

        $this->assertSame([], $revision['errores']);
        $this->assertEqualsCanonicalizing($esperadas, $this->codigos($revision));
        $this->assertSame($esperadas === [], $revision['confirmacion'] === null);
    }

    public function test_bloquea_mas_de_366_dias_y_el_fin_anterior_al_inicio(): void
    {
        $this->assertSame([], RevisionFechas::evaluar('2027-01-01 08:00', '2028-01-02 08:00')['errores']);
        $this->assertStringContainsString('366 días', RevisionFechas::evaluar('2027-01-01 08:00', '2028-01-02 08:01')['errores'][0]);
        $this->assertNotEmpty(RevisionFechas::evaluar('2027-01-02 08:00', '2027-01-01 08:00')['errores']);
    }

    public function test_el_resumen_se_lee_en_palabras(): void
    {
        $this->assertSame(
            'Del jueves 3 de diciembre de 2026, 8:00 a. m., al viernes 4 de diciembre de 2026, 1:30 p. m. · 2 días calendario',
            RevisionFechas::evaluar('2026-12-03 08:00', '2026-12-04 13:30')['resumen']
        );
        $this->assertSame(
            'Jueves 10 de diciembre de 2026, de 8:00 a. m. a 12:30 p. m. · 1 día',
            RevisionFechas::evaluar('2026-12-10T08:00', '2026-12-10T12:30')['resumen']
        );
    }

    public function test_sin_cambios_de_fecha_no_hay_advertencias_ni_bloqueos(): void
    {
        $r = RevisionFechas::evaluar('2023-12-03T08:00', '2026-12-04T13:30', '2023-12-03 08:00:00', '2026-12-04 13:30:00');

        $this->assertFalse($r['cambiaron']);
        $this->assertSame([], $r['errores']);
        $this->assertSame([], $r['advertencias']);
        $this->assertNotNull($r['resumen']);
    }

    public function test_extender_el_fin_de_un_evento_en_curso_no_advierte_por_el_inicio(): void
    {
        $r = RevisionFechas::evaluar('2026-12-04 08:00', '2026-12-07 13:00', '2026-12-04 08:00:00', '2026-12-06 13:00:00');

        $this->assertSame([], $this->codigos($r));
    }

    /* ---------------- Crear, editar y duplicar por el panel ---------------- */

    private function crear(array $cambios)
    {
        return $this->actingAs($this->admin())->post(route('eventos.store'), $this->formulario(null, array_merge([
            'url_folleto' => \Illuminate\Http\UploadedFile::fake()->create('programa.pdf', 10, 'application/pdf'),
        ], $cambios)));
    }

    public function test_crear_con_advertencias_exige_confirmacion_y_no_deja_archivos(): void
    {
        $this->crear(['fecha_hora_inicio' => '2023-12-03 08:00:00', 'fecha_hora_fin' => '2023-12-04 13:00:00'])
            ->assertSessionHasErrors('confirmacion_fechas');

        $this->assertSame(0, Evento::count());
        $this->assertSame([], \Illuminate\Support\Facades\Storage::disk('public')->allFiles('eventos/folletos'));
    }

    public function test_crear_con_la_confirmacion_vigente_guarda_y_registra_las_advertencias(): void
    {
        $confirmacion = RevisionFechas::evaluar('2023-12-03 08:00', '2023-12-04 13:00')['confirmacion'];

        $this->crear(['fecha_hora_inicio' => '2023-12-03 08:00:00', 'fecha_hora_fin' => '2023-12-04 13:00:00', 'confirmacion_fechas' => $confirmacion])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, Evento::count());
        $this->assertSame(['inicio_pasado'], $this->movimientos('registro')->first()->metadata['advertencias_aceptadas']);
    }

    public function test_una_confirmacion_de_otras_fechas_no_sirve(): void
    {
        $confirmacion = RevisionFechas::evaluar('2023-12-03 08:00', '2023-12-04 13:00')['confirmacion'];

        $this->crear(['fecha_hora_inicio' => '2022-12-03 08:00:00', 'fecha_hora_fin' => '2022-12-04 13:00:00', 'confirmacion_fechas' => $confirmacion])
            ->assertSessionHasErrors('confirmacion_fechas');
    }

    public function test_crear_con_mas_de_366_dias_se_bloquea_aunque_se_confirme(): void
    {
        $r = RevisionFechas::evaluar('2026-12-10 08:00', '2029-12-10 13:00');

        $this->crear(['fecha_hora_inicio' => '2026-12-10 08:00:00', 'fecha_hora_fin' => '2029-12-10 13:00:00', 'confirmacion_fechas' => $r['confirmacion']])
            ->assertSessionHasErrors('fecha_hora_fin');

        $this->assertSame(0, Evento::count());
    }

    public function test_duplicar_un_evento_antiguo_aplica_las_mismas_reglas(): void
    {
        $origen = $this->evento(['fecha_hora_inicio' => '2026-11-10 08:00:00', 'fecha_hora_fin' => '2026-11-10 13:00:00']);
        // El panel pide de nuevo el folleto al duplicar (comportamiento anterior, sin cambios).
        $datos = $this->formulario($origen, ['id_origen_duplicado' => $origen->id, 'titulo' => 'Copia', 'url_folleto' => $this->folleto()]);

        $this->actingAs($this->admin())->post(route('eventos.store'), $datos)->assertSessionHasErrors('confirmacion_fechas');
        $this->assertSame(1, Evento::count());
    }

    public function test_editar_otros_campos_de_un_evento_historico_no_pide_nada(): void
    {
        $evento = $this->evento(['fecha_hora_inicio' => '2023-12-03 08:00:00', 'fecha_hora_fin' => '2026-12-04 13:30:00']);

        $this->actingAs($this->admin())
            ->put(route('eventos.update', $evento->id), $this->formulario($evento, ['titulo' => 'Título corregido']))
            ->assertSessionHasNoErrors();

        $this->assertSame('Título corregido', $evento->fresh()->titulo);
    }

    public function test_cambiar_las_fechas_al_editar_exige_confirmacion(): void
    {
        $evento = $this->evento();
        $datos = $this->formulario($evento, ['fecha_hora_inicio' => '2026-12-10 05:00:00']);

        $this->actingAs($this->admin())->put(route('eventos.update', $evento->id), $datos)->assertSessionHasErrors('confirmacion_fechas');
        $this->assertSame('2026-12-10 08:00:00', $evento->fresh()->fecha_hora_inicio);

        $datos['confirmacion_fechas'] = RevisionFechas::evaluar($datos['fecha_hora_inicio'], $datos['fecha_hora_fin'], $evento->fecha_hora_inicio, $evento->fecha_hora_fin)['confirmacion'];
        $this->put(route('eventos.update', $evento->id), $datos)->assertSessionHasNoErrors();
        $this->assertSame('2026-12-10 05:00:00', $evento->fresh()->fecha_hora_inicio);
    }

    public function test_la_consulta_previa_usa_las_mismas_reglas_y_no_guarda_nada(): void
    {
        $evento = $this->evento();

        $this->actingAs($this->admin())->postJson(route('eventos.revisar-fechas'), [
            'evento_id' => $evento->id,
            'fecha_hora_inicio' => '2023-12-10T08:00',
            'fecha_hora_fin' => '2026-12-11T13:00',
        ])->assertOk()
            ->assertJsonPath('cambiaron', true)
            ->assertJsonPath('advertencias.0.codigo', 'anios_distintos')
            ->assertJsonCount(1, 'errores');

        $this->assertSame('2026-12-10 08:00:00', $evento->fresh()->fecha_hora_inicio);
        $this->assertSame(0, \App\Models\Movimiento::count());
    }

    public function test_la_consulta_previa_exige_rol_administrativo(): void
    {
        $datos = ['fecha_hora_inicio' => '2026-12-10T08:00', 'fecha_hora_fin' => '2026-12-11T13:00'];

        $this->postJson(route('eventos.revisar-fechas'), $datos)->assertUnauthorized();
        $this->actingAs($this->comercial())->postJson(route('eventos.revisar-fechas'), $datos)->assertForbidden();
    }
}
