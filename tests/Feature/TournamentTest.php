<?php

use App\Models\Category;
use App\Models\Competition;
use App\Models\PadelMatch;
use App\Models\Pair;
use App\Models\Phase;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Support\Collection;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

/**
 * Torneo de pareja fija con `$pairCount` parejas confirmadas, aún sin cuadro.
 *
 * @return array{organizer: User, competition: Competition, category: Category, pairs: list<Pair>}
 */
function tournamentWithPairs(int $pairCount): array
{
    $organizer = User::factory()->create();
    $competition = Competition::factory()->create(['organizer_id' => $organizer->id, 'type' => 'tournament']);
    $category = Category::factory()->create(['competition_id' => $competition->id, 'registration_mode' => null]);
    $pairs = Pair::factory()->count($pairCount)->create()->all();

    foreach ($pairs as $pair) {
        Registration::factory()->create(['category_id' => $category->id, 'pair_id' => $pair->id, 'status' => 'confirmed']);
    }

    return compact('organizer', 'competition', 'category', 'pairs');
}

/** @param  list<Pair>  $pairs */
function idsOf(array $pairs): array
{
    return array_map(fn (Pair $pair) => $pair->id, $pairs);
}

/** Ids de pareja de cada lado de un partido. */
function sidesOf(PadelMatch $match): array
{
    return [$match->sidePair(1)?->id, $match->sidePair(2)?->id];
}

/** Da el partido por terminado con victoria del lado indicado (como si lo hubiera confirmado un rival). */
function finishMatch(PadelMatch $match, int $winnerSide): void
{
    $match->matchSets()->createMany($winnerSide === 1
        ? [['set_number' => 1, 'side1_games' => 6, 'side2_games' => 2], ['set_number' => 2, 'side1_games' => 6, 'side2_games' => 3]]
        : [['set_number' => 1, 'side1_games' => 2, 'side2_games' => 6], ['set_number' => 2, 'side1_games' => 3, 'side2_games' => 6]]);
    $match->forceFill(['status' => 'completed', 'winner_side' => $winnerSide])->save();
}

/** @return Collection<int, Phase> */
function bracketRounds(Category $category)
{
    return $category->phases()->where('type', 'elimination_round')->orderBy('order')->get();
}

test('an elimination draw puts every pair in the first round of the bracket', function () {
    ['organizer' => $organizer, 'category' => $category, 'pairs' => $pairs] = tournamentWithPairs(8);
    Sanctum::actingAs($organizer);

    postJson("/api/categories/{$category->id}/tournament", ['format' => 'elimination', 'seeding' => 'draw'])->assertCreated();

    $rounds = bracketRounds($category);
    $firstRound = $rounds[0]->matches()->get();
    expect($rounds->pluck('name')->all())->toBe(['Cuartos de final', 'Semifinales', 'Final'])
        ->and($firstRound)->toHaveCount(4)
        ->and($firstRound->flatMap(fn ($m) => sidesOf($m))->sort()->values()->all())->toBe(collect(idsOf($pairs))->sort()->values()->all())
        ->and($category->fresh()->tournament_format)->toBe('elimination')
        ->and($category->fresh()->bracket_seeds)->toHaveCount(8);
});

test('with manual seeding the best seeds get the byes and advance as soon as their rival is known', function () {
    ['organizer' => $organizer, 'category' => $category, 'pairs' => $pairs] = tournamentWithPairs(6);
    Sanctum::actingAs($organizer);
    $seeded = array_reverse($pairs);

    postJson("/api/categories/{$category->id}/tournament", [
        'format' => 'elimination', 'seeding' => 'manual', 'pair_ids' => idsOf($seeded),
    ])->assertCreated();

    [$quarters, $semis] = bracketRounds($category);
    $seed = fn (int $n) => $seeded[$n - 1]->id;
    $played = $quarters->matches()->orderBy('bracket_position')->get();
    expect($played->map(fn ($m) => [$m->bracket_position, ...sidesOf($m)])->all())
        ->toBe([[1, $seed(4), $seed(5)], [3, $seed(3), $seed(6)]])
        ->and($semis->matches()->count())->toBe(0);

    finishMatch($played[0], 1);
    $semi = $semis->matches()->sole();
    expect($semi->bracket_position)->toBe(0)->and(sidesOf($semi))->toBe([$seed(1), $seed(4)]);

    $bracket = getJson("/api/categories/{$category->id}/playoff")->assertOk()->json();
    expect($bracket['rounds'][0]['matches'][0])->toMatchArray(['match_id' => null, 'winner_side' => 1])
        ->and($bracket['rounds'][0]['matches'][0]['sides'][0])->toMatchArray(['seed' => 1, 'pair_id' => $seed(1)])
        ->and($bracket['rounds'][0]['matches'][0]['sides'][1])->toBe(['placeholder' => 'Exenta'])
        ->and($bracket['rounds'][1]['matches'][1]['sides'][0])->toMatchArray(['seed' => 2, 'pair_id' => $seed(2)]);
});

test('two pairs go straight to the final', function () {
    ['organizer' => $organizer, 'category' => $category, 'pairs' => $pairs] = tournamentWithPairs(2);
    Sanctum::actingAs($organizer);

    postJson("/api/categories/{$category->id}/tournament", [
        'format' => 'elimination', 'seeding' => 'manual', 'pair_ids' => idsOf($pairs),
    ])->assertCreated();

    $rounds = bracketRounds($category);
    expect($rounds->pluck('name')->all())->toBe(['Final'])
        ->and(sidesOf($rounds[0]->matches()->sole()))->toBe(idsOf($pairs));
});

test('manual seeding must list every confirmed pair exactly once', function () {
    ['organizer' => $organizer, 'category' => $category, 'pairs' => $pairs] = tournamentWithPairs(4);
    Registration::factory()->create(['category_id' => $category->id, 'pair_id' => Pair::factory(), 'status' => 'pending']);
    Sanctum::actingAs($organizer);
    $ids = idsOf($pairs);

    foreach ([array_slice($ids, 0, 3), [...$ids, $ids[0]], [...array_slice($ids, 0, 3), Pair::factory()->create()->id], null] as $pairIds) {
        postJson("/api/categories/{$category->id}/tournament", ['format' => 'elimination', 'seeding' => 'manual', 'pair_ids' => $pairIds])
            ->assertUnprocessable()->assertJsonValidationErrors('pair_ids');
    }

    expect($category->phases()->count())->toBe(0);
});

test('groups are filled snake-style by seed and play a round robin', function () {
    ['organizer' => $organizer, 'category' => $category, 'pairs' => $pairs] = tournamentWithPairs(7);
    Sanctum::actingAs($organizer);

    postJson("/api/categories/{$category->id}/tournament", [
        'format' => 'groups', 'seeding' => 'manual', 'pair_ids' => idsOf($pairs),
    ])->assertCreated();

    $groups = $category->phases()->where('type', 'group')->orderBy('order')->get();
    $members = fn (Phase $group) => $group->matches()->get()->flatMap(fn ($m) => sidesOf($m))->unique()->sort()->values()->all();
    $seed = fn (int $n) => $pairs[$n - 1]->id;

    expect($groups->pluck('name')->all())->toBe(['Grupo A', 'Grupo B'])
        ->and($members($groups[0]))->toBe(collect([$seed(1), $seed(4), $seed(5)])->sort()->values()->all())
        ->and($members($groups[1]))->toBe(collect([$seed(2), $seed(3), $seed(6), $seed(7)])->sort()->values()->all())
        ->and($groups[0]->matches()->count())->toBe(3)
        ->and($groups[1]->matches()->count())->toBe(6)
        ->and(bracketRounds($category))->toHaveCount(0)
        ->and($category->fresh()->tournament_format)->toBe('groups');

    // Antes de jugar, cada grupo se lista en el orden del sorteo.
    expect(collect(getJson("/api/categories/{$category->id}/tournament")->json('groups'))->map(fn ($g) => array_column($g['standings'], 'pair_id'))->all())
        ->toBe([[$seed(1), $seed(4), $seed(5)], [$seed(2), $seed(3), $seed(6), $seed(7)]]);
});

test('group sizes stay between three and four pairs', function (int $pairCount, array $sizes) {
    ['organizer' => $organizer, 'category' => $category] = tournamentWithPairs($pairCount);
    Sanctum::actingAs($organizer);

    postJson("/api/categories/{$category->id}/tournament", ['format' => 'groups', 'seeding' => 'draw'])->assertCreated();

    $groupSizes = $category->phases()->where('type', 'group')->orderBy('order')->get()
        ->map(fn (Phase $group) => $group->matches()->get()->flatMap(fn ($m) => sidesOf($m))->unique()->count())
        ->all();

    expect($groupSizes)->toBe($sizes);
})->with([
    '4 pairs' => [4, [4]],
    '5 pairs' => [5, [5]],
    '6 pairs' => [6, [3, 3]],
    '9 pairs' => [9, [3, 3, 3]],
    '10 pairs' => [10, [3, 3, 4]],
    '13 pairs' => [13, [3, 3, 3, 4]],
]);

test('the knockout is created on its own when the last group match is confirmed, crossing groups', function () {
    ['organizer' => $organizer, 'category' => $category, 'pairs' => $pairs] = tournamentWithPairs(8);
    Sanctum::actingAs($organizer);
    postJson("/api/categories/{$category->id}/tournament", [
        'format' => 'groups', 'seeding' => 'manual', 'pair_ids' => idsOf($pairs),
    ])->assertCreated();
    $rank = array_flip(idsOf($pairs));

    $groupMatches = PadelMatch::query()->whereIn('phase_id', $category->phases()->where('type', 'group')->pluck('id'))->get();
    foreach ($groupMatches as $index => $match) {
        [$a, $b] = sidesOf($match);
        // En cada grupo gana siempre la mejor cabeza de serie.
        finishMatch($match, $rank[$a] < $rank[$b] ? 1 : 2);

        if ($index < $groupMatches->count() - 1) {
            expect(bracketRounds($category))->toHaveCount(0);
        }
    }

    // Grupo A: 1, 4, 5, 8 → A1 = 1, A2 = 4. Grupo B: 2, 3, 6, 7 → B1 = 2, B2 = 3.
    $seed = fn (int $n) => $pairs[$n - 1]->id;
    [$semis] = bracketRounds($category);
    expect($semis->name)->toBe('Semifinales')
        ->and($semis->matches()->orderBy('bracket_position')->get()->map(fn ($m) => sidesOf($m))->all())
        ->toBe([[$seed(1), $seed(3)], [$seed(2), $seed(4)]]);
});

test('the tournament overview shows each group table and the bracket once it exists', function () {
    ['organizer' => $organizer, 'category' => $category, 'pairs' => $pairs] = tournamentWithPairs(4);
    $pairs[0]->update(['name' => 'Towers']);
    Sanctum::actingAs($organizer);
    postJson("/api/categories/{$category->id}/tournament", [
        'format' => 'groups', 'seeding' => 'manual', 'pair_ids' => idsOf($pairs),
    ])->assertCreated();
    $group = $category->phases()->where('type', 'group')->sole();
    $match = $group->matches()->get()->first(fn ($m) => in_array($pairs[0]->id, sidesOf($m), true));
    finishMatch($match, sidesOf($match)[0] === $pairs[0]->id ? 1 : 2);

    $overview = getJson("/api/categories/{$category->id}/tournament")->assertOk()->json();

    expect($overview['format'])->toBe('groups')
        ->and($overview['bracket'])->toBeNull()
        ->and($overview['groups'])->toHaveCount(1)
        ->and($overview['groups'][0]['name'])->toBe('Grupo A')
        ->and($overview['groups'][0]['standings'])->toHaveCount(4)
        ->and($overview['groups'][0]['standings'][0])->toMatchArray([
            'position' => 1, 'pair_id' => $pairs[0]->id, 'name' => 'Towers', 'pair_name' => 'Towers',
            'players' => [$pairs[0]->player1->name, $pairs[0]->player2->name], 'points' => 3, 'played' => 1, 'qualifies' => true,
        ])
        ->and(collect($overview['groups'][0]['standings'])->where('qualifies', true))->toHaveCount(2);
});

test('generating a tournament is refused when it does not apply', function () {
    ['organizer' => $organizer, 'competition' => $competition, 'category' => $category] = tournamentWithPairs(3);

    Sanctum::actingAs(User::factory()->create());
    postJson("/api/categories/{$category->id}/tournament", ['format' => 'elimination', 'seeding' => 'draw'])->assertForbidden();

    Sanctum::actingAs($organizer);
    postJson("/api/categories/{$category->id}/tournament", ['format' => 'swiss', 'seeding' => 'draw'])
        ->assertUnprocessable()->assertJsonValidationErrors('format');
    postJson("/api/categories/{$category->id}/tournament", ['format' => 'groups', 'seeding' => 'draw'])
        ->assertUnprocessable()->assertJsonValidationErrors('format');

    postJson("/api/categories/{$category->id}/tournament", ['format' => 'elimination', 'seeding' => 'draw'])->assertCreated();
    postJson("/api/categories/{$category->id}/tournament", ['format' => 'elimination', 'seeding' => 'draw'])
        ->assertUnprocessable()->assertJsonValidationErrors('tournament');

    $competition->update(['type' => 'league']);
    $league = Category::factory()->create(['competition_id' => $competition->id, 'registration_mode' => null]);
    postJson("/api/categories/{$league->id}/tournament", ['format' => 'elimination', 'seeding' => 'draw'])
        ->assertUnprocessable()->assertJsonValidationErrors('tournament');
});

test('a tournament needs at least two pairs and at most thirty-two', function () {
    ['organizer' => $organizer, 'category' => $category] = tournamentWithPairs(1);
    Sanctum::actingAs($organizer);
    postJson("/api/categories/{$category->id}/tournament", ['format' => 'elimination', 'seeding' => 'draw'])
        ->assertUnprocessable()->assertJsonValidationErrors('format');

    ['organizer' => $organizer, 'category' => $category] = tournamentWithPairs(33);
    Sanctum::actingAs($organizer);
    postJson("/api/categories/{$category->id}/tournament", ['format' => 'elimination', 'seeding' => 'draw'])
        ->assertUnprocessable()->assertJsonValidationErrors('format');
});

test('a league playoff cannot be created on a tournament', function () {
    ['organizer' => $organizer, 'category' => $category] = tournamentWithPairs(4);
    Sanctum::actingAs($organizer);

    postJson("/api/categories/{$category->id}/playoff", ['size' => 4])
        ->assertUnprocessable()->assertJsonValidationErrors('playoff');
});

test('the organizer can undo the draw until a result is entered', function () {
    ['organizer' => $organizer, 'category' => $category] = tournamentWithPairs(6);
    Sanctum::actingAs($organizer);
    postJson("/api/categories/{$category->id}/tournament", ['format' => 'groups', 'seeding' => 'draw'])->assertCreated();

    deleteJson("/api/categories/{$category->id}/tournament")->assertNoContent();
    expect($category->phases()->count())->toBe(0)
        ->and($category->fresh())->tournament_format->toBeNull()->bracket_seeds->toBeNull()->draw_seeds->toBeNull();

    postJson("/api/categories/{$category->id}/tournament", ['format' => 'elimination', 'seeding' => 'draw'])->assertCreated();
    finishMatch(bracketRounds($category)[0]->matches()->first(), 1);

    deleteJson("/api/categories/{$category->id}/tournament")
        ->assertUnprocessable()->assertJsonValidationErrors('tournament');
});

test('winning the tournament final makes you champion', function () {
    ['organizer' => $organizer, 'category' => $category, 'pairs' => $pairs] = tournamentWithPairs(2);
    Sanctum::actingAs($organizer);
    postJson("/api/categories/{$category->id}/tournament", [
        'format' => 'elimination', 'seeding' => 'manual', 'pair_ids' => idsOf($pairs),
    ])->assertCreated();

    finishMatch(bracketRounds($category)[0]->matches()->sole(), 2);

    expect(getJson("/api/users/{$pairs[1]->player1_id}")->json('achievements'))->toContain('champion')
        ->and(getJson("/api/users/{$pairs[0]->player1_id}")->json('achievements'))->not->toContain('champion')
        ->and(getJson("/api/categories/{$category->id}/playoff")->json('champion.pair_id'))->toBe($pairs[1]->id);
});
