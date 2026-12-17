<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ContentReport;
use App\Models\MatchMessage;
use App\Models\User;
use App\Notifications\ContentReportedNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * Herramientas de moderación que exige la App Store para el contenido de los usuarios:
 * aceptar las normas de uso, bloquear jugadores y denunciar mensajes o perfiles.
 */
class ModerationController extends Controller
{
    private const REASON_RULES = ['reason' => ['nullable', 'string', 'max:500']];

    public function acceptTerms(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->terms_accepted_at === null) {
            $user->forceFill(['terms_accepted_at' => now()])->save();
        }

        return response()->json($user->append(['name_change_available_at', 'has_password', 'avatar_url']));
    }

    /** Idempotente: bloquear a quien ya está bloqueado no falla. */
    public function block(Request $request, User $user): Response
    {
        abort_if($request->user()->is($user), 422, 'No puedes bloquearte a ti mismo.');

        $request->user()->blockedUsers()->syncWithoutDetaching([$user->id]);

        return response()->noContent();
    }

    public function unblock(Request $request, User $user): Response
    {
        $request->user()->blockedUsers()->detach($user->id);

        return response()->noContent();
    }

    /** Solo puede denunciar un mensaje quien puede verlo (jugadores del partido u organizador). */
    public function reportMessage(Request $request, MatchMessage $message): JsonResponse
    {
        $this->authorize('chat', $message->match);
        abort_if($message->author_id === $request->user()->id, 422, 'No puedes denunciar tu propio mensaje.');

        $validated = $request->validate(self::REASON_RULES);

        return $this->fileReport([
            'reporter_id' => $request->user()->id,
            'reported_user_id' => $message->author_id,
            'match_message_id' => $message->id,
            'message_body' => $message->body,
            'reason' => $validated['reason'] ?? null,
        ]);
    }

    public function reportUser(Request $request, User $user): JsonResponse
    {
        abort_if($request->user()->is($user), 422, 'No puedes denunciarte a ti mismo.');

        $validated = $request->validate(self::REASON_RULES);

        return $this->fileReport([
            'reporter_id' => $request->user()->id,
            'reported_user_id' => $user->id,
            'reason' => $validated['reason'] ?? null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function fileReport(array $attributes): JsonResponse
    {
        $report = ContentReport::create($attributes);
        $moderator = config('services.moderation.email');

        if ($moderator) {
            Notification::route('mail', $moderator)->notify(new ContentReportedNotification($report));
        } else {
            Log::warning('Denuncia sin MODERATION_EMAIL configurado', ['report_id' => $report->id]);
        }

        return response()->json(['message' => 'Gracias. Revisaremos la denuncia en menos de 24 horas.'], 201);
    }
}
