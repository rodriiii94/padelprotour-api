<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Competition;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CategoryController extends Controller
{
    public function index(Competition $competition)
    {
        $this->authorize('view', $competition);

        return $competition->categories;
    }

    public function store(Request $request, Competition $competition)
    {
        $this->authorize('update', $competition);

        $validated = $this->validated($request, $competition);

        if (($validated['circuit_tier'] ?? null) === Category::CIRCUIT_FINAL_TIER) {
            $validated['final_qualifiers'] ??= Category::DEFAULT_FINAL_QUALIFIERS;
        }

        $category = $competition->categories()->create($validated);

        return response()->json($category, 201);
    }

    public function show(Category $category)
    {
        $this->authorize('view', $category->competition);

        return $category;
    }

    public function update(Request $request, Category $category)
    {
        $this->authorize('update', $category->competition);

        $validated = $this->validated($request, $category->competition, $category);

        $category->update($validated);

        return $category;
    }

    public function destroy(Category $category)
    {
        $this->authorize('update', $category->competition);

        $category->delete();

        return response()->noContent();
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, Competition $competition, ?Category $category = null): array
    {
        $required = $category ? 'sometimes' : 'required';

        return $request->validate([
            'name' => [$required, 'string', 'max:255'],
            ...$this->circuitRules($competition, $category),
            'match_format' => ['nullable', 'string', 'max:255'],
            'slots' => ['nullable', 'integer', 'min:1'],
            'registration_mode' => [
                'nullable',
                'string',
                'in:fixed_pair,individual_rotating',
                function (string $attribute, mixed $value, Closure $fail) use ($competition): void {
                    // Los torneos son siempre de pareja fija: nunca admiten rotación individual.
                    if ($value === 'individual_rotating' && $competition->type !== 'league') {
                        $fail('Solo las ligas admiten categorías con rotación individual.');
                    }
                },
            ],
        ]);
    }

    /**
     * Campos de un torneo de circuito: obligatorios en un circuito y prohibidos fuera. La Master
     * Final solo se crea cuando todos los demás torneos tienen campeón, y solo puede haber una.
     *
     * @return array<string, list<mixed>>
     */
    private function circuitRules(Competition $competition, ?Category $category): array
    {
        if (! $competition->isCircuit()) {
            return [
                'circuit_tier' => ['prohibited'],
                'registration_closes_at' => ['prohibited'],
                'final_qualifiers' => ['prohibited'],
            ];
        }

        $required = $category ? 'sometimes' : 'required';

        return [
            'circuit_tier' => [
                $required,
                'string',
                Rule::in(Category::CIRCUIT_TIERS),
                function (string $attribute, mixed $value, Closure $fail) use ($competition, $category): void {
                    if ($value !== Category::CIRCUIT_FINAL_TIER || $category?->circuit_tier === Category::CIRCUIT_FINAL_TIER) {
                        return;
                    }

                    $others = $competition->circuitEvents()->reject(fn (Category $event) => $event->is($category));

                    if ($others->contains('circuit_tier', Category::CIRCUIT_FINAL_TIER)) {
                        $fail('Este circuito ya tiene Master Final.');
                    } elseif ($others->isEmpty() || $others->contains(fn (Category $event) => ! $event->isFinished())) {
                        $fail('La Master Final se crea cuando todos los torneos del circuito tienen campeón.');
                    }
                },
            ],
            'registration_closes_at' => [$required, 'date'],
            'final_qualifiers' => ['nullable', 'integer', 'min:2', 'max:'.(Category::BRACKET_MAX_PAIRS * 2)],
        ];
    }
}
