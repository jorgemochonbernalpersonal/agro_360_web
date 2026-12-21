<?php

namespace App\Notifications;

use App\Models\Invoice;
use App\Notifications\Concerns\BuildsMailInfoBox;
use App\Notifications\Concerns\RespectsPreferences;
use App\Support\AppLink;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class GrapePurchaseInvoiceIssuedNotification extends Notification implements ShouldQueue
{
    use BuildsMailInfoBox, Queueable, RespectsPreferences;

    public function __construct(
        protected Invoice $invoice
    ) {}

    public function notificationCategory(): string
    {
        return 'invoice';
    }

    public function via(object $notifiable): array
    {
        return $this->filterChannelsByPreferences($notifiable, ['mail', 'database']);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $invoice = $this->invoice;
        $winery = $invoice->user->name ?? '—';

        return (new MailMessage)
            ->subject(__('Nueva liquidación de vendimia — :number', ['number' => $invoice->invoice_number]))
            ->greeting(__('Hola :name', ['name' => $notifiable->name ?: '']))
            ->line(__('La bodega **:winery** ha emitido una liquidación de vendimia a tu nombre.', ['winery' => $winery]))
            ->line($this->infoBox([
                [__('Nº Liquidación'), $invoice->invoice_number],
                [__('Ref. Albarán'), $invoice->delivery_note_code],
                [__('Fecha'), $invoice->invoice_date?->format('d/m/Y')],
                [__('Base imponible'), format_money((float) $invoice->subtotal)],
                [__('Retención IRPF'), '-'.format_money((float) $invoice->tax_amount)],
            ], 'green', [__('A cobrar'), format_money((float) $invoice->total_amount)]))
            ->action(__('Ver mis liquidaciones'), AppLink::url(route('viticulturist.invoices.grape-purchase.index'), 'agro365://invoices'))
            ->salutation(__('Saludos, El equipo de Agro365'));
    }

    public function toArray(object $notifiable): array
    {
        $invoice = $this->invoice;
        $winery = $invoice->user->name ?? '—';

        return [
            'type' => 'invoice_issued',
            'icon' => 'banknotes',
            'color' => 'green',
            'title' => __('Nueva liquidación de vendimia'),
            'body' => __('La bodega :winery ha emitido la liquidación :number por :amount.', ['winery' => $winery, 'number' => $invoice->invoice_number, 'amount' => format_money((float) $invoice->total_amount)]),
            'link' => route('viticulturist.invoices.grape-purchase.index'),
            'invoice_id' => $invoice->id,
        ];
    }
}
