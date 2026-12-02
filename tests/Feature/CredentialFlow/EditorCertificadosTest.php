<?php

namespace Tests\Feature\CredentialFlow;

use App\Models\CredentialFlow\Emision;
use App\Models\CredentialFlow\Lote;
use App\Models\CredentialFlow\Participante;
use App\Models\CredentialFlow\Plantilla;
use App\Models\Movimiento;
use App\Models\Usuario;
use App\Support\CredentialFlow\Emisiones\AlmacenEmisiones;
use App\Support\CredentialFlow\Emisiones\EmisorLote;
use App\Support\CredentialFlow\Emisiones\EspacioDisco;
use App\Support\CredentialFlow\Emisiones\ReemisorBase;
use App\Support\CredentialFlow\Emisiones\SnapshotCredencial;
use App\Support\CredentialFlow\Participantes\Texto;
use App\Support\CredentialFlow\Qa\ServicioQa;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use ReflectionProperty;
use ZipArchive;

/**
 * Editor de certificados emitidos: corrección individual y de varios seleccionados, con antes/después, vista previa obligatoria, reemplazo por versión nueva,
 * historial, descargas, verificación pública, idempotencia, recuperación tras un fallo parcial, permisos y regresión. Datos 100 % ficticios, SQLite en memoria
 * y discos falsos: ningún certificado real.
 */
class EditorCertificadosTest extends EmisionesTestCase
{
    private const MOTIVO = 'Solicitud de la participante: fecha del certificado';

    private const FECHA = '27 de noviembre de 2026';

    private Plantilla $institucional;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate', ['--path' => [
            'database/migrations/2026_10_06_100000_cf_eventos_table.php',
            'database/migrations/2026_10_06_100100_add_evento_id_to_cf_lotes_table.php',
            'database/migrations/2026_10_06_100200_add_correo_columns_to_cf_participantes_table.php',
            'database/migrations/2026_10_06_100300_cf_plantillas_legado_table.php',
            'database/migrations/2026_10_06_100400_cf_certificados_legado_table.php',
            'database/migrations/2026_10_06_100500_cf_descargas_table.php',
            'database/migrations/2026_10_06_100600_cf_correos_table.php',
            'database/migrations/2026_10_06_100700_add_plantilla_legado_to_cf_eventos_table.php',
            'database/migrations/2026_10_08_100000_cf_migraciones_corridas_table.php',
            'database/migrations/2026_10_08_100100_add_corrida_id_to_tablas_historicas.php',
            'database/migrations/2026_10_21_100000_cf_contactos_qa_y_plantilla_qa.php',
        ], '--force' => true])->assertExitCode(0);
        config(['credential_flow.qa.contactos_esperados' => 8]);

        // Imprime los datos que se pueden corregir, incluida «Modalidad y ciudad».
        $campos = ['nombre_completo', 'documento', 'evento', 'fecha', 'intensidad_horaria', 'modalidad_ciudad'];
        $elementos = array_map(fn (string $c, int $i) => $this->elemento(['field' => $c, 'y' => 40 + $i * 70, 'fontSize' => 16]), $campos, array_keys($campos));
        $this->institucional = $this->plantillaLista($elementos);
        $this->artisan('credential-flow:plantilla-variante-qa', ['origen' => $this->institucional->id, '--ejecutar' => true])->assertExitCode(0);
        for ($i = 1; $i <= 8; $i++) {
            $doc = (string) (70000000 + $i);
            DB::table('cf_contactos_qa')->insert(['nombre_completo' => "QA FICTICIO {$i}", 'documento' => $doc, 'documento_clave' => Texto::claveDocumento($doc),
                'correo' => "qa{$i}@example.test", 'correo_normalizado' => "qa{$i}@example.test", 'activo' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    protected function tearDown(): void
    {
        EspacioDisco::simular(null);
        parent::tearDown();
    }

    // ── Utilidades ────────────────────────────────────────────────────────────

    /** Base con N personas reales (las pares virtuales si se pide) + los 8 QA, ya emitida. */
    private function baseEmitida(int $reales = 3, bool $mixta = false): Lote
    {
        $lote = $this->loteCon(0, $this->institucional);
        $lote->update(['datos_comunes' => $lote->datos_comunes + ['modalidad' => 'Presencial', 'ciudad' => 'BOGOTÁ D.C.']]);
        for ($i = 1; $i <= $reales; $i++) {
            $p = $this->participante($lote, "Persona Ficticia {$lote->id}-{$i}", 'C.C. '.(40343230 + $lote->id * 100 + $i));
            if ($mixta && $i % 2 === 0) {
                $p->update(['modalidad' => 'Virtual']);
            }
        }
        app(ServicioQa::class)->incorporar($lote->fresh());
        app(EmisorLote::class)->emitirTodo($lote->fresh(), $this->admin()->id);

        return $lote->fresh();
    }

    /** @return Collection<int,Emision> vigentes de personas reales */
    private function oficiales(Lote $lote)
    {
        return Emision::where('lote_id', $lote->id)->where('estado', Emision::EMITIDA)
            ->whereIn('participante_id', Participante::where('lote_id', $lote->id)->where('es_control_qa', false)->select('id'))->orderBy('id')->get();
    }

    private function qa(Lote $lote)
    {
        return Emision::where('lote_id', $lote->id)->where('estado', Emision::EMITIDA)
            ->whereIn('participante_id', Participante::where('lote_id', $lote->id)->where('es_control_qa', true)->select('id'))->orderBy('id')->get();
    }

    private function plan(Lote $lote, array $ids, array $cambios, Usuario $u, bool $qa = false): TestResponse
    {
        return $this->actingAs($u)->postJson(route('credential-flow.lotes.correcciones.plan', $lote), ['emisiones' => $ids, 'cambios' => $cambios, 'incluir_qa' => $qa]);
    }

    private function previa(Lote $lote, array $ids, array $cambios, int $emisionId, string $huella, Usuario $u): TestResponse
    {
        return $this->actingAs($u)->post(route('credential-flow.lotes.correcciones.propuesto', $lote), ['emisiones' => $ids, 'cambios' => $cambios, 'emision_id' => $emisionId, 'huella' => $huella]);
    }

    private function aplicar(Lote $lote, array $ids, array $cambios, Usuario $u, string $huella, string $operacion, array $extra = [], bool $qa = false): TestResponse
    {
        return $this->actingAs($u)->postJson(route('credential-flow.lotes.correcciones.aplicar', $lote), [
            'emisiones' => $ids, 'cambios' => $cambios, 'incluir_qa' => $qa, 'huella' => $huella, 'operacion' => $operacion, 'motivo' => self::MOTIVO, 'confirmo' => true,
        ] + $extra);
    }

    /** Flujo completo: revisar, abrir la vista previa del primero y confirmar. @return array{0:TestResponse, 1:array} respuesta y plan */
    private function corregir(Lote $lote, array $ids, array $cambios, ?Usuario $u = null, array $extra = [], bool $qa = false): array
    {
        $u ??= $this->admin();
        $r = $this->plan($lote, $ids, $cambios, $u, $qa)->assertOk();
        $plan = $r->json('plan');
        $this->previa($lote, $ids, $cambios, $ids[0], $plan['huella'], $u)->assertOk()->assertHeader('Content-Type', 'application/pdf');

        return [$this->aplicar($lote, $ids, $cambios, $u, $plan['huella'], $r->json('operacion'), $extra, $qa), $plan];
    }

    private function fecha(string $valor = self::FECHA): array
    {
        return ['fecha' => ['valor' => $valor]];
    }

    // ── 1. Fecha de una persona ───────────────────────────────────────────────

    public function test_corrige_la_fecha_de_una_persona_sin_tocar_la_base_ni_a_los_demas(): void
    {
        $lote = $this->baseEmitida(3);
        [$e1, $e2, $e3] = $this->oficiales($lote)->all();
        $comunes = $lote->datos_comunes;
        $bytesAnterior = AlmacenEmisiones::leerVerificado($e1);
        $antesOtros = [$e2->fresh()->toArray(), $e3->fresh()->toArray()];

        [$r, $plan] = $this->corregir($lote, [$e1->id], $this->fecha());

        $this->assertSame(1, $plan['resumen']['a_corregir']);
        $this->assertSame([['campo' => 'fecha', 'etiqueta' => 'Fecha', 'antes' => '17 de septiembre de 2026', 'despues' => self::FECHA]], $plan['certificados'][0]['cambios']);
        $r->assertOk()->assertJsonPath('estado', 'COMPLETO')->assertJsonPath('correos_enviados', 0);

        $anterior = $e1->fresh();
        $nueva = Emision::where('reemplaza_id', $e1->id)->firstOrFail();
        $this->assertSame(Emision::REVOCADA, $anterior->estado);
        $this->assertStringStartsWith('Reemplazada por la versión 2 (corrección del certificado). Motivo: '.self::MOTIVO, $anterior->motivo_revocacion);
        $this->assertSame(Emision::EMITIDA, $nueva->estado);
        $this->assertSame(2, $nueva->version);
        $this->assertNotSame($anterior->codigo, $nueva->codigo);
        $this->assertSame(self::FECHA, $nueva->datos_snapshot['fecha']);
        $this->assertSame($r->json('operacion'), $nueva->operacion);
        // El PDF original sigue íntegro y es distinto del nuevo.
        $this->assertSame($bytesAnterior, AlmacenEmisiones::leerVerificado($anterior));
        $this->assertNotSame($anterior->pdf_hash, $nueva->pdf_hash);
        // La base, el evento y las demás personas no cambian.
        $this->assertSame($comunes, $lote->fresh()->datos_comunes);
        $this->assertSame($antesOtros, [$e2->fresh()->toArray(), $e3->fresh()->toArray()]);
        $this->assertSame(['fecha' => self::FECHA], Participante::find($e1->participante_id)->datos_propios);
        $this->assertNull(Participante::find($e2->participante_id)->datos_propios);
        $this->assertTrue(Movimiento::where('descripcion', 'like', '%editor de certificados%')->exists());
    }

    // ── 2. Nombre ─────────────────────────────────────────────────────────────

    public function test_cambia_el_nombre_con_confirmacion_de_identidad(): void
    {
        $lote = $this->baseEmitida(2);
        $e = $this->oficiales($lote)->first();
        $cambios = ['nombre_completo' => ['valor' => 'Ana María Pérez Ficticia']];

        [$sin] = $this->corregir($lote, [$e->id], $cambios);
        $sin->assertStatus(422)->assertJsonValidationErrors('confirmo_identidad');
        $this->assertTrue($e->fresh()->vigente());

        [$r] = $this->corregir($lote, [$e->id], $cambios, null, ['confirmo_identidad' => true]);
        $r->assertOk()->assertJsonPath('estado', 'COMPLETO');
        $this->assertSame('ANA MARÍA PÉREZ FICTICIA', Emision::where('reemplaza_id', $e->id)->value('datos_snapshot')['nombre_completo'] ?? null);
        $this->assertSame('ANA MARÍA PÉREZ FICTICIA', Participante::find($e->participante_id)->nombre_completo);
    }

    // ── 3. Documento con controles de identidad ───────────────────────────────

    public function test_el_documento_solo_lo_cambia_un_super_admin_y_nunca_a_uno_repetido(): void
    {
        $lote = $this->baseEmitida(2);
        [$e1, $e2] = $this->oficiales($lote)->all();
        $nuevo = ['documento' => ['valor' => 'C.C. 1023456789']];

        $this->plan($lote, [$e1->id], $nuevo, $this->admin())->assertStatus(403)->assertJsonPath('error.code', 'NO_AUTORIZADO');

        // Al documento de OTRA persona de la base: se bloquea y no cambia nada.
        $otro = ['documento' => ['valor' => Participante::find($e2->participante_id)->documento]];
        $plan = $this->plan($lote, [$e1->id], $otro, $this->superAdmin())->assertOk()->json('plan');
        $this->assertNotNull($plan['bloqueo']);
        $this->assertSame('bloqueado', $plan['certificados'][0]['estado']);

        [$r] = $this->corregir($lote, [$e1->id], $nuevo, $this->superAdmin(), ['confirmo_identidad' => true]);
        $r->assertOk()->assertJsonPath('estado', 'COMPLETO');
        $p = Participante::find($e1->participante_id);
        $this->assertSame('C.C. 1023456789', $p->documento);
        $this->assertSame(Texto::claveDocumento('C.C. 1023456789'), $p->documento_clave);
        $this->assertSame('C.C. 1.023.456.789', Emision::where('reemplaza_id', $e1->id)->first()->datos_snapshot['documento']);
    }

    // ── 4. Intensidad ─────────────────────────────────────────────────────────

    public function test_cambia_la_intensidad_de_una_persona(): void
    {
        $lote = $this->baseEmitida(2);
        $e = $this->oficiales($lote)->first();

        [$r] = $this->corregir($lote, [$e->id], ['intensidad_horaria' => ['valor' => '16 horas']]);

        $r->assertOk();
        $this->assertSame('16 horas', Emision::where('reemplaza_id', $e->id)->first()->datos_snapshot['intensidad_horaria']);
        $this->assertSame('16 horas', Participante::find($e->participante_id)->intensidad_horaria);
        $this->assertSame('30 horas', $lote->fresh()->datos_comunes['intensidad_horaria']);
    }

    // ── 5. Modalidad y ciudad ─────────────────────────────────────────────────

    public function test_cambia_la_modalidad_y_la_ciudad_y_se_puede_volver_a_la_de_la_base(): void
    {
        $lote = $this->baseEmitida(2);
        $e = $this->oficiales($lote)->first();
        $this->assertSame('Presencial, BOGOTÁ D.C.', $e->datos_snapshot['modalidad_ciudad']);

        [$r] = $this->corregir($lote, [$e->id], ['modalidad' => ['valor' => 'Presencial'], 'ciudad' => ['valor' => 'MEDELLÍN']]);
        $r->assertOk();
        $v2 = Emision::where('reemplaza_id', $e->id)->firstOrFail();
        $this->assertSame('Presencial, MEDELLÍN', $v2->datos_snapshot['modalidad_ciudad']);
        $this->assertSame('BOGOTÁ D.C.', $lote->fresh()->datos_comunes['ciudad']);

        // Volver a la ciudad de la base: se quita el dato propio y sale una versión 3 con la de la base.
        [$r2] = $this->corregir($lote, [$v2->id], ['ciudad' => ['restaurar' => true]]);
        $r2->assertOk();
        $this->assertSame('Presencial, BOGOTÁ D.C.', Emision::where('reemplaza_id', $v2->id)->first()->datos_snapshot['modalidad_ciudad']);
        $this->assertNull(Participante::find($e->participante_id)->datos_propios);
    }

    // ── 6. Fecha de varias sesiones ───────────────────────────────────────────

    public function test_acepta_una_fecha_de_varias_sesiones(): void
    {
        $lote = $this->baseEmitida(1);
        $e = $this->oficiales($lote)->first();
        $multi = 'los días 17, 18 y 19 de noviembre de 2026';

        [$r] = $this->corregir($lote, [$e->id], $this->fecha($multi));

        $r->assertOk();
        $this->assertSame($multi, Emision::where('reemplaza_id', $e->id)->first()->datos_snapshot['fecha']);
    }

    // ── 7. Varios certificados ────────────────────────────────────────────────

    public function test_corrige_varios_seleccionados_solo_un_super_admin_y_solo_esos(): void
    {
        $lote = $this->baseEmitida(4);
        [$e1, $e2, $e3, $e4] = $this->oficiales($lote)->all();

        $this->plan($lote, [$e1->id, $e2->id], $this->fecha(), $this->admin())->assertStatus(403);

        [$r, $plan] = $this->corregir($lote, [$e1->id, $e3->id], $this->fecha(), $this->superAdmin());
        $r->assertOk()->assertJsonPath('estado', 'COMPLETO');
        $this->assertSame(2, $plan['resumen']['a_corregir']);
        $this->assertCount(2, $r->json('nuevas'));
        $this->assertFalse($e1->fresh()->vigente());
        $this->assertFalse($e3->fresh()->vigente());
        $this->assertTrue($e2->fresh()->vigente());
        $this->assertTrue($e4->fresh()->vigente());
    }

    // ── 8. Toda una base ──────────────────────────────────────────────────────

    public function test_corrige_toda_la_base_oficial_sin_tocar_los_qa(): void
    {
        $lote = $this->baseEmitida(3);
        $oficiales = $this->oficiales($lote)->pluck('id')->all();
        $qaAntes = $this->qa($lote)->pluck('id')->all();

        [$r, $plan] = $this->corregir($lote, $oficiales, $this->fecha(), $this->superAdmin());

        $r->assertOk()->assertJsonPath('estado', 'COMPLETO');
        $this->assertSame(['seleccionados' => 3, 'a_corregir' => 3, 'oficiales' => 3, 'qa' => 0, 'sin_cambios' => 0, 'excluidos' => 0, 'bloqueados' => 0], $plan['resumen']);
        $this->assertSame($qaAntes, $this->qa($lote)->pluck('id')->all());
        $this->assertTrue($this->oficiales($lote)->every(fn (Emision $e) => $e->datos_snapshot['fecha'] === self::FECHA));
    }

    // ── 9. Solo virtuales: los presenciales quedan protegidos ─────────────────

    public function test_al_corregir_los_virtuales_los_presenciales_quedan_intactos(): void
    {
        $lote = $this->baseEmitida(4, true);
        $plan = $this->plan($lote, $this->oficiales($lote)->pluck('id')->all(), $this->fecha(), $this->superAdmin())->json('plan');
        $virtuales = array_column(array_filter($plan['certificados'], fn ($c) => $c['virtual']), 'emision_id');
        $presenciales = array_column(array_filter($plan['certificados'], fn ($c) => ! $c['virtual']), 'emision_id');
        $this->assertCount(2, $virtuales);
        $this->assertCount(2, $presenciales);

        [$r] = $this->corregir($lote, $virtuales, $this->fecha(), $this->superAdmin());

        $r->assertOk();
        foreach ($presenciales as $id) {
            $this->assertTrue(Emision::find($id)->vigente());
        }
        foreach ($virtuales as $id) {
            $this->assertFalse(Emision::find($id)->vigente());
        }
    }

    // ── 10. QA solo si se incluye expresamente ────────────────────────────────

    public function test_los_qa_quedan_fuera_si_no_se_incluyen_y_se_corrigen_con_su_variante_si_se_incluyen(): void
    {
        $lote = $this->baseEmitida(1);
        $oficial = $this->oficiales($lote)->first();
        $qa = $this->qa($lote)->first();

        $plan = $this->plan($lote, [$oficial->id, $qa->id], $this->fecha(), $this->superAdmin())->json('plan');
        $this->assertSame(1, $plan['resumen']['a_corregir']);
        $this->assertSame('excluido', collect($plan['certificados'])->firstWhere('emision_id', $qa->id)['estado']);

        [$r] = $this->corregir($lote, [$oficial->id, $qa->id], $this->fecha(), $this->superAdmin(), [], true);

        $r->assertOk()->assertJsonPath('estado', 'COMPLETO');
        $nuevaQa = Emision::where('reemplaza_id', $qa->id)->firstOrFail();
        $this->assertSame(app(ServicioQa::class)->plantillaPara($lote)->id, $nuevaQa->plantilla_id);
        $this->assertSame($lote->plantilla_id, Emision::where('reemplaza_id', $oficial->id)->first()->plantilla_id);
    }

    // ── 11. Historial y PDF original ──────────────────────────────────────────

    public function test_el_historial_muestra_cada_version_con_lo_que_cambio_y_el_original_se_conserva(): void
    {
        $lote = $this->baseEmitida(1);
        $e = $this->oficiales($lote)->first();
        [$r] = $this->corregir($lote, [$e->id], $this->fecha());
        $nueva = $r->json('nuevas.0.id');

        $versiones = $this->actingAs($this->admin())->getJson(route('credential-flow.emisiones.versiones', $nueva))->assertOk()->json('versiones');

        $this->assertSame([2, 1], array_column($versiones, 'version'));
        $this->assertSame(['emitida', 'revocada'], array_column($versiones, 'estado'));
        $this->assertTrue($versiones[0]['correccion']);
        $this->assertFalse($versiones[1]['correccion']);
        $this->assertSame([['campo' => 'fecha', 'etiqueta' => 'Fecha', 'antes' => '17 de septiembre de 2026', 'despues' => self::FECHA]], $versiones[0]['cambios']);
        $this->assertStringContainsString(self::MOTIVO, $versiones[1]['motivo_revocacion']);
        $this->assertNotEmpty(AlmacenEmisiones::leerVerificado($e->fresh()));
    }

    // ── 12. Un solo vigente por emisión lógica ────────────────────────────────

    public function test_siempre_queda_un_solo_certificado_vigente_por_persona(): void
    {
        $lote = $this->baseEmitida(1);
        $e = $this->oficiales($lote)->first();
        [$r] = $this->corregir($lote, [$e->id], $this->fecha());
        [$r2] = $this->corregir($lote, [$r->json('nuevas.0.id')], ['intensidad_horaria' => ['valor' => '20 horas']]);
        $r2->assertOk();

        $this->assertSame(1, Emision::where('participante_id', $e->participante_id)->where('estado', Emision::EMITIDA)->count());
        $this->assertSame(3, Emision::where('participante_id', $e->participante_id)->count());
        $vigente = Emision::where('participante_id', $e->participante_id)->where('estado', Emision::EMITIDA)->first();
        $this->assertSame([self::FECHA, '20 horas'], [$vigente->datos_snapshot['fecha'], $vigente->datos_snapshot['intensidad_horaria']]);
    }

    // ── 13. Descarga individual ───────────────────────────────────────────────

    public function test_la_descarga_individual_entrega_el_certificado_corregido(): void
    {
        $lote = $this->baseEmitida(1);
        $e = $this->oficiales($lote)->first();
        [$r] = $this->corregir($lote, [$e->id], $this->fecha());
        $nueva = Emision::findOrFail($r->json('nuevas.0.id'));

        $d = $this->actingAs($this->admin())->get(route('credential-flow.emisiones.descargar', $nueva))->assertOk();

        $this->assertSame(AlmacenEmisiones::leerVerificado($nueva), $d->getContent());
        $this->assertSame($nueva->pdf_hash, hash('sha256', $d->getContent()));
    }

    // ── 14. ZIP de la operación ───────────────────────────────────────────────

    public function test_el_zip_de_la_correccion_trae_solo_las_versiones_nuevas(): void
    {
        $lote = $this->baseEmitida(3);
        [$e1, , $e3] = $this->oficiales($lote)->all();
        [$r] = $this->corregir($lote, [$e1->id, $e3->id], $this->fecha(), $this->superAdmin());

        $z = $this->actingAs($this->superAdmin())->get(route('credential-flow.lotes.correcciones.zip', [$lote, $r->json('operacion')]))->assertOk();

        $this->assertSame(['nuevas' => 2], ['nuevas' => $this->contarZip($z)]);
        $this->actingAs($this->superAdmin())->get(route('credential-flow.lotes.correcciones.zip', [$lote, (string) Str::uuid()]))->assertStatus(409);
    }

    // ── 15. ZIP normal de la base con las vigentes ────────────────────────────

    public function test_el_zip_normal_de_la_base_incluye_la_version_corregida_y_no_la_reemplazada(): void
    {
        $lote = $this->baseEmitida(2);
        $e = $this->oficiales($lote)->first();
        [$r] = $this->corregir($lote, [$e->id], ['nombre_completo' => ['valor' => 'Nombre Corregido Ficticio']], null, ['confirmo_identidad' => true]);
        $r->assertOk();

        $z = $this->actingAs($this->admin())->get(route('credential-flow.lotes.zip', $lote))->assertOk();
        $nombres = $this->nombresZip($z);

        $this->assertCount(2, $nombres);
        $this->assertTrue(collect($nombres)->contains(fn ($n) => str_contains($n, 'NOMBRE-CORREGIDO-FICTICIO')));
        $this->assertFalse(collect($nombres)->contains(fn ($n) => str_contains($n, strtoupper(Str::ascii(str_replace(' ', '-', $e->datos_snapshot['nombre_completo']))))));
    }

    // ── 16. Verificación pública ──────────────────────────────────────────────

    public function test_la_verificacion_publica_ya_no_da_por_valida_la_version_reemplazada_y_si_la_corregida(): void
    {
        $lote = $this->baseEmitida(1);
        $e = $this->oficiales($lote)->first();
        [$r] = $this->corregir($lote, [$e->id], $this->fecha());
        $nueva = Emision::findOrFail($r->json('nuevas.0.id'));
        auth()->logout();

        // Regla vigente de privacidad: la versión reemplazada se ve como cualquier revocada, sin enlazar la nueva ni mostrar datos personales.
        $vieja = $this->get('/verificar/'.$e->codigo)->assertOk()->assertSee('Credencial revocada')->assertDontSee('Credencial válida');
        $this->assertStringNotContainsString($nueva->codigo, $vieja->getContent());
        $this->assertStringNotContainsString($e->datos_snapshot['nombre_completo'], $vieja->getContent());
        $this->get('/verificar/'.$nueva->codigo)->assertOk()->assertSee('Credencial válida')->assertSee(self::FECHA);
    }

    // ── 17. Doble clic, plan viejo y concurrencia ─────────────────────────────

    public function test_doble_clic_plan_desactualizado_y_otra_correccion_en_curso_no_duplican_nada(): void
    {
        $lote = $this->baseEmitida(2);
        [$e1, $e2] = $this->oficiales($lote)->all();
        $u = $this->admin();
        $r = $this->plan($lote, [$e1->id], $this->fecha(), $u)->assertOk();
        [$huella, $operacion] = [$r->json('plan.huella'), $r->json('operacion')];
        $this->previa($lote, [$e1->id], $this->fecha(), $e1->id, $huella, $u)->assertOk();

        $this->aplicar($lote, [$e1->id], $this->fecha(), $u, $huella, $operacion)->assertOk()->assertJsonPath('estado', 'COMPLETO');
        $this->aplicar($lote, [$e1->id], $this->fecha(), $u, $huella, $operacion)->assertOk()->assertJsonPath('ya_aplicada', true)->assertJsonPath('estado', 'YA_APLICADA');
        $this->assertSame(2, Emision::where('participante_id', $e1->participante_id)->count());

        // Plan revisado y luego cambió la persona (otro administrador): no se ejecuta.
        $r2 = $this->plan($lote, [$e2->id], $this->fecha(), $u)->assertOk();
        $this->previa($lote, [$e2->id], $this->fecha(), $e2->id, $r2->json('plan.huella'), $u)->assertOk();
        Participante::find($e2->participante_id)->update(['intensidad_horaria' => '99 horas']);
        $this->aplicar($lote, [$e2->id], $this->fecha(), $u, $r2->json('plan.huella'), $r2->json('operacion'))->assertStatus(409)->assertJsonPath('error.code', 'PLAN_DESACTUALIZADO');
        $this->assertTrue($e2->fresh()->vigente());

        // Otra corrección de la misma base en curso (cerrojo tomado): no empieza.
        $r3 = $this->plan($lote, [$e2->id], $this->fecha(), $u)->assertOk();
        $this->previa($lote, [$e2->id], $this->fecha(), $e2->id, $r3->json('plan.huella'), $u)->assertOk();
        $cerrojo = Cache::lock('credential-flow:correccion-base:'.$lote->id, 60);
        $this->assertTrue($cerrojo->get());
        $this->aplicar($lote, [$e2->id], $this->fecha(), $u, $r3->json('plan.huella'), $r3->json('operacion'))->assertStatus(409)->assertJsonPath('error.code', 'OPERACION_EN_CURSO');
        $cerrojo->release();
        $this->assertTrue($e2->fresh()->vigente());
    }

    // ── 18. Error parcial y recuperación ──────────────────────────────────────

    public function test_si_falla_el_grupo_qa_los_oficiales_quedan_y_el_reintento_solo_toma_lo_pendiente(): void
    {
        $lote = $this->baseEmitida(1);
        $ids = [...$this->oficiales($lote)->pluck('id')->all(), ...$this->qa($lote)->pluck('id')->all()];
        $qaAntes = $this->qa($lote)->pluck('id')->all();
        // Hay espacio para el primer grupo (oficiales) y no para el segundo (QA).
        $llamadas = 0;
        (new ReflectionProperty(EspacioDisco::class, 'simulador'))->setValue(null, function () use (&$llamadas) {
            return ++$llamadas === 1 ? 1e12 : 0.0;
        });

        [$r] = $this->corregir($lote, $ids, $this->fecha(), $this->superAdmin(), [], true);

        $r->assertOk()->assertJsonPath('estado', 'PARCIAL')->assertJsonPath('grupos.oficiales.estado', 'hecho')
            ->assertJsonPath('grupos.qa.estado', 'fallo')->assertJsonPath('grupos.qa.error.code', 'ESPACIO_INSUFICIENTE');
        $this->assertSame($qaAntes, $this->qa($lote)->pluck('id')->all());
        $this->assertSame([], AlmacenEmisiones::disco()->allFiles(AlmacenEmisiones::RAIZ.'/.staging'));
        EspacioDisco::simular(null);

        // Reintento: los oficiales ya tienen la fecha (sin cambios) y solo se procesan los 8 QA.
        $vigentes = [...$this->oficiales($lote)->pluck('id')->all(), ...$this->qa($lote)->pluck('id')->all()];
        [$r2, $plan2] = $this->corregir($lote, $vigentes, $this->fecha(), $this->superAdmin(), [], true);

        $this->assertSame(['oficiales' => 0, 'qa' => 8, 'sin_cambios' => 1], ['oficiales' => $plan2['resumen']['oficiales'], 'qa' => $plan2['resumen']['qa'], 'sin_cambios' => $plan2['resumen']['sin_cambios']]);
        $r2->assertOk()->assertJsonPath('estado', 'COMPLETO');
        $this->assertSame(2, Emision::where('participante_id', $this->oficiales($lote)->first()->participante_id)->count());
    }

    // ── 19. Permisos y vista previa obligatoria ───────────────────────────────

    public function test_permisos_y_vista_previa_obligatoria(): void
    {
        $lote = $this->baseEmitida(1);
        $e = $this->oficiales($lote)->first();

        $this->actingAs($this->comercial())->get(route('credential-flow.correcciones.index'))->assertForbidden();
        $this->actingAs($this->comercial())->postJson(route('credential-flow.lotes.correcciones.plan', $lote), ['emisiones' => [$e->id], 'cambios' => $this->fecha()])->assertForbidden();
        $this->actingAs($this->admin())->get(route('credential-flow.lotes.correcciones', $lote))->assertOk();

        // Sin abrir la vista previa no se confirma.
        $r = $this->plan($lote, [$e->id], $this->fecha(), $this->admin())->assertOk();
        $this->aplicar($lote, [$e->id], $this->fecha(), $this->admin(), $r->json('plan.huella'), $r->json('operacion'))
            ->assertStatus(409)->assertJsonPath('error.code', 'VISTA_PREVIA_PENDIENTE');
        // Sin motivo ni confirmación tampoco.
        $this->previa($lote, [$e->id], $this->fecha(), $e->id, $r->json('plan.huella'), $this->admin())->assertOk();
        $this->actingAs($this->admin())->postJson(route('credential-flow.lotes.correcciones.aplicar', $lote), ['emisiones' => [$e->id], 'cambios' => $this->fecha(),
            'huella' => $r->json('plan.huella'), 'operacion' => $r->json('operacion')])->assertStatus(422)->assertJsonValidationErrors(['motivo', 'confirmo']);
        $this->assertTrue($e->fresh()->vigente());
        $this->assertSame(1, Emision::count() - $this->qa($lote)->count());
    }

    // ── 20. Regresión ─────────────────────────────────────────────────────────

    public function test_sin_datos_propios_todo_sigue_igual_y_la_reemision_de_la_base_no_deshace_la_correccion(): void
    {
        $lote = $this->baseEmitida(2);
        [$e1, $e2] = $this->oficiales($lote)->all();
        $p2 = Participante::find($e2->participante_id);
        $huellaAntes = SnapshotCredencial::huella($p2, $lote, $this->institucional);

        // Un dato que esta plantilla ya tiene: sin cambios, no se reemplaza nada.
        $plan = $this->plan($lote, [$e1->id], ['intensidad_horaria' => ['valor' => '30 horas']], $this->admin())->json('plan');
        $this->assertSame('sin_cambios', $plan['certificados'][0]['estado']);

        [$r] = $this->corregir($lote, [$e1->id], $this->fecha());
        $r->assertOk();

        // La otra persona conserva exactamente su huella y su certificado; nadie queda «desactualizado» para la reemisión de la base.
        $this->assertSame($huellaAntes, SnapshotCredencial::huella($p2->fresh(), $lote->fresh(), $this->institucional->fresh()));
        $plan = app(ReemisorBase::class)->planear($lote->fresh(), ReemisorBase::OFICIALES);
        $this->assertSame(0, $plan['desactualizadas']);

        // Si después se corrige la fecha de TODA la base, la persona con fecha propia conserva la suya.
        $lote->update(['datos_comunes' => ['fecha' => '1 de diciembre de 2026'] + $lote->datos_comunes]);
        $plan = app(ReemisorBase::class)->planear($lote->fresh(), ReemisorBase::OFICIALES);
        $this->assertSame([$e2->id], $plan['emisiones']);
    }

    public function test_un_dato_que_la_plantilla_no_imprime_no_reemplaza_el_certificado(): void
    {
        $lote = $this->loteCon(1); // plantilla con los cinco campos, sin ciudad
        app(EmisorLote::class)->emitirTodo($lote, $this->admin()->id);
        $e = Emision::where('lote_id', $lote->id)->firstOrFail();

        $plan = $this->plan($lote, [$e->id], ['ciudad' => ['valor' => 'CALI']], $this->admin())->assertOk()->json('plan');

        $this->assertSame('sin_cambios', $plan['certificados'][0]['estado']);
        $this->assertStringContainsString('no imprime ese dato', $plan['certificados'][0]['motivo']);
        $this->assertSame(0, $plan['resumen']['a_corregir']);
    }

    public function test_la_pantalla_del_editor_y_el_buscador_responden(): void
    {
        $lote = $this->baseEmitida(1);
        $e = $this->oficiales($lote)->first();

        $this->actingAs($this->admin())->get(route('credential-flow.lotes.correcciones', [$lote, 'emision' => [$e->id]]))->assertOk()
            ->assertInertia(fn ($p) => $p->component('CredentialFlow/Correcciones/Editor')->where('preseleccion', [$e->id])
                ->where('permisos.masiva', false)->has('certificados', 9));
        $this->actingAs($this->superAdmin())->get(route('credential-flow.correcciones.index', ['q' => $e->codigo]))->assertOk()
            ->assertInertia(fn ($p) => $p->component('CredentialFlow/Correcciones/Index')->where('resultados.0.id', $e->id)->where('permisos.masiva', true));
    }

    // ── Convivencia con «Corregir toda la base» (PR #78) ──────────────────────

    public function test_convive_con_corregir_toda_la_base_sin_que_una_deshaga_a_la_otra(): void
    {
        $lote = $this->baseEmitida(2);
        [$e1, $e2] = $this->oficiales($lote)->all();
        [$r] = $this->corregir($lote, [$e1->id], $this->fecha());
        $r->assertOk();
        $propia = Emision::findOrFail($r->json('nuevas.0.id'));

        // Después se corrige la fecha de TODA la base con «Editar base» + «Corregir toda la base».
        $c = $lote->datos_comunes;
        $this->actingAs($this->superAdmin())->from(route('credential-flow.lotes.show', $lote))->put(route('credential-flow.lotes.update', $lote), [
            'nombre' => $lote->nombre, 'evento' => $c['evento'], 'fecha' => '1 de diciembre de 2026', 'intensidad_horaria' => $c['intensidad_horaria'],
            'modalidad' => $c['modalidad'], 'ciudad' => $c['ciudad'],
        ])->assertSessionHasNoErrors();
        $plan = $this->actingAs($this->superAdmin())->getJson(route('credential-flow.lotes.correccion', $lote))->assertOk()->json('plan');

        // La persona con fecha propia NO entra: solo la otra (y los 8 QA, que usan la fecha de la base).
        $this->assertSame(1, $plan['grupos']['oficiales']['a_reemitir']);
        $this->assertSame(8, $plan['grupos']['qa']['a_reemitir']);
        $this->actingAs($this->superAdmin())->postJson(route('credential-flow.lotes.correccion.reemitir', $lote), [
            'huella' => $plan['huella'], 'motivo' => 'Corrección de la fecha de toda la base (prueba)', 'confirmo' => true,
        ])->assertOk()->assertJsonPath('estado', 'COMPLETO');

        $this->assertTrue($propia->fresh()->vigente());
        $this->assertSame(self::FECHA, $propia->fresh()->datos_snapshot['fecha']);
        $otra = Emision::where('participante_id', $e2->participante_id)->where('estado', Emision::EMITIDA)->firstOrFail();
        $this->assertSame('1 de diciembre de 2026', $otra->datos_snapshot['fecha']);

        // Y el editor sigue funcionando sobre lo que dejó la corrección de la base: volver a la fecha de la base sale con la nueva.
        [$r2] = $this->corregir($lote->fresh(), [$propia->id], ['fecha' => ['restaurar' => true]]);
        $r2->assertOk()->assertJsonPath('estado', 'COMPLETO');
        $this->assertSame('1 de diciembre de 2026', Emision::findOrFail($r2->json('nuevas.0.id'))->datos_snapshot['fecha']);
        $this->assertSame(1, Emision::where('participante_id', $e1->participante_id)->where('estado', Emision::EMITIDA)->count());
    }

    // ── ZIP ───────────────────────────────────────────────────────────────────

    private function contarZip(TestResponse $r): int
    {
        return count($this->nombresZip($r));
    }

    /** @return list<string> */
    private function nombresZip(TestResponse $r): array
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($r->baseResponse->getFile()->getPathname()) === true);
        $nombres = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $nombres[] = $zip->getNameIndex($i);
        }
        $zip->close();

        return $nombres;
    }
}
