<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Datos PROPIOS de una participación (`cf_participantes.datos_propios`): la fecha, el evento o la ciudad que se corrigieron SOLO para el certificado de esta
 * persona, sin tocar la base ni el evento compartido (igual que la intensidad y la modalidad individuales). NULL = usa los de la base.
 *
 * Aditiva: una columna nula. No modifica ninguna fila, emisión, snapshot ni PDF: sin datos propios, el certificado y su huella son exactamente los de antes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('cf_participantes', 'datos_propios')) {
            return;
        }

        Schema::table('cf_participantes', function (Blueprint $table) {
            $table->json('datos_propios')->nullable()->after('modalidad');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('cf_participantes', 'datos_propios')) {
            return;
        }

        Schema::table('cf_participantes', function (Blueprint $table) {
            $table->dropColumn('datos_propios');
        });
    }
};
