<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Direcciones públicas anteriores de cualquier modelo con slug (trait ConHistorialDeSlugs).
 * Solo agrega una tabla: no modifica ni lee datos existentes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('slug_historial')) {
            return;
        }

        Schema::create('slug_historial', function (Blueprint $table) {
            $table->id();
            $table->string('modelo_tipo', 150);
            $table->unsignedBigInteger('modelo_id');
            $table->string('slug', 240);
            $table->timestamps();

            // Una dirección antigua pertenece a un único registro de cada tipo.
            $table->unique(['modelo_tipo', 'slug']);
            $table->index(['modelo_tipo', 'modelo_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('slug_historial');
    }
};
