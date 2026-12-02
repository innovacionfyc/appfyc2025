<?php

namespace App\Support\CredentialFlow\Busqueda;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Buscador de «Bases de participantes». Devuelve los ids de TODAS las bases (no eliminadas) que coinciden con la búsqueda; el listado las pagina con su
 * consulta y su orden de siempre. Solo LEE: nunca escribe en la base de datos.
 *
 * Reglas:
 *  - Sin distinguir mayúsculas ni acentos («gestion» = «Gestión»), y con TODAS las palabras escritas (en cualquier orden).
 *  - Campos: número de la base, nombre, descripción, evento, fecha, ciudad y modalidad de la base, nombre de la plantilla, nombre del evento de
 *    certificación asociado y fecha de creación.
 *  - «#20» busca exactamente la base número 20. Un número suelto («20») coincide con el número de la base o con ese número como palabra completa (así
 *    «20» no trae todas las bases de «2026»). El resto de palabras coinciden en cualquier parte.
 *  - Costo acotado: se leen solo esas columnas de texto de las bases (decenas o cientos de filas) y se compara en PHP, igual en MariaDB y en SQLite.
 */
final class BuscadorBases
{
    /** Largo máximo de la búsqueda (lo demás se recorta). */
    public const MAX = 100;

    private const COMUNES = ['evento', 'fecha', 'ciudad', 'modalidad'];

    /** La búsqueda tal como se muestra y se conserva en la URL: sin espacios sobrantes y con el largo máximo. */
    public static function limpiar(mixed $q): string
    {
        if (! is_string($q)) {
            return '';
        }

        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $q)), 0, self::MAX);
    }

    /** Texto comparable: minúsculas, sin acentos y solo letras y números separados por un espacio. */
    public static function normalizar(string $texto): string
    {
        $ascii = mb_strtolower(Str::ascii($texto));

        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', $ascii));
    }

    /**
     * Ids de las bases que coinciden con TODAS las palabras de la búsqueda, en cualquier estado operativo.
     *
     * @return list<int>
     */
    public function ids(string $q): array
    {
        $terminos = array_values(array_filter(array_map(
            fn (string $t) => str_starts_with($t, '#') && ctype_digit(substr($t, 1)) ? $t : self::normalizar($t),
            explode(' ', self::limpiar($q)),
        ), fn (string $t) => $t !== ''));
        if ($terminos === []) {
            return [];
        }

        $conEvento = Schema::hasColumn('cf_lotes', 'evento_id') && Schema::hasTable('cf_eventos');
        $filas = DB::table('cf_lotes as l')
            ->leftJoin('cf_plantillas as p', 'p.id', '=', 'l.plantilla_id')
            ->when($conEvento, fn ($q) => $q->leftJoin('cf_eventos as e', 'e.id', '=', 'l.evento_id'))
            ->whereNull('l.deleted_at')
            ->select(['l.id', 'l.nombre', 'l.descripcion', 'l.datos_comunes', 'l.created_at', 'p.nombre as plantilla', ...($conEvento ? ['e.nombre as evento_cf'] : [])])
            ->orderBy('l.id')
            ->cursor();

        $ids = [];
        foreach ($filas as $f) {
            $texto = ' '.self::normalizar(implode(' ', $this->campos($f))).' ';
            if ($this->coincide((int) $f->id, $texto, $terminos)) {
                $ids[] = (int) $f->id;
            }
        }

        return $ids;
    }

    /** @return list<string> */
    private function campos(object $f): array
    {
        $comunes = json_decode((string) $f->datos_comunes, true);
        $comunes = is_array($comunes) ? $comunes : [];
        $campos = [(string) $f->id, (string) $f->nombre, (string) ($f->descripcion ?? ''), (string) ($f->plantilla ?? ''), (string) ($f->evento_cf ?? '')];
        foreach (self::COMUNES as $c) {
            if (is_string($comunes[$c] ?? null)) {
                $campos[] = $comunes[$c];
            }
        }
        if ($f->created_at) {
            $creado = Carbon::parse($f->created_at)->timezone('America/Bogota')->locale('es');
            $campos[] = $creado->format('d/m/Y').' '.$creado->format('j/n/Y').' '.$creado->translatedFormat('j F Y').' '.$creado->translatedFormat('M');
        }

        return $campos;
    }

    /** @param  list<string>  $terminos */
    private function coincide(int $id, string $texto, array $terminos): bool
    {
        foreach ($terminos as $t) {
            if (str_starts_with($t, '#')) {
                $ok = (int) substr($t, 1) === $id;
            } elseif (ctype_digit($t)) {
                $ok = (int) $t === $id || str_contains($texto, ' '.$t.' ');
            } else {
                $ok = str_contains($texto, $t);
            }
            if (! $ok) {
                return false;
            }
        }

        return true;
    }
}
