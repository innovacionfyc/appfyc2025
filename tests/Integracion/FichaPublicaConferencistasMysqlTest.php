<?php

namespace Tests\Integracion;

use App\Models\Evento;
use App\Models\PerfilConferencista;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * La ficha pública de un evento no puede llevar datos personales que no se muestran.
 *
 * Son dos casos, encontrados con un día de diferencia y de la misma raíz: cargar una relación entera.
 *
 * El perfil del conferencista guarda teléfono, correo y la dirección de la hoja de vida; la ficha solo
 * pinta foto, nombre y biografía. Los tres viajaban hasta el navegador de cualquier visitante.
 *
 * El organizador era peor: la ficha no pinta NI UN campo suyo, y aun así viajaban su teléfono
 * corporativo, su correo principal y su número de documento. Un número de documento no es un dato de
 * contacto: identifica a una persona. Se encontró en producción, ya desplegada la corrección anterior.
 *
 * Esta prueba mira lo que el controlador entrega de verdad, así que **se pone roja si alguien vuelve a
 * cargar la relación sin acotar los campos**, aunque la página siga sin pintarlos. Comprobar solo que hoy
 * no aparecen no serviría: eso seguiría en verde el día que alguien escriba un `with` sin `select`.
 *
 * Las dos caras —lo que no debe viajar y lo que sí— se comprueban sobre una sola ficha y una sola
 * petición: con dos peticiones en el mismo proceso, la segunda respondía 404 aunque el evento estuviera
 * creado y la conexión fuese la correcta, y el aislamiento entre peticiones no es lo que aquí se prueba.
 *
 * Necesita MySQL/MariaDB local. Solo se ejecuta con una base desechable, y solo este archivo:
 *
 *   TEST_MYSQL_DATABASE=appfyc2025_eventos_test php artisan test tests/Integracion/FichaPublicaConferencistasMysqlTest.php
 *
 * No altera datos existentes: crea sus propios registros y los borra al terminar.
 */
class FichaPublicaConferencistasMysqlTest extends TestCase
{
    private const CONEXION = 'mysql_pruebas';

    /** Lo creado por la prueba, para borrarlo al terminar. */
    private array $creados = [];

    /** Lo que el perfil guarda y la ficha pública NO pinta. */
    private const NO_DEBEN_VIAJAR = ['telefono', 'correo', 'url_hv'];

    /** Lo que la ficha sí usa, y por tanto debe seguir llegando. */
    private const DEBEN_VIAJAR = ['primer_nombre', 'foto', 'biografia'];

    /** Relaciones que la ficha pública no pinta y que, cargadas, arrastran datos personales. */
    private const RELACIONES_QUE_NO_DEBEN_VIAJAR = ['organizador'];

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

        // Tras el purge, Eloquent puede seguir atado al resolvedor anterior: las consultas sueltas irían a
        // la base de pruebas y las de los modelos a otra, que es como un evento recién creado «no existe»
        // al pedir su ficha. Se vuelve a apuntar al resolvedor vigente.
        Model::setConnectionResolver($this->app['db']);
    }

    protected function tearDown(): void
    {
        // En este orden: primero lo que apunta a otras filas, después lo apuntado. Al revés, las claves
        // ajenas rechazan el borrado, el tearDown lanza y la prueba siguiente arranca sobre restos.
        foreach (['evento_conferencista' => 'evento_id', 'eventos' => 'id', 'contenidos_tematicos' => 'id', 'perfil_conferencistas' => 'id'] as $tabla => $columna) {
            foreach ($this->creados as [$creada, $id]) {
                if ($creada === $tabla || ($tabla === 'evento_conferencista' && $creada === 'eventos')) {
                    DB::table($tabla)->where($columna, $id)->delete();
                }
            }
        }

        $this->creados = [];

        parent::tearDown();
    }

    public function test_la_ficha_publica_lleva_lo_que_muestra_y_nada_mas(): void
    {
        $evento = $this->eventoConConferencista();

        $ficha = $this->fichaPublica($evento->slug);
        $conferencista = $this->primerConferencista($ficha);

        // Lo que no se pinta en ninguna parte no tiene por qué llegar al navegador del visitante.
        foreach (self::NO_DEBEN_VIAJAR as $campo) {
            $this->assertArrayNotHasKey(
                $campo,
                $conferencista,
                "«{$campo}» no se pinta en la ficha y no puede viajar hasta el navegador del visitante"
            );
        }

        // Y el reverso, en la misma ficha: acotar los campos no puede dejarla sin lo que sí enseña.
        foreach (self::DEBEN_VIAJAR as $campo) {
            $this->assertArrayHasKey($campo, $conferencista, "la ficha pinta «{$campo}» y debe seguir recibiéndolo");
        }

        $this->assertSame('Nombre', $conferencista['primer_nombre']);
        $this->assertSame('Biografía de ejemplo.', $conferencista['biografia']);

        // El organizador no se pinta en ningún sitio de la ficha, así que no tiene por qué cargarse. Se
        // comprueba la relación entera y no campo a campo: si mañana su perfil guarda un dato personal
        // nuevo, esta prueba lo frena igual, sin que nadie se acuerde de añadirlo a una lista.
        foreach (self::RELACIONES_QUE_NO_DEBEN_VIAJAR as $relacion) {
            $this->assertArrayNotHasKey(
                $relacion,
                $ficha,
                "la ficha no pinta «{$relacion}»: cargarlo arrastra datos personales hasta el visitante"
            );
        }
    }

    /** Pide la ficha pública y devuelve el evento tal como llega a la vista. */
    private function fichaPublica(string $slug): array
    {
        $respuesta = $this->get('/evento/'.$slug);
        $respuesta->assertOk();

        return (array) $respuesta->viewData('page')['props']['evento'];
    }

    /** El primer conferencista de la ficha, comprobando antes que la ficha trae alguno. */
    private function primerConferencista(array $ficha): array
    {
        $conferencistas = $ficha['conferencistas'] ?? [];

        $this->assertNotEmpty($conferencistas, 'la ficha debe traer el conferencista, o la prueba no estaría mirando nada');

        return (array) $conferencistas[0];
    }

    private function eventoConConferencista(): Evento
    {
        $sufijo = Str::lower(Str::random(8));

        $conferencista = PerfilConferencista::create([
            'primer_nombre' => 'Nombre',
            'primer_apellido' => 'Apellido',
            'foto' => 'conferencistas/fotos/ejemplo.jpg',
            'biografia' => 'Biografía de ejemplo.',
            'telefono' => '0000000000',
            'correo' => 'ejemplo'.$sufijo.'@ejemplo.test',
            'url_hv' => 'conferencistas/hvs/ejemplo.pdf',
        ]);

        $this->creados[] = ['perfil_conferencistas', $conferencista->id];

        $contenidoId = DB::table('contenidos_tematicos')->insertGetId([
            'modulos' => json_encode([]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Se insertan a mano las columnas obligatorias que el modelo no expone en $fillable.
        $id = DB::table('eventos')->insertGetId([
            'titulo' => 'Evento de prueba '.$sufijo,
            'slug' => 'evento-de-prueba-'.$sufijo,
            'tipo_evento' => 'JORNADA',
            'modalidad' => 'Virtual',
            'url_formulario_inscripcion' => 'https://inscripcion.fycconsultores.com/public/registro.php?e='.$sufijo,
            'organizador_id' => DB::table('usuarios')->min('id'),
            'area_formacion_id' => DB::table('areas_formacion')->min('id'),
            'contenido_tematico_id' => $contenidoId,
            'fecha_hora_inicio' => now()->addMonth(),
            'fecha_hora_fin' => now()->addMonth()->addHours(3),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->creados[] = ['eventos', $id];
        $this->creados[] = ['contenidos_tematicos', $contenidoId];

        $evento = Evento::findOrFail($id);
        $evento->conferencistas()->attach($conferencista->id, ['orden' => 1]);

        return $evento;
    }
}
