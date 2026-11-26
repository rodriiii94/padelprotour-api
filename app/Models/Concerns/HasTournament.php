<?php

namespace App\Models\Concerns;

use App\Models\Category;
use App\Models\PadelMatch;
use App\Models\Pair;
use App\Models\Phase;
use App\Models\Ranking;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cuadro de un torneo, en dos formatos:
 *  - `elimination`: eliminación directa desde la primera ronda.
 *  - `groups`: grupos de 3 o 4 parejas (todos contra todos) y, cuando se confirma el último
 *    partido de grupos, un cuadro final con las dos primeras de cada grupo.
 * Las cabezas de serie salen de un sorteo o del orden que fija el organizador.
 */
trait HasTournament
{
    public const TOURNAMENT_FORMATS = ['elimination', 'groups'];

    public const GROUP_PHASE_TYPE = 'group';

    /** Parejas de cada grupo que pasan al cuadro final. */
    private const QUALIFIERS_PER_GROUP = 2;

    /** Mínimo de parejas por formato. */
    private const TOURNAMENT_MIN_PAIRS = ['elimination' => 2, 'groups' => 4];

    /**
     * Genera el cuadro del torneo. `$seededPairIds` (orden manual) debe contener exactamente
     * las parejas confirmadas; con `null` se sortea.
     *
     * @param  list<int>|null  $seededPairIds
     *
     * @throws ValidationException
     */
    public function createTournament(string $format, ?array $seededPairIds): void
    {
        $isCircuit = $this->competition->isCircuit();

        if ($this->competition->type !== 'tournament' && ! $isCircuit) {
            throw ValidationException::withMessages(['tournament' => ['El cuadro es para torneos; en las ligas se usa el calendario y el playoff.']]);
        }

        if ($isCircuit && ($format !== 'elimination' || $seededPairIds !== null)) {
            throw ValidationException::withMessages(['format' => ['Los torneos de un circuito se juegan con un cuadro de eliminación sorteado.']]);
        }

        if ($this->phases()->exists()) {
            throw ValidationException::withMessages(['tournament' => ['Esta categoría ya tiene cuadro.']]);
        }

        $confirmed = $this->registrations()->where('status', 'confirmed')->whereNotNull('pair_id')->orderBy('id')->pluck('pair_id');
        $minimum = $isCircuit ? self::CIRCUIT_MIN_PAIRS : self::TOURNAMENT_MIN_PAIRS[$format];

        if ($confirmed->count() < $minimum || $confirmed->count() > self::BRACKET_MAX_PAIRS) {
            throw ValidationException::withMessages(['format' => [
                $isCircuit
                    ? "El torneo necesita entre {$minimum} y ".self::BRACKET_MAX_PAIRS." parejas confirmadas (hay {$confirmed->count()})."
                    : ($format === 'groups'
                    ? "La fase de grupos necesita entre {$minimum} y ".self::BRACKET_MAX_PAIRS." parejas confirmadas (hay {$confirmed->count()})."
                    : "La eliminación directa necesita entre {$minimum} y ".self::BRACKET_MAX_PAIRS." parejas confirmadas (hay {$confirmed->count()})."),
            ]]);
        }

        if ($seededPairIds !== null) {
            $isEveryConfirmedPairOnce = count($seededPairIds) === $confirmed->count()
                && count(array_unique($seededPairIds)) === count($seededPairIds)
                && collect($seededPairIds)->diff($confirmed)->isEmpty();

            if (! $isEveryConfirmedPairOnce) {
                throw ValidationException::withMessages(['pair_ids' => ['El orden debe incluir cada pareja confirmada una sola vez.']]);
            }
        }

        $seeds = array_values($seededPairIds ?? $confirmed->shuffle()->all());

        DB::transaction(function () use ($format, $seeds): void {
            $this->forceFill(['tournament_format' => $format, 'draw_seeds' => $seeds])->save();

            if ($format === 'elimination') {
                $this->createBracket($seeds);
            } else {
                $this->createGroups($seeds);
            }
        });
    }

    /**
     * Deshace el sorteo mientras ningún partido tenga resultado.
     *
     * @throws ValidationException
     */
    public function deleteTournament(): void
    {
        $phaseIds = $this->phases()->pluck('id');
        $this->ensureNoResults($phaseIds, 'tournament', 'El torneo ya tiene resultados: no se puede deshacer el sorteo.');

        DB::transaction(function () use ($phaseIds): void {
            Phase::query()->whereKey($phaseIds)->delete();
            $this->forceFill(['tournament_format' => null, 'bracket_seeds' => null, 'draw_seeds' => null])->save();
        });
    }

    /**
     * Si ya se han jugado todos los partidos de grupos, crea el cuadro final con las
     * clasificadas. Bloquea la categoría para que dos resultados confirmados a la vez no lo
     * creen dos veces.
     */
    public function advanceTournament(): void
    {
        if ($this->tournament_format !== 'groups') {
            return;
        }

        DB::transaction(function (): void {
            $category = Category::query()->lockForUpdate()->find($this->id);
            $groups = $category->groupPhases()->load('matches.matchSets');

            if ($category->hasPlayoff() || $groups->flatMap->matches->contains(fn (PadelMatch $match) => $match->status !== 'completed')) {
                return;
            }

            $tables = $groups->map(fn (Phase $group) => Arr::pluck($category->groupStandings($group), 'id'));
            $category->createBracket($category->crossedQualifierSeeds($tables->all()));
        });
    }

    /**
     * Resumen del torneo: la tabla de cada grupo (marcando las que pasan) y el cuadro final
     * si ya existe.
     *
     * @return array{format: string|null, groups: list<array<string, mixed>>, bracket: array<string, mixed>|null}
     */
    public function tournamentOverview(): array
    {
        $groups = $this->groupPhases()->load('matches.matchSets');
        $pairIds = $groups->flatMap->matches->flatMap(fn (PadelMatch $match) => [$match->sidePair(1)?->id, $match->sidePair(2)?->id])->filter()->unique();
        $pairs = Pair::query()->whereKey($pairIds)->with('player1:id,name', 'player2:id,name')->get()->keyBy('id');

        return [
            'format' => $this->tournament_format,
            'groups' => $groups->map(fn (Phase $group) => [
                'phase_id' => $group->id,
                'name' => $group->name,
                'standings' => collect($this->groupStandings($group))->values()->map(fn (array $row, int $index) => [
                    'position' => $index + 1,
                    'pair_id' => $row['id'],
                    'name' => $pairs->get($row['id'])?->displayName() ?? 'Pareja desconocida',
                    'pair_name' => $pairs->get($row['id'])?->name,
                    'players' => array_values(array_filter([
                        $pairs->get($row['id'])?->player1?->name,
                        $pairs->get($row['id'])?->player2?->name,
                    ])),
                    ...Arr::except($row, 'id'),
                    'qualifies' => $index < self::QUALIFIERS_PER_GROUP,
                ])->all(),
            ])->values()->all(),
            'bracket' => $this->hasPlayoff() ? $this->playoffBracket() : null,
        ];
    }

    /**
     * @return Collection<int, Phase>
     */
    public function groupPhases(): Collection
    {
        return $this->phases()->where('type', self::GROUP_PHASE_TYPE)->orderBy('order')->get();
    }

    /**
     * Grupos de 3 o 4 parejas, repartidas en serpentina por cabeza de serie (1→A, 2→B, …,
     * y de vuelta) para que los grupos queden equilibrados. Cada grupo es una fase con todos
     * sus partidos (todos contra todos).
     *
     * @param  list<int>  $seeds
     */
    private function createGroups(array $seeds): void
    {
        $count = count($seeds);
        $groupCount = (int) ceil($count / 4);

        if ($count < $groupCount * 3) {
            $groupCount = intdiv($count, 3);
        }

        $members = array_fill(0, $groupCount, []);

        foreach ($seeds as $index => $pairId) {
            $row = intdiv($index, $groupCount);
            $column = $index % $groupCount;
            $members[$row % 2 === 0 ? $column : $groupCount - 1 - $column][] = $pairId;
        }

        $pairs = Pair::query()->whereKey($seeds)->get()->keyBy('id');

        foreach ($members as $index => $pairIds) {
            $group = $this->phases()->create([
                'type' => self::GROUP_PHASE_TYPE,
                'name' => 'Grupo '.chr(ord('A') + $index),
                'order' => $index + 1,
            ]);

            foreach (Phase::roundRobinRounds($pairIds) as $round) {
                foreach ($round as [$side1, $side2]) {
                    if ($side1 === null || $side2 === null) {
                        continue;
                    }

                    $group->matches()->create([
                        'side1_player1_id' => $pairs[$side1]->player1_id,
                        'side1_player2_id' => $pairs[$side1]->player2_id,
                        'side2_player1_id' => $pairs[$side2]->player1_id,
                        'side2_player2_id' => $pairs[$side2]->player2_id,
                        'status' => 'scheduled',
                    ]);
                }
            }
        }
    }

    /**
     * Tabla de un grupo con los mismos desempates que la clasificación de una liga.
     *
     * @return list<array<string, int>>
     */
    private function groupStandings(Phase $group): array
    {
        // En el orden del sorteo: si dos parejas están totalmente igualadas (p. ej. antes de
        // jugar), va delante la mejor cabeza de serie.
        $seedOrder = array_flip($this->draw_seeds ?? []);
        $members = $group->matches
            ->flatMap(fn (PadelMatch $match) => [$match->sidePair(1)?->id, $match->sidePair(2)?->id])
            ->filter()->unique()
            ->sortBy(fn (int $pairId) => $seedOrder[$pairId] ?? PHP_INT_MAX)
            ->values()->all();

        return Ranking::standings($group->matches->where('status', 'completed'), $members, false);
    }

    /**
     * Cabezas de serie del cuadro final: primero las ganadoras de grupo (A1, B1, …) y luego
     * las segundas, en el orden que evite que dos parejas del mismo grupo se crucen en la
     * primera ronda.
     *
     * @param  list<list<int>>  $tables  pareja ids de cada grupo, ya ordenadas
     * @return list<int>
     */
    private function crossedQualifierSeeds(array $tables): array
    {
        $winners = array_map(fn (array $table) => $table[0], $tables);
        $groups = array_keys($tables);
        $candidates = [];

        foreach ([$groups, array_reverse($groups)] as $direction) {
            foreach (array_keys($direction) as $shift) {
                $candidates[] = [...array_slice($direction, $shift), ...array_slice($direction, 0, $shift)];
            }
        }

        $seedGroups = fn (array $runnersOrder) => [...$groups, ...$runnersOrder];
        $order = self::seedingOrder(self::bracketSizeFor(count($tables) * self::QUALIFIERS_PER_GROUP));
        $clashes = function (array $runnersOrder) use ($order, $seedGroups): bool {
            $groupOfSeed = $seedGroups($runnersOrder);

            foreach (array_chunk($order, 2) as [$a, $b]) {
                if (isset($groupOfSeed[$a - 1], $groupOfSeed[$b - 1]) && $groupOfSeed[$a - 1] === $groupOfSeed[$b - 1]) {
                    return true;
                }
            }

            return false;
        };

        $runnersOrder = collect($candidates)->first(fn (array $candidate) => ! $clashes($candidate)) ?? $groups;

        return [...$winners, ...array_map(fn (int $group) => $tables[$group][1], $runnersOrder)];
    }
}
