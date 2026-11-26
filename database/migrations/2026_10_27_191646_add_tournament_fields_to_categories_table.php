<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            // Formato del cuadro de un torneo: elimination | groups. Null en ligas y antes del sorteo.
            $table->string('tournament_format')->nullable()->after('registration_mode');
            // Parejas del cuadro de eliminatorias en orden de cabeza de serie (la 1ª, la mejor). De
            // aquí salen los cruces de la primera ronda y quién pasa exenta.
            $table->json('bracket_seeds')->nullable()->after('tournament_format');
            // Orden del sorteo de un torneo (todas las parejas, la 1ª la cabeza de serie 1). En
            // los grupos desempata a quienes estén totalmente igualados (p. ej. antes de jugar).
            $table->json('draw_seeds')->nullable()->after('bracket_seeds');
        });
    }

    public function down(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->dropColumn(['tournament_format', 'bracket_seeds', 'draw_seeds']);
        });
    }
};
