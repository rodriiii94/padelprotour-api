<?php

namespace App\Models\Concerns;

use App\Models\MatchSet;
use App\Models\PadelMatch;
use App\Models\Pair;
use App\Models\Phase;
use App\Models\Ranking;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cuadro de eliminatorias a partido único: el playoff opcional de una liga y el cuadro de un
 * torneo. Cada ronda es una fase `elimination_round` (sus partidos no suman puntos de liga) y
 * cada partido guarda su hueco en la ronda (`bracket_position`). El orden de cabezas de serie
 * se guarda en `bracket_seeds`; si no hay parejas para llenar el cuadro, las mejores pasan
 * exentas a la segunda ronda.
 */
trait HasPlayoff
{
    public const PLAYOFF_PHASE_TYPE = 'elimination_round';

    /** Parejas que pueden entrar al playoff de una liga. */
    public const PLAYOFF_SIZES = [4, 8];

    /** Máximo de parejas en un cuadro. */
    public const BRACKET_MAX_PAIRS = 32;

    /** Nombre de cada ronda según los partidos que tiene. */
    private const BRACKET_ROUND_NAMES = [
        16 => 'Dieciseisavos de final',
        8 => 'Octavos de final',
        4 => 'Cuartos de final',
        2 => 'Semifinales',
        1 => 'Final',
    ];

    /** Nombre de un partido de esa ronda, para "Ganador de Semifinal 2". */
    private const BRACKET_MATCH_NAMES = [
        16 => 'Dieciseisavo de final',
        8 => 'Octavo de final',
        4 => 'Cuarto de final',
        2 => 'Semifinal',
        1 => 'Final',
    ];

    public function hasPlayoff(): bool
    {
        return $this->playoffPhases()->isNotEmpty();
    }

    /**
     * @return Collection<int, Phase>
     */
    public function playoffPhases(): Collection
    {
        return $this->phases()->where('type', self::PLAYOFF_PHASE_TYPE)->orderBy('order')->get();
    }

    /**
     * Playoff de una liga: las `$size` primeras de la clasificación final (todos los partidos
     * de liga con resultado confirmado).
     *
     * @throws ValidationException
     */
    public function createPlayoff(int $size): void
    {
        if ($this->competition->type !== 'league') {
            throw ValidationException::withMessages(['playoff' => ['El playoff es para ligas; los torneos generan su propio cuadro.']]);
        }

        if (! in_array($this->registration_mode, [null, 'fixed_pair'], true)) {
            throw ValidationException::withMessages(['playoff' => ['El playoff es solo para categorías de pareja fija.']]);
        }

        if ($this->hasPlayoff()) {
            throw ValidationException::withMessages(['playoff' => ['Esta categoría ya tiene playoff.']]);
        }

        // Solo con la liga terminada: los cruces salen de la clasificación final, que no puede
        // cambiar después (un partido sin jugar o pendiente de validar aún podría moverla).
        $unfinished = PadelMatch::query()
            ->whereHas('phase', fn ($query) => $query
                ->where('category_id', $this->id)
                ->where('type', '!=', self::PLAYOFF_PHASE_TYPE))
            ->where('status', '!=', 'completed')
            ->count();

        if ($unfinished > 0) {
            throw ValidationException::withMessages(['playoff' => [$unfinished === 1
                ? 'La liga no ha terminado: queda 1 partido sin resultado confirmado.'
                : "La liga no ha terminado: quedan {$unfinished} partidos sin resultado confirmado.",
            ]]);
        }

        $seededPairIds = Ranking::recalculateForCategory($this)->sortBy('position')->pluck('pair_id')->filter()->values();

        if ($seededPairIds->count() < $size) {
            throw ValidationException::withMessages(['size' => [
                "Hacen falta al menos {$size} parejas en la clasificación (hay {$seededPairIds->count()}).",
            ]]);
        }

        $this->createBracket($seededPairIds->take($size)->all());
    }

    /**
     * Borra el playoff mientras ningún partido tenga resultado (para corregir un error al crearlo).
     *
     * @throws ValidationException
     */
    public function deletePlayoff(): void
    {
        $phaseIds = $this->playoffPhases()->pluck('id');
        $this->ensureNoResults($phaseIds, 'playoff', 'El playoff ya tiene resultados: no se puede borrar.');

        DB::transaction(function () use ($phaseIds): void {
            Phase::query()->whereKey($phaseIds)->delete();
            $this->forceFill(['bracket_seeds' => null])->save();
        });
    }

    /**
     * Crea el cuadro para estas parejas, en orden de cabeza de serie, con una fase por ronda y
     * los partidos que ya se pueden jugar. Las exentas se colocan directamente en su cruce de
     * la ronda siguiente.
     *
     * @param  list<int>  $seededPairIds
     */
    public function createBracket(array $seededPairIds): void
    {
        $size = self::bracketSizeFor(count($seededPairIds));
        $pairs = Pair::query()->whereKey($seededPairIds)->get()->keyBy('id');
        $firstOrder = (int) $this->phases()->max('order') + 1;

        DB::transaction(function () use ($size, $seededPairIds, $pairs, $firstOrder): void {
            $this->forceFill(['bracket_seeds' => array_values($seededPairIds)])->save();

            for ($matches = intdiv($size, 2), $order = $firstOrder; $matches >= 1; $matches = intdiv($matches, 2)) {
                $this->phases()->create([
                    'type' => self::PLAYOFF_PHASE_TYPE,
                    'name' => self::BRACKET_ROUND_NAMES[$matches],
                    'order' => $order++,
                ]);
            }

            $firstRound = $this->playoffPhases()->first();

            foreach (array_chunk(self::seedingOrder($size), 2) as $position => [$seed1, $seed2]) {
                if ($seed2 <= count($seededPairIds)) {
                    $this->createBracketMatch($firstRound, $position, $pairs[$seededPairIds[$seed1 - 1]], $pairs[$seededPairIds[$seed2 - 1]]);
                }
            }

            $this->advanceBracket();
        });
    }

    /**
     * Crea los partidos de la ronda siguiente cuyas dos parejas ya se conocen (ganaron su cruce
     * o pasaron exentas). Idempotente: se llama cada vez que se confirma un resultado del cuadro.
     */
    public function advanceBracket(): void
    {
        $phases = $this->playoffPhases()->load('matches');

        for ($round = 0; $round < $phases->count() - 1; $round++) {
            $next = $phases[$round + 1];
            $taken = $next->matches->pluck('bracket_position')->all();

            for ($position = 0; $position < intdiv($this->bracketSize(), 2 ** ($round + 2)); $position++) {
                if (in_array($position, $taken, true)) {
                    continue;
                }

                $side1 = $this->slotWinner($phases, $round, $position * 2);
                $side2 = $this->slotWinner($phases, $round, $position * 2 + 1);

                if ($side1 === null || $side2 === null) {
                    continue;
                }

                try {
                    // Transacción propia (un savepoint si ya hay una abierta): en PostgreSQL, un
                    // choque con el índice único dejaría abortada la transacción de quien llama.
                    DB::transaction(fn () => $this->createBracketMatch($next, $position, $side1, $side2));
                } catch (UniqueConstraintViolationException) {
                    // Otro resultado confirmado a la vez ya creó este cruce.
                }
            }
        }
    }

    /**
     * El cuadro completo para pintarlo: cada ronda con todos sus huecos, los aún sin partido
     * con la pareja que ya se ha clasificado o el texto de quién llegará ("Ganador de
     * Semifinal 1"), las exentas, y el campeón si ya lo hay.
     *
     * @return array{size: int, champion: array{pair_id: int, name: string}|null, rounds: list<array<string, mixed>>}
     */
    public function playoffBracket(): array
    {
        $phases = $this->playoffPhases()->load([
            'matches.matchSets',
            'matches.side1Player1:id,name', 'matches.side1Player2:id,name',
            'matches.side2Player1:id,name', 'matches.side2Player2:id,name',
        ]);
        $size = $this->bracketSize();
        $seedOf = array_flip($this->seedList());
        $seedOrder = self::seedingOrder($size);
        $pairs = Pair::query()->whereKey($this->seedList())->with('player1:id,name', 'player2:id,name')->get()->keyBy('id');
        $previous = null;
        $rounds = [];

        foreach ($phases as $roundIndex => $phase) {
            $matches = $phase->matches->keyBy('bracket_position');
            $round = ['phase_id' => $phase->id, 'name' => $phase->name, 'matches' => []];

            for ($position = 0; $position < intdiv($size, 2 ** ($roundIndex + 1)); $position++) {
                $match = $matches[$position] ?? null;
                $isBye = $roundIndex === 0 && $match === null && $seedOrder[$position * 2 + 1] > count($this->seedList());

                $round['matches'][] = [
                    'position' => $position,
                    'match_id' => $match?->id,
                    'status' => $match?->status,
                    'winner_side' => $isBye ? 1 : ($match?->status === 'completed' ? $match->winner_side : null),
                    'retired_side' => $match?->retired_side,
                    'scheduled_at' => $match?->scheduled_at,
                    'score' => $match ? $this->bracketScore($match) : null,
                    'sides' => match (true) {
                        $match !== null => [
                            $this->bracketSide($match->sidePair(1), $seedOf),
                            $this->bracketSide($match->sidePair(2), $seedOf),
                        ],
                        $isBye => [
                            $this->bracketSide($pairs[$this->seedList()[$seedOrder[$position * 2] - 1]] ?? null, $seedOf),
                            ['placeholder' => 'Exenta'],
                        ],
                        default => [
                            $this->feederSide($previous, $position * 2),
                            $this->feederSide($previous, $position * 2 + 1),
                        ],
                    },
                ];
            }

            $rounds[] = $round;
            $previous = $round;
        }

        $final = end($rounds)['matches'][0] ?? null;
        $champion = $final && $final['winner_side'] ? $final['sides'][$final['winner_side'] - 1] : null;

        return [
            'size' => $size,
            'champion' => isset($champion['pair_id']) ? ['pair_id' => $champion['pair_id'], 'name' => $champion['name']] : null,
            'rounds' => $rounds,
        ];
    }

    /**
     * Que ningún partido de esas fases tenga resultado (propuesto o confirmado).
     *
     * @param  Collection<int, int>  $phaseIds
     *
     * @throws ValidationException
     */
    protected function ensureNoResults(Collection $phaseIds, string $errorKey, string $message): void
    {
        $hasResults = PadelMatch::query()->whereIn('phase_id', $phaseIds)->where('status', '!=', 'scheduled')->exists();

        if ($hasResults) {
            throw ValidationException::withMessages([$errorKey => [$message]]);
        }
    }

    /** Potencia de dos en la que caben `$pairs` parejas. */
    private static function bracketSizeFor(int $pairs): int
    {
        return max(2, 2 ** (int) ceil(log($pairs, 2)));
    }

    private function bracketSize(): int
    {
        return self::bracketSizeFor(count($this->seedList()));
    }

    /**
     * @return list<int>
     */
    private function seedList(): array
    {
        return array_values($this->bracket_seeds ?? []);
    }

    /**
     * Cabeza de serie de cada hueco de la primera ronda, de dos en dos: la 1 y la 2 solo pueden
     * cruzarse en la final, y las mejores se enfrentan a los huecos vacíos (exentas).
     *
     * @return list<int>
     */
    private static function seedingOrder(int $size): array
    {
        $order = [1, 2];

        while (count($order) < $size) {
            $slots = count($order) * 2;
            $order = collect($order)->flatMap(fn (int $seed) => [$seed, $slots + 1 - $seed])->all();
        }

        return $order;
    }

    /**
     * Quién sale de un hueco: el ganador de su partido o, en la primera ronda, la exenta.
     *
     * @param  Collection<int, Phase>  $phases
     */
    private function slotWinner(Collection $phases, int $round, int $position): ?Pair
    {
        if ($round === 0) {
            $order = self::seedingOrder($this->bracketSize());
            $seed1 = $order[$position * 2];
            $seed2 = $order[$position * 2 + 1];

            if ($seed2 > count($this->seedList())) {
                return Pair::find($this->seedList()[$seed1 - 1]);
            }
        }

        $match = $phases[$round]->matches->firstWhere('bracket_position', $position);

        return $match?->status === 'completed' ? $match->winningPair() : null;
    }

    private function createBracketMatch(Phase $phase, int $position, Pair $side1, Pair $side2): PadelMatch
    {
        return $phase->matches()->create([
            'bracket_position' => $position,
            'side1_player1_id' => $side1->player1_id,
            'side1_player2_id' => $side1->player2_id,
            'side2_player1_id' => $side2->player1_id,
            'side2_player2_id' => $side2->player2_id,
            'status' => 'scheduled',
        ]);
    }

    /**
     * @param  array<int, int>  $seedOf  id de pareja => posición en `bracket_seeds` (desde 0)
     * @return array{seed: int|null, pair_id: int|null, name: string}
     */
    private function bracketSide(?Pair $pair, array $seedOf): array
    {
        return [
            'seed' => $pair && isset($seedOf[$pair->id]) ? $seedOf[$pair->id] + 1 : null,
            'pair_id' => $pair?->id,
            'name' => $pair?->displayName() ?? 'Pareja desconocida',
        ];
    }

    /**
     * Hueco de un partido que aún no existe: si su cruce de origen ya tiene ganador (o es una
     * exenta), esa pareja; si no, "Ganador de …".
     *
     * @param  array<string, mixed>|null  $previousRound
     * @return array<string, mixed>
     */
    private function feederSide(?array $previousRound, int $feederPosition): array
    {
        $feeder = $previousRound['matches'][$feederPosition] ?? null;

        if ($feeder && $feeder['winner_side']) {
            return $feeder['sides'][$feeder['winner_side'] - 1];
        }

        $matchesInRound = count($previousRound['matches'] ?? []);
        $matchName = self::BRACKET_MATCH_NAMES[$matchesInRound] ?? 'la ronda anterior';
        $label = $matchesInRound > 1 ? "{$matchName} ".($feederPosition + 1) : $matchName;

        return ['placeholder' => "Ganador de {$label}"];
    }

    private function bracketScore(PadelMatch $match): ?string
    {
        $score = $match->matchSets->sortBy('set_number')
            ->map(fn (MatchSet $set) => "{$set->side1_games}-{$set->side2_games}")
            ->implode(' ');

        return $score === '' ? null : $score;
    }
}
