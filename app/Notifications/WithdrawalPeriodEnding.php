<?php

namespace App\Notifications;

use App\Models\PhytosanitaryTreatment;
use App\Models\Plot;
use App\Models\User;
use App\Notifications\Concerns\RespectsPreferences;
use App\Services\Validators\WithdrawalPeriodValidator;
use App\Support\AppLink;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class WithdrawalPeriodEnding extends Notification implements ShouldQueue
{
    use Queueable, RespectsPreferences;

    /**
     * Create a new notification instance.
     */
    public function __construct(
        public PhytosanitaryTreatment $treatment,
        public Carbon $safeDate,
        public int $daysRemaining
    ) {}

    /**
     * Get the notification's delivery channels.
     */
    public function notificationCategory(): string
    {
        return 'withdrawal_period';
    }

    public function via(object $notifiable): array
    {
        return $this->filterChannelsByPreferences($notifiable, ['mail', 'database']);
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $activity = $this->treatment->activity;
        $restriction = $this->restrictionFor($notifiable);
        $mail = (new MailMessage)
            ->subject(__('Recordatorio: Plazo de Seguridad Fitosanitario'))
            ->greeting('📅 Recordatorio de Plazo de Seguridad');

        if ($restriction['own']) {
            $mail->line($restriction['extended']
                ? "Tratamiento realizado en **{$activity->plot->name}**. Otra restricción de la parcela prolonga la fecha segura."
                : "El plazo de seguridad para el tratamiento realizado en **{$activity->plot->name}** finalizará pronto.")
                ->line("**Producto:** {$this->productLabel()}")
                ->line("**Fecha de aplicación:** {$activity->activity_date->format('d/m/Y')}")
                ->line("**Fecha segura para cosecha:** {$restriction['safe_date']->format('d/m/Y')}");
        } else {
            $mail->line("Parcela **{$activity->plot->name}**.")
                ->line(WithdrawalPeriodValidator::previousRestrictionNotice($restriction['safe_date']));
        }

        if ($restriction['safe_date']) {
            $mail->line("**Días restantes:** {$restriction['days_remaining']}");
        }

        if ($restriction['unverifiable']) {
            $mail->line(WithdrawalPeriodValidator::unverifiableNotice($restriction['own']));
        }

        if ($restriction['own']) {
            // No existe una ruta 'activities.show': el tratamiento se consulta desde
            // su ficha del cuaderno, cuyo prefijo depende del rol del destinatario.
            $prefix = $notifiable instanceof User && $notifiable->isProducer()
                ? 'producer'
                : 'viticulturist';
            $activityUrl = route("{$prefix}.digital-notebook.treatment.edit", $activity);
            $mail->action(__('Ver actividad'), AppLink::url($activityUrl, 'agro365://home'));
        }

        return $mail->line(__('No olvides respetar el plazo de seguridad antes de la cosecha.'));
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $restriction = $this->restrictionFor($notifiable);
        $own = $restriction['own'];

        return [
            'treatment_id' => $own ? $this->treatment->id : null,
            'activity_id' => $own ? $this->treatment->agricultural_activity_id : null,
            'product_name' => $own
                ? $this->productLabel()
                : WithdrawalPeriodValidator::previousRestrictionNotice($restriction['safe_date']),
            'safe_date' => $restriction['safe_date']?->toDateString(),
            'days_remaining' => $restriction['days_remaining'],
        ];
    }

    /**
     * What this recipient may be told: the latest safe date of the plot, which only its current
     * owner receives from treatments of others, and whether the treatment is the recipient's own.
     *
     * @return array{own: bool, extended: bool, safe_date: Carbon|null, days_remaining: int|null, unverifiable: bool}
     */
    private function restrictionFor(object $notifiable): array
    {
        $activity = $this->treatment->activity;
        $recipient = $notifiable instanceof User ? $notifiable->id : null;
        $own = $recipient !== null && $activity->viticulturist_id === $recipient;
        // Read the owner now: a queued notification carries the plot as it was when dispatched.
        $ownsPlot = $recipient !== null && Plot::whereKey($activity->plot_id)->value('viticulturist_id') === $recipient;
        $restrictions = collect($ownsPlot ? (new WithdrawalPeriodValidator)->restrictions($activity->plot_id) : []);

        $latest = $restrictions->pluck('safe_date')->filter()->max();
        $extended = $latest !== null && $latest->gt($this->safeDate);
        $safeDate = $extended ? Carbon::instance($latest) : ($own || $ownsPlot ? $this->safeDate : null);

        return [
            'own' => $own,
            'extended' => $extended,
            'safe_date' => $safeDate,
            'days_remaining' => match (true) {
                $extended => (int) now()->startOfDay()->diffInDays($safeDate->copy()->startOfDay(), false),
                $safeDate !== null => $this->daysRemaining,
                default => null,
            },
            'unverifiable' => $restrictions->contains(fn (array $row) => $row['safe_date'] === null),
        ];
    }

    private function productLabel(): string
    {
        return $this->treatment->productLabelFor($this->treatment->activity?->viticulturist_id);
    }
}
