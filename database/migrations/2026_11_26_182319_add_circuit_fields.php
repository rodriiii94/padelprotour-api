<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Circuito: una competición de tipo `circuit` cuyas categorías son las pruebas (torneos de
 * cuadro), con una clasificación general por jugador que suma los puntos de cada prueba.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('competitions', function (Blueprint $table) {
            // Puntos por ronda alcanzada que ha fijado el organizador (null: los predefinidos).
            $table->json('circuit_points')->nullable()->after('double_round');
        });

        Schema::table('categories', function (Blueprint $table) {
            // Tipo de prueba de un circuito: regular | major | final. Null fuera de los circuitos.
            $table->string('circuit_tier')->nullable()->after('registration_mode');
            // Fin del plazo de inscripción de una prueba.
            $table->timestamp('registration_closes_at')->nullable()->after('circuit_tier');
            // Master Final: puestos de la clasificación general que pueden inscribirse.
            $table->unsignedSmallInteger('final_qualifiers')->nullable()->after('registration_closes_at');
        });

        Schema::table('registrations', function (Blueprint $table) {
            // Quién hizo la inscripción: en un circuito, su compañero es quien debe aceptarla.
            $table->foreignId('registered_by')->nullable()->after('status')->constrained('users')->nullOnDelete();
        });

        Schema::table('matches', function (Blueprint $table) {
            // Lado (1 o 2) que se retiró: el partido se da por ganado al rival sin sets.
            $table->unsignedTinyInteger('retired_side')->nullable()->after('winner_side');
        });
    }

    public function down(): void
    {
        Schema::table('matches', function (Blueprint $table) {
            $table->dropColumn('retired_side');
        });

        Schema::table('registrations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('registered_by');
        });

        Schema::table('categories', function (Blueprint $table) {
            $table->dropColumn(['circuit_tier', 'registration_closes_at', 'final_qualifiers']);
        });

        Schema::table('competitions', function (Blueprint $table) {
            $table->dropColumn('circuit_points');
        });
    }
};
