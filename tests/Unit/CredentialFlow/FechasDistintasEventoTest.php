<?php

namespace Tests\Unit\CredentialFlow;

use App\Support\CredentialFlow\Eventos\ServicioEventos;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * ¿Dos textos de fecha nombran días DISTINTOS con certeza? Solo entonces un evento homónimo se trata como otra edición sin confirmación adicional.
 * Ante la duda (formato no reconocido, sin fecha, días compartidos) la respuesta es «no»: se exige confirmar.
 */
class FechasDistintasEventoTest extends TestCase
{
    /** @return array<string,array{0:string,1:?string,2:bool}> */
    public static function casos(): array
    {
        return [
            'otro mes' => ['16 de octubre de 2026', '20 de noviembre de 2026', true],
            'mismo mes, otro día' => ['28 de octubre de 2026', '16 de octubre de 2026', true],
            'otro año' => ['20 de noviembre de 2025', '20 de noviembre de 2026', true],
            'misma fecha' => ['20 de noviembre de 2026', '20 de noviembre de 2026', false],
            'misma fecha en mayúsculas' => ['20 DE NOVIEMBRE DE 2026', '20 de noviembre de 2026', false],
            'comparten un día' => ['19 y 20 de noviembre de 2026', '20 de noviembre de 2026', false],
            'varias sesiones sin días comunes' => ['3 y 4 de diciembre de 2026', '19 y 20 de noviembre de 2026', true],
            'sin fecha registrada' => ['20 de noviembre de 2026', null, false],
            'fecha vacía' => ['20 de noviembre de 2026', '', false],
            'formato no reconocido' => ['20/11/2026', '4 de diciembre de 2026', false],
        ];
    }

    #[DataProvider('casos')]
    public function test_fechas_distintas(string $a, ?string $b, bool $esperado): void
    {
        $this->assertSame($esperado, ServicioEventos::fechasDistintas($a, $b));
        $this->assertSame($esperado, ServicioEventos::fechasDistintas((string) $b, $a), 'la comparación es simétrica');
    }
}
