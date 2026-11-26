<?php

namespace App\Models\Concerns;

use App\Models\Category;
use App\Models\PadelMatch;
use App\Models\Pair;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Un torneo de un circuito: inscripción por parejas hasta la fecha límite (el compañero acepta
 * la invitación), cuadro de eliminación sorteado y puntos para cada jugador según la ronda a la
 * que llega su pareja.
 */
trait HasCircuitEvent
{
    public const CIRCUIT_TIERS = ['regular', 'major', 'final'];

    public const CIRCUIT_FINAL_TIER = 'final';

    /** Puestos de la clasificación que pueden inscribirse en la Master Final si no se indica otra cosa. */
    public const DEFAULT_FINAL_QUALIFIERS = 16;

    /** Mínimo de parejas para sortear el cuadro de un torneo. */
    public const CIRCUIT_MIN_PAIRS = 4;

    private const CIRCUIT_TIER_MULTIPLIERS = ['regular' => 1, 'major' => 2, 'final' => 2];

    /** Clave de la tabla de puntos según los partidos de la ronda (antes de octavos: participación). */
    private const CIRCUIT_ROUND_KEYS = [1 => 'final', 2 => 'semifinal', 4 => 'quarterfinal', 8 => 'round_of_16'];

    public function isCircuitEvent(): bool
    {
        return $this->circuit_tier !== null;
    }

    public function isRegistrationOpen(): bool
    {
        return ! $this->registration_closes_at?->isPast() && ! $this->phases()->exists();
    }

    /** Ya se ha confirmado el resultado de la final del cuadro. */
    public function isFinished(): bool
    {
        return $this->bracketChampion() !== null;
    }

    /**
     * Estado del torneo para listarlo en el circuito.
     *
     * @return array<string, mixed>
     */
    public function circuitSummary(): array
    {
        $champion = $this->bracketChampion();

        return [
            'id' => $this->id,
            'name' => $this->name,
            'circuit_tier' => $this->circuit_tier,
            'registration_closes_at' => $this->registration_closes_at,
            'final_qualifiers' => $this->final_qualifiers,
            'status' => match (true) {
                $champion !== null => 'finished',
                $this->phases()->exists() => 'in_play',
                (bool) $this->registration_closes_at?->isPast() => 'registration_closed',
                default => 'registration_open',
            },
            'confirmed_pairs' => $this->registrations()->where('status', 'confirmed')->count(),
            'champion' => $champion?->displayName(),
        ];
    }

    /**
     * Inscribe a `$player` con `$partner`. Si lo hace el organizador queda confirmada; si no,
     * pendiente hasta que el compañero la acepte. Se reutiliza la pareja si ya existía.
     *
     * @throws ValidationException
     */
    public function enterCircuitPair(User $by, User $player, User $partner): Registration
    {
        if ($this->competition->cancelled_at !== null) {
            throw ValidationException::withMessages(['registration' => ['Esta competición ha sido cancelada.']]);
        }

        if (! $this->isRegistrationOpen()) {
            throw ValidationException::withMessages(['registration' => ['La inscripción de este torneo está cerrada.']]);
        }

        if ($player->is($partner)) {
            throw ValidationException::withMessages(['partner_id' => ['Elige a otro jugador como compañero.']]);
        }

        return DB::transaction(function () use ($by, $player, $partner): Registration {
            // Bloquea el torneo: dos inscripciones a la vez no pueden meter al mismo jugador dos veces.
            Category::query()->lockForUpdate()->find($this->id);

            $this->ensureCanEnter($player, 'player_id');
            $this->ensureCanEnter($partner, 'partner_id');

            $pair = Pair::forPlayers($player->id, $partner->id)
                ?? Pair::create(['player1_id' => $player->id, 'player2_id' => $partner->id]);

            return $this->registrations()->create([
                'pair_id' => $pair->id,
                'status' => $by->id === $this->competition->organizer_id ? 'confirmed' : 'pending',
                'registered_by' => $by->id,
            ]);
        });
    }

    /**
     * Puntos de cada jugador en este torneo con la tabla dada: los de la ronda más lejana a la
     * que ha llegado su pareja. Ganar un partido (o pasar exenta) ya cuenta como llegar a la
     * ronda siguiente, aunque aún no se conozca al rival.
     *
     * @param  array<string, int>  $table
     * @return array<int, array{points: int, result: string}> por id de jugador
     */
    public function circuitResults(array $table): array
    {
        $rounds = $this->playoffPhases()->load('matches');

        if ($rounds->isEmpty()) {
            return [];
        }

        $pairs = Pair::query()->whereKey($this->seedList())->get();
        $keyOf = fn (?int $a, ?int $b) => min($a, $b).'-'.max($a, $b);
        $playsFirstRound = $rounds[0]->matches->flatMap(fn (PadelMatch $match) => [
            $keyOf($match->side1_player1_id, $match->side1_player2_id),
            $keyOf($match->side2_player1_id, $match->side2_player2_id),
        ])->flip();
        $lastRound = $rounds->count() - 1;
        $reached = $pairs->mapWithKeys(fn (Pair $pair) => [
            $keyOf($pair->player1_id, $pair->player2_id) => $playsFirstRound->has($keyOf($pair->player1_id, $pair->player2_id)) ? 0 : min(1, $lastRound),
        ])->all();
        $champion = null;

        foreach ($rounds as $round => $phase) {
            foreach ($phase->matches as $match) {
                $sides = [1 => $keyOf($match->side1_player1_id, $match->side1_player2_id), 2 => $keyOf($match->side2_player1_id, $match->side2_player2_id)];

                foreach ($sides as $key) {
                    $reached[$key] = max($reached[$key] ?? 0, $round);
                }

                if ($match->status !== 'completed' || ! $match->winner_side) {
                    continue;
                }

                $winner = $sides[$match->winner_side];

                if ($round === $lastRound) {
                    $champion = $winner;
                } else {
                    $reached[$winner] = max($reached[$winner], $round + 1);
                }
            }
        }

        $multiplier = self::CIRCUIT_TIER_MULTIPLIERS[$this->circuit_tier] ?? 1;
        $results = [];

        foreach ($reached as $key => $round) {
            $result = $key === $champion
                ? 'champion'
                : (self::CIRCUIT_ROUND_KEYS[intdiv($this->bracketSize(), 2 ** ($round + 1))] ?? 'participation');

            foreach (explode('-', $key) as $playerId) {
                $results[(int) $playerId] = ['points' => $table[$result] * $multiplier, 'result' => $result];
            }
        }

        return $results;
    }

    /**
     * Que el jugador no esté ya en otra pareja de este torneo y, en la Master Final, que esté
     * entre los clasificados.
     *
     * @throws ValidationException
     */
    private function ensureCanEnter(User $player, string $field): void
    {
        $alreadyIn = $this->registrations()
            ->where('status', '!=', 'rejected')
            ->whereHas('pair', fn ($query) => $query->where('player1_id', $player->id)->orWhere('player2_id', $player->id))
            ->exists();

        if ($alreadyIn) {
            throw ValidationException::withMessages([$field => ["{$player->name} ya está inscrito en este torneo."]]);
        }

        if ($this->circuit_tier !== self::CIRCUIT_FINAL_TIER) {
            return;
        }

        $places = $this->final_qualifiers ?? self::DEFAULT_FINAL_QUALIFIERS;

        if (! in_array($player->id, $this->competition->circuitQualifierIds($places), true)) {
            throw ValidationException::withMessages([$field => ["{$player->name} no está entre los {$places} primeros de la clasificación."]]);
        }
    }

    /** La pareja que ganó la final del cuadro, si ya se ha jugado. */
    private function bracketChampion(): ?Pair
    {
        $final = $this->playoffPhases()->last()?->matches()->first();

        return $final?->status === 'completed' ? $final->winningPair() : null;
    }
}
