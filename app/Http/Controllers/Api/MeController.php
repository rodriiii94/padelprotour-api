<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Competition;
use App\Models\PadelMatch;
use App\Models\Registration;
use Illuminate\Http\Request;

class MeController extends Controller
{
    public function registrations(Request $request)
    {
        return Registration::forUser($request->user())
            ->with(['category.competition', 'pair'])
            ->latest()
            ->get();
    }

    /**
     * Competiciones que organizo o en las que juego. `is_playing` distingue las que organizo
     * y además juego (salen también en la vista de jugador) de las que solo organizo.
     */
    public function competitions(Request $request)
    {
        $user = $request->user();
        $playingIn = Competition::query()
            ->whereHas('categories.registrations', fn ($query) => $query->where('status', '!=', 'rejected')->forUser($user))
            ->pluck('id')
            ->flip();

        return Competition::relatedTo($user)
            ->latest()
            ->get()
            ->each(fn (Competition $competition) => $competition
                ->revealInviteTokenFor($user)
                ->setAttribute('is_playing', $playingIn->has($competition->id)));
    }

    /**
     * Clubes donde ya ha jugado el usuario, los más recientes primero -- sugerencias para
     * apuntar la reserva de un partido.
     *
     * @return list<string>
     */
    public function clubs(Request $request): array
    {
        return PadelMatch::query()
            ->forPlayer($request->user())
            ->whereNotNull('club')
            ->groupBy('club')
            ->orderByRaw('MAX(updated_at) DESC')
            ->limit(10)
            ->pluck('club')
            ->all();
    }
}
