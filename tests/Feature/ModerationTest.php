<?php

use App\Models\Category;
use App\Models\Competition;
use App\Models\ContentReport;
use App\Models\MatchMessage;
use App\Models\PadelMatch;
use App\Models\Phase;
use App\Models\User;
use App\Notifications\ContentReportedNotification;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

/**
 * @return array{match: PadelMatch, players: list<User>, message: MatchMessage}
 */
function moderatedMatch(): array
{
    $competition = Competition::factory()->create();
    $phase = Phase::factory()->create(['category_id' => Category::factory()->create(['competition_id' => $competition->id])->id]);
    $players = User::factory()->count(4)->create()->all();

    $match = PadelMatch::factory()->create([
        'phase_id' => $phase->id,
        'side1_player1_id' => $players[0]->id, 'side1_player2_id' => $players[1]->id,
        'side2_player1_id' => $players[2]->id, 'side2_player2_id' => $players[3]->id,
    ]);
    $message = MatchMessage::create(['match_id' => $match->id, 'author_id' => $players[2]->id, 'body' => 'Mensaje ofensivo']);

    return compact('match', 'players', 'message');
}

beforeEach(function () {
    config(['services.moderation.email' => 'moderacion@example.test']);
    Notification::fake();
});

test('registering requires accepting the terms and records when they were accepted', function () {
    postJson('/api/register', ['name' => 'Ana', 'email' => 'ana@example.test', 'password' => 'una-clave-larga-1'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['accept_terms' => 'Tienes que aceptar las normas de uso.']);

    postJson('/api/register', ['name' => 'Ana', 'email' => 'ana@example.test', 'password' => 'una-clave-larga-1', 'accept_terms' => true])
        ->assertCreated();

    expect(User::where('email', 'ana@example.test')->sole()->terms_accepted_at)->not->toBeNull();
});

test('an existing user accepts the terms once and keeps the first acceptance date', function () {
    $user = User::factory()->create();
    Sanctum::actingAs($user);

    getJson('/api/me')->assertJsonPath('terms_accepted_at', null);

    postJson('/api/me/accept-terms')->assertOk()->assertJsonPath('id', $user->id);
    $acceptedAt = $user->fresh()->terms_accepted_at;
    expect($acceptedAt)->not->toBeNull();

    $this->travel(1)->days();
    postJson('/api/me/accept-terms')->assertOk();
    expect($user->fresh()->terms_accepted_at->equalTo($acceptedAt))->toBeTrue();
});

test('a blocked player\'s messages disappear from the chat until they are unblocked', function () {
    ['match' => $match, 'players' => $players] = moderatedMatch();
    Sanctum::actingAs($players[0]);

    getJson("/api/matches/{$match->id}/messages")->assertJsonCount(1, 'data');

    postJson("/api/users/{$players[2]->id}/block")->assertNoContent();
    postJson("/api/users/{$players[2]->id}/block")->assertNoContent();
    getJson("/api/matches/{$match->id}/messages")->assertJsonCount(0, 'data');
    getJson("/api/users/{$players[2]->id}")->assertJsonPath('is_blocked', true);

    // Bloquear es personal: los demás jugadores siguen viendo el mensaje.
    Sanctum::actingAs($players[1]);
    getJson("/api/matches/{$match->id}/messages")->assertJsonCount(1, 'data');

    Sanctum::actingAs($players[0]);
    deleteJson("/api/users/{$players[2]->id}/block")->assertNoContent();
    getJson("/api/matches/{$match->id}/messages")->assertJsonCount(1, 'data');
    getJson("/api/users/{$players[2]->id}")->assertJsonPath('is_blocked', false);
});

test('nobody can block or report themselves', function () {
    $user = User::factory()->create();
    Sanctum::actingAs($user);

    postJson("/api/users/{$user->id}/block")->assertUnprocessable();
    postJson("/api/users/{$user->id}/report")->assertUnprocessable();
});

test('reporting a chat message stores a copy of it and emails the moderator', function () {
    ['players' => $players, 'message' => $message] = moderatedMatch();
    Sanctum::actingAs($players[0]);

    postJson("/api/match-messages/{$message->id}/report", ['reason' => 'Insultos'])->assertCreated();

    $report = ContentReport::sole();
    expect($report->only(['reporter_id', 'reported_user_id', 'match_message_id', 'message_body', 'reason']))->toBe([
        'reporter_id' => $players[0]->id,
        'reported_user_id' => $players[2]->id,
        'match_message_id' => $message->id,
        'message_body' => 'Mensaje ofensivo',
        'reason' => 'Insultos',
    ]);
    Notification::assertSentTo(
        new AnonymousNotifiable,
        ContentReportedNotification::class,
        fn ($notification, $channels, $notifiable) => $notifiable->routes['mail'] === 'moderacion@example.test'
            && $notification->report->is($report)
    );

    // La copia sobrevive aunque el autor borre el mensaje.
    $message->delete();
    expect($report->fresh()->message_body)->toBe('Mensaje ofensivo');
});

test('only someone who can see the chat can report one of its messages, and never their own', function () {
    ['players' => $players, 'message' => $message] = moderatedMatch();

    Sanctum::actingAs(User::factory()->create());
    postJson("/api/match-messages/{$message->id}/report")->assertForbidden();

    Sanctum::actingAs($players[2]);
    postJson("/api/match-messages/{$message->id}/report")->assertUnprocessable();

    expect(ContentReport::count())->toBe(0);
    Notification::assertNothingSent();
});

test('a player can be reported from their profile', function () {
    [$reporter, $reported] = User::factory()->count(2)->create()->all();
    Sanctum::actingAs($reporter);

    postJson("/api/users/{$reported->id}/report", ['reason' => 'Foto de perfil inapropiada'])->assertCreated();

    expect(ContentReport::sole()->only(['reported_user_id', 'match_message_id', 'reason']))->toBe([
        'reported_user_id' => $reported->id,
        'match_message_id' => null,
        'reason' => 'Foto de perfil inapropiada',
    ]);
    Notification::assertSentTimes(ContentReportedNotification::class, 1);
});
