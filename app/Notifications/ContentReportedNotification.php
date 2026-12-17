<?php

namespace App\Notifications;

use App\Models\ContentReport;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Aviso al moderador de una denuncia nueva; hay que revisarla en menos de 24 h. */
class ContentReportedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public ContentReport $report) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $report = $this->report->loadMissing(['reporter:id,name', 'reportedUser:id,name']);

        $mail = (new MailMessage)
            ->subject("Denuncia #{$report->id} en PadelProTour")
            ->line('Hay una denuncia nueva que revisar en menos de 24 horas.')
            ->line('Denunciante: '.($report->reporter?->name ?? 'cuenta eliminada')." (id {$report->reporter_id})")
            ->line('Denunciado: '.($report->reportedUser?->name ?? 'cuenta eliminada')." (id {$report->reported_user_id})");

        if ($report->match_message_id !== null) {
            $mail->line("Mensaje (id {$report->match_message_id}): «{$report->message_body}»");
        }

        return $mail->line('Motivo: '.($report->reason ?: 'sin indicar'));
    }
}
