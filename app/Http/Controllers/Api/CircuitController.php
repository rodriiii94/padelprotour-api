<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Competition;

/**
 * Resumen de un circuito: su tabla de puntos, sus torneos con su estado y la clasificación
 * general por jugador.
 */
class CircuitController extends Controller
{
    public function show(Competition $competition)
    {
        $this->authorize('view', $competition);
        abort_unless($competition->isCircuit(), 404, 'Esta competición no es un circuito.');

        $events = $competition->circuitEvents();

        return [
            'points_table' => $competition->circuitPoints(),
            'final_qualifiers' => $events->firstWhere('circuit_tier', Category::CIRCUIT_FINAL_TIER)?->final_qualifiers
                ?? Category::DEFAULT_FINAL_QUALIFIERS,
            'events' => $events->map->circuitSummary()->values(),
            'standings' => $competition->circuitStandings(),
        ];
    }
}
