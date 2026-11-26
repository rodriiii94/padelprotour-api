<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Inscripción en un torneo de circuito: un jugador se apunta con un compañero, que la acepta.
 * El organizador puede inscribir a dos jugadores cualesquiera, ya confirmados.
 */
class CircuitRegistrationController extends Controller
{
    public function store(Request $request, Category $category)
    {
        $this->authorize('view', $category->competition);
        abort_unless($category->isCircuitEvent(), 404, 'Esta categoría no es un torneo de circuito.');

        $user = $request->user();
        $validated = $request->validate([
            'partner_id' => ['required', 'integer', Rule::exists('users', 'id')],
            'player_id' => ['sometimes', 'integer', Rule::exists('users', 'id')],
        ]);
        $player = User::findOrFail($validated['player_id'] ?? $user->id);

        abort_if(
            ! $player->is($user) && $user->id !== $category->competition->organizer_id,
            403,
            'Solo puedes inscribirte a ti mismo.'
        );

        $registration = $category->enterCircuitPair($user, $player, User::findOrFail($validated['partner_id']));

        return response()->json($registration->load('pair.player1:id,name', 'pair.player2:id,name'), 201);
    }

    /**
     * El compañero invitado acepta la inscripción, mientras no se haya sorteado el cuadro.
     */
    public function accept(Request $request, Registration $registration)
    {
        $user = $request->user();
        $pair = $registration->pair;

        abort_unless(
            $registration->category->isCircuitEvent()
                && $pair !== null
                && in_array($user->id, [$pair->player1_id, $pair->player2_id], true)
                && $registration->registered_by !== $user->id,
            403,
            'Solo el compañero invitado puede aceptar esta inscripción.'
        );

        if ($registration->status !== 'pending') {
            throw ValidationException::withMessages(['registration' => ['Esta inscripción ya no está pendiente.']]);
        }

        if ($registration->category->phases()->exists()) {
            throw ValidationException::withMessages(['registration' => ['El cuadro de este torneo ya está sorteado.']]);
        }

        $registration->update(['status' => 'confirmed']);

        return $registration->load('pair.player1:id,name', 'pair.player2:id,name');
    }
}
