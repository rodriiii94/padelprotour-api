<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Category;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Cuadro de un torneo: lo genera y lo deshace el organizador; lo ve quien pueda ver la
 * competición. El cuadro de eliminatorias se consulta también en GET /categories/{id}/playoff.
 */
class TournamentController extends Controller
{
    public function store(Request $request, Category $category)
    {
        $this->authorize('update', $category->competition);
        abort_if($category->competition->cancelled_at !== null, 422, 'Esta competición ha sido cancelada.');

        $validated = $request->validate([
            'format' => ['required', 'string', Rule::in(Category::TOURNAMENT_FORMATS)],
            // En un circuito el cuadro se sortea siempre.
            'seeding' => ['required', 'string', $category->competition->isCircuit() ? 'in:draw' : 'in:draw,manual'],
            'pair_ids' => ['required_if:seeding,manual', 'nullable', 'array'],
            'pair_ids.*' => ['integer'],
        ], [
            'pair_ids.required_if' => 'Indica el orden de las parejas.',
            ...($category->competition->isCircuit() ? ['seeding.in' => 'Los torneos de un circuito se sortean siempre.'] : []),
        ]);

        $category->createTournament(
            $validated['format'],
            $validated['seeding'] === 'manual' ? array_map('intval', $validated['pair_ids']) : null,
        );

        return response()->json($category->tournamentOverview(), 201);
    }

    public function show(Category $category)
    {
        $this->authorize('view', $category->competition);
        abort_if($category->tournament_format === null, 404, 'Esta categoría todavía no tiene cuadro.');

        return $category->tournamentOverview();
    }

    public function destroy(Category $category)
    {
        $this->authorize('update', $category->competition);

        $category->deleteTournament();

        return response()->noContent();
    }
}
