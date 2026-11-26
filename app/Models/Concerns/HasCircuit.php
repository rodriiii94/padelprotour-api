<?php

namespace App\Models\Concerns;

use App\Models\Category;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Circuito: una competición de tipo `circuit` cuyas categorías son sus torneos (de
 * cuadro). Cada jugador suma, en cada torneo que juega, los puntos de la ronda más lejana que
 * alcanza. La clasificación se calcula al vuelo a partir de los cuadros, así que un cambio en
 * la tabla de puntos o en un resultado se refleja solo.
 */
trait HasCircuit
{
    public const CIRCUIT_TYPE = 'circuit';

    /** Puntos por ronda alcanzada en un torneo normal (Major y Master Final valen el doble). */
    public const DEFAULT_CIRCUIT_POINTS = [
        'champion' => 100,
        'final' => 60,
        'semifinal' => 35,
        'quarterfinal' => 20,
        'round_of_16' => 10,
        'participation' => 5,
    ];

    public function isCircuit(): bool
    {
        return $this->type === self::CIRCUIT_TYPE;
    }

    /**
     * La tabla de puntos del organizador, o la predefinida.
     *
     * @return array<string, int>
     */
    public function circuitPoints(): array
    {
        $custom = array_intersect_key($this->circuit_points ?? [], self::DEFAULT_CIRCUIT_POINTS);

        return array_map('intval', array_replace(self::DEFAULT_CIRCUIT_POINTS, $custom));
    }

    /**
     * Torneos del circuito en el orden en que se crearon.
     *
     * @return Collection<int, Category>
     */
    public function circuitEvents(): Collection
    {
        return $this->categories()->orderBy('id')->get();
    }

    /**
     * Clasificación general por jugador. Desempates: más torneos ganados, mejor resultado en un
     * torneo, más torneos jugados y, por último, el nombre.
     *
     * @return list<array{position: int, player: array<string, mixed>, points: int, played: int, won: int, best: int, results: list<array{category_id: int, points: int, result: string}>}>
     */
    public function circuitStandings(): array
    {
        $table = $this->circuitPoints();
        $rows = [];

        foreach ($this->circuitEvents() as $event) {
            foreach ($event->circuitResults($table) as $playerId => $result) {
                $row = $rows[$playerId] ?? ['points' => 0, 'played' => 0, 'won' => 0, 'best' => 0, 'results' => []];
                $rows[$playerId] = [
                    'points' => $row['points'] + $result['points'],
                    'played' => $row['played'] + 1,
                    'won' => $row['won'] + ($result['result'] === 'champion' ? 1 : 0),
                    'best' => max($row['best'], $result['points']),
                    'results' => [...$row['results'], ['category_id' => $event->id, ...$result]],
                ];
            }
        }

        $players = User::query()->whereKey(array_keys($rows))->get([...User::SEARCH_COLUMNS, 'avatar_path'])->keyBy('id');
        $standings = collect($rows)
            ->map(fn (array $row, int $playerId) => ['player' => $players[$playerId]->publicSummary(), ...$row])
            ->sort(fn (array $a, array $b) => [$b['points'], $b['won'], $b['best'], $b['played'], $a['player']['name']]
                <=> [$a['points'], $a['won'], $a['best'], $a['played'], $b['player']['name']])
            ->values();

        return $standings->map(fn (array $row, int $index) => ['position' => $index + 1, ...$row])->all();
    }

    /**
     * Ids de los jugadores que, por su puesto en la clasificación, pueden jugar la Master Final.
     *
     * @return list<int>
     */
    public function circuitQualifierIds(int $places): array
    {
        return array_map(fn (array $row) => $row['player']['id'], array_slice($this->circuitStandings(), 0, $places));
    }
}
