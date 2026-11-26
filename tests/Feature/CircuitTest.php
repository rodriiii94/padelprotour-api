<?php

use App\Models\Category;
use App\Models\Competition;
use App\Models\PadelMatch;
use App\Models\Pair;
use App\Models\Registration;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

/** @return array{organizer: User, circuit: Competition} */
function newCircuit(array $attributes = []): array
{
    $organizer = User::factory()->create();
    $circuit = Competition::factory()->create(['organizer_id' => $organizer->id, 'type' => 'circuit', 'registration_closes_at' => null, ...$attributes]);

    return compact('organizer', 'circuit');
}

function circuitEvent(Competition $circuit, string $tier = 'regular', array $attributes = []): Category
{
    return Category::factory()->create([
        'competition_id' => $circuit->id,
        'registration_mode' => null,
        'circuit_tier' => $tier,
        'registration_closes_at' => now()->addWeek(),
        ...$attributes,
    ]);
}

/**
 * Inscribe `$count` parejas nuevas confirmadas en la prueba.
 *
 * @return list<Pair>
 */
function enterPairs(Category $event, int $count): array
{
    $pairs = Pair::factory()->count($count)->create()->all();

    foreach ($pairs as $pair) {
        Registration::factory()->create(['category_id' => $event->id, 'pair_id' => $pair->id, 'status' => 'confirmed']);
    }

    return $pairs;
}

/** @param  list<Pair>  $pairs */
function enterExistingPairs(Category $event, array $pairs): void
{
    foreach ($pairs as $pair) {
        Registration::factory()->create(['category_id' => $event->id, 'pair_id' => $pair->id, 'status' => 'confirmed']);
    }
}

function drawEvent(Category $event): void
{
    $event->createTournament('elimination', null);
}

/**
 * Juega todo el cuadro: en cada partido gana la pareja que va antes en `$strength` (la 1ª es
 * la campeona).
 *
 * @param  list<Pair>  $strength
 */
function playOutEvent(Category $event, array $strength): void
{
    $rank = array_flip(array_map(fn (Pair $pair) => $pair->id, $strength));

    foreach ($event->fresh()->playoffPhases() as $round) {
        foreach ($round->fresh()->matches as $match) {
            $winner = $rank[$match->sidePair(1)->id] < $rank[$match->sidePair(2)->id] ? 1 : 2;
            winMatch($match, $winner);
        }
    }
}

function winMatch(PadelMatch $match, int $winnerSide): void
{
    $match->matchSets()->createMany($winnerSide === 1
        ? [['set_number' => 1, 'side1_games' => 6, 'side2_games' => 2], ['set_number' => 2, 'side1_games' => 6, 'side2_games' => 3]]
        : [['set_number' => 1, 'side1_games' => 2, 'side2_games' => 6], ['set_number' => 2, 'side1_games' => 3, 'side2_games' => 6]]);
    $match->forceFill(['status' => 'completed', 'winner_side' => $winnerSide])->save();
}

/** @return array<int, array<string, mixed>> fila de la clasificación por id de jugador */
function circuitStandings(Competition $circuit, User $viewer): array
{
    Sanctum::actingAs($viewer);

    return collect(getJson("/api/competitions/{$circuit->id}/circuit")->assertOk()->json('standings'))
        ->keyBy('player.id')->all();
}

describe('setup', function () {
    test('a circuit comes with the default points table', function () {
        Sanctum::actingAs(User::factory()->create());

        $response = postJson('/api/competitions', ['type' => 'circuit', 'name' => 'Circuito de invierno'])->assertCreated();
        $circuit = Competition::find($response->json('id'));

        expect($circuit->circuitPoints())->toBe([
            'champion' => 100, 'final' => 60, 'semifinal' => 35, 'quarterfinal' => 20, 'round_of_16' => 10, 'participation' => 5,
        ]);
    });

    test('the organizer can change the points table', function () {
        ['organizer' => $organizer, 'circuit' => $circuit] = newCircuit();
        Sanctum::actingAs($organizer);

        $points = ['champion' => 200, 'final' => 120, 'semifinal' => 70, 'quarterfinal' => 40, 'round_of_16' => 20, 'participation' => 0];
        putJson("/api/competitions/{$circuit->id}", ['circuit_points' => $points])->assertOk();

        expect($circuit->fresh()->circuitPoints())->toBe($points);
    });

    test('the points table needs every round', function () {
        ['organizer' => $organizer, 'circuit' => $circuit] = newCircuit();
        Sanctum::actingAs($organizer);

        putJson("/api/competitions/{$circuit->id}", ['circuit_points' => ['champion' => 100]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('circuit_points.final');
    });

    test('an event needs a tier and a registration deadline', function () {
        ['organizer' => $organizer, 'circuit' => $circuit] = newCircuit();
        Sanctum::actingAs($organizer);

        postJson("/api/competitions/{$circuit->id}/categories", ['name' => 'Prueba 1'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['circuit_tier', 'registration_closes_at']);

        postJson("/api/competitions/{$circuit->id}/categories", [
            'name' => 'Prueba 1', 'circuit_tier' => 'major', 'registration_closes_at' => now()->addWeek()->toIso8601String(),
        ])->assertCreated()->assertJsonPath('circuit_tier', 'major');
    });

    test('the master final waits until every event has a champion', function () {
        ['organizer' => $organizer, 'circuit' => $circuit] = newCircuit();
        $event = circuitEvent($circuit);
        Sanctum::actingAs($organizer);
        $final = ['name' => 'Master Final', 'circuit_tier' => 'final', 'registration_closes_at' => now()->addWeek()->toIso8601String()];

        postJson("/api/competitions/{$circuit->id}/categories", $final)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('circuit_tier');

        $pairs = enterPairs($event, 4);
        drawEvent($event);
        playOutEvent($event, $pairs);

        postJson("/api/competitions/{$circuit->id}/categories", $final)
            ->assertCreated()
            ->assertJsonPath('final_qualifiers', 16);
    });

    test('a circuit draw is always a random knockout', function () {
        ['organizer' => $organizer, 'circuit' => $circuit] = newCircuit();
        $event = circuitEvent($circuit);
        enterPairs($event, 6);
        Sanctum::actingAs($organizer);

        postJson("/api/categories/{$event->id}/tournament", ['format' => 'groups', 'seeding' => 'draw'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('format');

        postJson("/api/categories/{$event->id}/tournament", ['format' => 'elimination', 'seeding' => 'manual', 'pair_ids' => []])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('seeding');

        postJson("/api/categories/{$event->id}/tournament", ['format' => 'elimination', 'seeding' => 'draw'])->assertCreated();
        expect($event->fresh()->playoffPhases()->pluck('name')->all())->toBe(['Cuartos de final', 'Semifinales', 'Final']);
    });

    test('a circuit draw needs at least four pairs', function () {
        ['organizer' => $organizer, 'circuit' => $circuit] = newCircuit();
        $event = circuitEvent($circuit);
        enterPairs($event, 3);
        Sanctum::actingAs($organizer);

        postJson("/api/categories/{$event->id}/tournament", ['format' => 'elimination', 'seeding' => 'draw'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('format');
    });
});

describe('registration', function () {
    test('a player enters with a partner, who has to accept', function () {
        ['circuit' => $circuit] = newCircuit();
        $event = circuitEvent($circuit);
        [$player, $partner] = User::factory()->count(2)->create();

        Sanctum::actingAs($player);
        $id = postJson("/api/categories/{$event->id}/circuit-registrations", ['partner_id' => $partner->id])
            ->assertCreated()
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('registered_by', $player->id)
            ->json('id');

        postJson("/api/registrations/{$id}/accept")->assertForbidden();

        Sanctum::actingAs($partner);
        postJson("/api/registrations/{$id}/accept")->assertOk()->assertJsonPath('status', 'confirmed');

        $pair = Registration::find($id)->pair;
        expect([$pair->player1_id, $pair->player2_id])->toEqualCanonicalizing([$player->id, $partner->id]);
    });

    test('playing with another partner reuses or creates the pair for that event only', function () {
        ['circuit' => $circuit] = newCircuit();
        $first = circuitEvent($circuit);
        $second = circuitEvent($circuit);
        [$player, $usual, $standIn] = User::factory()->count(3)->create();
        Sanctum::actingAs($player);

        postJson("/api/categories/{$first->id}/circuit-registrations", ['partner_id' => $usual->id])->assertCreated();
        postJson("/api/categories/{$second->id}/circuit-registrations", ['partner_id' => $standIn->id])->assertCreated();

        expect(Pair::forPlayers($player->id, $usual->id))->not->toBeNull()
            ->and(Pair::forPlayers($player->id, $standIn->id))->not->toBeNull();
    });

    test('a player can only be in one pair per event', function () {
        ['circuit' => $circuit] = newCircuit();
        $event = circuitEvent($circuit);
        [$player, $partner, $other] = User::factory()->count(3)->create();

        Sanctum::actingAs($player);
        postJson("/api/categories/{$event->id}/circuit-registrations", ['partner_id' => $partner->id])->assertCreated();

        Sanctum::actingAs($other);
        postJson("/api/categories/{$event->id}/circuit-registrations", ['partner_id' => $partner->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('partner_id');
    });

    test('nobody can enter once the deadline has passed or the draw is made', function () {
        ['organizer' => $organizer, 'circuit' => $circuit] = newCircuit();
        $closed = circuitEvent($circuit, attributes: ['registration_closes_at' => now()->subMinute()]);
        $drawn = circuitEvent($circuit);
        enterPairs($drawn, 4);
        drawEvent($drawn);
        [$player, $partner] = User::factory()->count(2)->create();
        Sanctum::actingAs($player);

        postJson("/api/categories/{$closed->id}/circuit-registrations", ['partner_id' => $partner->id])
            ->assertUnprocessable()->assertJsonValidationErrors('registration');
        postJson("/api/categories/{$drawn->id}/circuit-registrations", ['partner_id' => $partner->id])
            ->assertUnprocessable()->assertJsonValidationErrors('registration');
    });

    test('every entry of a full draw comes in one page', function () {
        ['organizer' => $organizer, 'circuit' => $circuit] = newCircuit();
        $event = circuitEvent($circuit);
        enterPairs($event, 32);
        Sanctum::actingAs($organizer);

        getJson("/api/categories/{$event->id}/registrations")->assertOk()->assertJsonCount(32, 'data');
    });

    test('the organizer can enter any two players, already confirmed', function () {
        ['organizer' => $organizer, 'circuit' => $circuit] = newCircuit();
        $event = circuitEvent($circuit);
        [$a, $b] = User::factory()->count(2)->create();

        Sanctum::actingAs($a);
        postJson("/api/categories/{$event->id}/circuit-registrations", ['player_id' => $b->id, 'partner_id' => User::factory()->create()->id])
            ->assertForbidden();

        Sanctum::actingAs($organizer);
        postJson("/api/categories/{$event->id}/circuit-registrations", ['player_id' => $a->id, 'partner_id' => $b->id])
            ->assertCreated()
            ->assertJsonPath('status', 'confirmed');
    });

    test('a confirmed pair can withdraw until the draw', function () {
        ['circuit' => $circuit] = newCircuit();
        $event = circuitEvent($circuit);
        [$pair] = enterPairs($event, 4);
        $registration = Registration::where('pair_id', $pair->id)->first();
        Sanctum::actingAs($pair->player2);

        drawEvent($event);
        deleteJson("/api/registrations/{$registration->id}")->assertForbidden();

        $event->deleteTournament();
        deleteJson("/api/registrations/{$registration->id}")->assertNoContent();
    });

    test('only the top of the ranking can enter the master final', function () {
        ['circuit' => $circuit] = newCircuit();
        $event = circuitEvent($circuit);
        $pairs = enterPairs($event, 4);
        drawEvent($event);
        playOutEvent($event, $pairs);
        // Con 4 plazas solo entran los campeones (100) y los finalistas (60), no los semifinalistas (35).
        $final = circuitEvent($circuit, 'final', ['final_qualifiers' => 4]);
        $title = $event->fresh()->playoffPhases()->last()->matches()->first();
        $finalist = $title->sidePair(1)->is($pairs[0]) ? $title->sidePair(2) : $title->sidePair(1);
        $semifinalist = collect($pairs)->first(fn (Pair $pair) => ! $pair->is($pairs[0]) && ! $pair->is($finalist));

        Sanctum::actingAs($pairs[0]->player1);
        postJson("/api/categories/{$final->id}/circuit-registrations", ['partner_id' => $semifinalist->player1_id])
            ->assertUnprocessable()->assertJsonValidationErrors('partner_id');
        postJson("/api/categories/{$final->id}/circuit-registrations", ['partner_id' => $finalist->player1_id])
            ->assertCreated();
    });

    test('raising the master final places lets the next players in', function () {
        ['organizer' => $organizer, 'circuit' => $circuit] = newCircuit();
        $event = circuitEvent($circuit);
        $pairs = enterPairs($event, 4);
        drawEvent($event);
        playOutEvent($event, $pairs);
        $final = circuitEvent($circuit, 'final', ['final_qualifiers' => 2]);
        Sanctum::actingAs($organizer);

        postJson("/api/categories/{$final->id}/circuit-registrations", ['player_id' => $pairs[0]->player1_id, 'partner_id' => $pairs[1]->player1_id])
            ->assertUnprocessable();

        putJson("/api/categories/{$final->id}", ['final_qualifiers' => 8])->assertOk();

        postJson("/api/categories/{$final->id}/circuit-registrations", ['player_id' => $pairs[0]->player1_id, 'partner_id' => $pairs[1]->player1_id])
            ->assertCreated();
    });
});

describe('points and standings', function () {
    test('each player scores the points of the furthest round reached', function () {
        ['organizer' => $organizer, 'circuit' => $circuit] = newCircuit();
        $event = circuitEvent($circuit);
        $pairs = enterPairs($event, 8);
        drawEvent($event);
        playOutEvent($event, $pairs);

        $standings = circuitStandings($circuit, $organizer);
        $points = collect($standings)->pluck('points')->sortDesc()->values()->all();

        expect($standings)->toHaveCount(16)
            ->and($points)->toBe([100, 100, 60, 60, 35, 35, 35, 35, 20, 20, 20, 20, 20, 20, 20, 20])
            ->and($standings[$pairs[0]->player1_id]['points'])->toBe(100)
            ->and($standings[$pairs[0]->player1_id]['won'])->toBe(1)
            ->and($standings[$pairs[0]->player1_id]['position'])->toBeIn([1, 2]);
    });

    test('early rounds of a big draw score participation points and a bye counts as reaching the next round', function () {
        ['organizer' => $organizer, 'circuit' => $circuit] = newCircuit();
        $event = circuitEvent($circuit);
        $pairs = enterPairs($event, 17);
        drawEvent($event);
        playOutEvent($event, $pairs);

        $points = collect(circuitStandings($circuit, $organizer))->pluck('points')->countBy()->sortKeys()->all();

        // Cuadro de 32 con 17 parejas: 15 exentas pasan a octavos y solo una pierde en dieciseisavos.
        expect($points)->toBe([5 => 2, 10 => 16, 20 => 8, 35 => 4, 60 => 2, 100 => 2]);
    });

    test('a major is worth double and points add up across events', function () {
        ['organizer' => $organizer, 'circuit' => $circuit] = newCircuit();
        $regular = circuitEvent($circuit);
        $major = circuitEvent($circuit, 'major');
        $pairs = Pair::factory()->count(4)->create()->all();
        enterExistingPairs($regular, $pairs);
        enterExistingPairs($major, $pairs);
        drawEvent($regular);
        drawEvent($major);
        playOutEvent($regular, $pairs);
        playOutEvent($major, $pairs);

        $champion = circuitStandings($circuit, $organizer)[$pairs[0]->player1_id];

        expect($champion['points'])->toBe(300)
            ->and($champion['played'])->toBe(2)
            ->and($champion['won'])->toBe(2)
            ->and($champion['position'])->toBeIn([1, 2]) // empata con su compañero: decide el nombre
            ->and(collect($champion['results'])->pluck('points')->all())->toEqualCanonicalizing([100, 200]);
    });

    test('ties go to the player with more event wins', function () {
        // Todas las rondas valen lo mismo: dos campeones distintos empatan a puntos con quien no ganó nada.
        ['organizer' => $organizer, 'circuit' => $circuit] = newCircuit([
            'circuit_points' => ['champion' => 50, 'final' => 50, 'semifinal' => 50, 'quarterfinal' => 50, 'round_of_16' => 50, 'participation' => 50],
        ]);
        $first = circuitEvent($circuit);
        $second = circuitEvent($circuit);
        $pairs = Pair::factory()->count(4)->create()->all();
        enterExistingPairs($first, $pairs);
        enterExistingPairs($second, $pairs);
        drawEvent($first);
        drawEvent($second);
        playOutEvent($first, $pairs);
        playOutEvent($second, [$pairs[1], $pairs[2], $pairs[3], $pairs[0]]);

        $byPosition = collect(circuitStandings($circuit, $organizer))->sortBy('position')->values();

        expect($byPosition->pluck('points')->unique()->all())->toBe([100])
            ->and($byPosition->pluck('won')->all())->toBe([1, 1, 1, 1, 0, 0, 0, 0]);
    });

    test('changing the points table updates the standings', function () {
        ['organizer' => $organizer, 'circuit' => $circuit] = newCircuit();
        $event = circuitEvent($circuit);
        $pairs = enterPairs($event, 4);
        drawEvent($event);
        playOutEvent($event, $pairs);

        $circuit->update(['circuit_points' => [...$circuit->circuitPoints(), 'champion' => 250]]);

        expect(circuitStandings($circuit, $organizer)[$pairs[0]->player1_id]['points'])->toBe(250);
    });

    test('the circuit lists each event with its status', function () {
        ['organizer' => $organizer, 'circuit' => $circuit] = newCircuit();
        $open = circuitEvent($circuit);
        $closed = circuitEvent($circuit, attributes: ['registration_closes_at' => now()->subDay()]);
        $playing = circuitEvent($circuit);
        enterPairs($playing, 4);
        drawEvent($playing);
        $finished = circuitEvent($circuit);
        $pairs = enterPairs($finished, 4);
        drawEvent($finished);
        playOutEvent($finished, $pairs);
        Sanctum::actingAs($organizer);

        $events = collect(getJson("/api/competitions/{$circuit->id}/circuit")->assertOk()->json('events'))->keyBy('id');

        expect($events[$open->id]['status'])->toBe('registration_open')
            ->and($events[$closed->id]['status'])->toBe('registration_closed')
            ->and($events[$playing->id]['status'])->toBe('in_play')
            ->and($events[$finished->id]['status'])->toBe('finished')
            ->and($events[$finished->id]['champion'])->toBe($pairs[0]->displayName())
            ->and($events[$playing->id]['confirmed_pairs'])->toBe(4);
    });
});

describe('retirement', function () {
    test('the organizer can retire a pair: the rival advances and the retired pair keeps its points', function () {
        ['organizer' => $organizer, 'circuit' => $circuit] = newCircuit();
        $event = circuitEvent($circuit);
        enterPairs($event, 4);
        drawEvent($event);
        $match = $event->playoffPhases()->first()->matches()->first();
        $retiredPlayer = $match->side1Player1;

        Sanctum::actingAs($match->side2Player1);
        postJson("/api/matches/{$match->id}/retirement", ['side' => 1])->assertForbidden();

        Sanctum::actingAs($organizer);
        postJson("/api/matches/{$match->id}/retirement", ['side' => 1])
            ->assertOk()
            ->assertJsonPath('status', 'completed')
            ->assertJsonPath('winner_side', 2)
            ->assertJsonPath('retired_side', 1);

        $bracketSlot = collect($event->fresh()->playoffBracket()['rounds'][0]['matches'])->firstWhere('match_id', $match->id);
        expect($bracketSlot['retired_side'])->toBe(1)
            ->and($bracketSlot['score'])->toBeNull()
            ->and(circuitStandings($circuit, $organizer)[$retiredPlayer->id]['points'])->toBe(35);

        $otherSemifinal = $event->playoffPhases()->first()->matches()->whereKeyNot($match->id)->first();
        winMatch($otherSemifinal, 1);
        $final = $event->playoffPhases()->last()->matches()->first();

        expect([$final->sidePair(1)->id, $final->sidePair(2)->id])->toContain($match->sidePair(2)->id);
    });

    test('reopening a retired match clears the retirement', function () {
        ['organizer' => $organizer, 'circuit' => $circuit] = newCircuit();
        $event = circuitEvent($circuit);
        enterPairs($event, 4);
        drawEvent($event);
        $match = $event->playoffPhases()->first()->matches()->first();
        Sanctum::actingAs($organizer);
        postJson("/api/matches/{$match->id}/retirement", ['side' => 1])->assertOk();

        putJson("/api/matches/{$match->id}", ['status' => 'scheduled'])->assertOk();

        expect($match->fresh()->retired_side)->toBeNull();
    });

    test('a retirement cannot change a match whose winner already advanced', function () {
        ['organizer' => $organizer, 'circuit' => $circuit] = newCircuit();
        $event = circuitEvent($circuit);
        $pairs = enterPairs($event, 4);
        drawEvent($event);
        playOutEvent($event, $pairs);
        $semifinal = $event->playoffPhases()->first()->matches()->first();
        Sanctum::actingAs($organizer);

        postJson("/api/matches/{$semifinal->id}/retirement", ['side' => 1])->assertForbidden();
    });
});
