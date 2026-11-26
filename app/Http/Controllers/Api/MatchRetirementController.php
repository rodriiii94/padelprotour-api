<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PadelMatch;
use Illuminate\Http\Request;

/**
 * El organizador da por retirada a una pareja de un partido del cuadro: gana el rival sin sets.
 */
class MatchRetirementController extends Controller
{
    public function store(Request $request, PadelMatch $match)
    {
        $this->authorize('recordResult', $match);

        $validated = $request->validate(['side' => ['required', 'integer', 'in:1,2']]);

        $match->retire($validated['side']);

        return $match->fresh();
    }
}
