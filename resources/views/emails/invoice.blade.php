@component('mail::message')
<h1>{{ $invoice->invoice_number ? __('Factura').' '.$invoice->invoice_number : __('Albarán').' '.$invoice->delivery_note_code }}</h1>

<p>{{ __('Estimado/a') }} <strong>{{ $invoice->client->full_name ?? trim($invoice->billing_first_name.' '.$invoice->billing_last_name) }}</strong>,</p>

<p>{!! $invoice->invoice_number
    ? __('Adjunto encontrará los documentos correspondientes a la factura :number con fecha :date.', ['number' => '<strong>'.e($invoice->invoice_number).'</strong>', 'date' => ($invoice->invoice_date ?? now())->format('d/m/Y')])
    : __('Adjunto encontrará los documentos correspondientes al albarán :code con fecha :date.', ['code' => '<strong>'.e($invoice->delivery_note_code).'</strong>', 'date' => ($invoice->invoice_date ?? now())->format('d/m/Y')]) !!}</p>

<x-mail::details tone="green" :title="__('Resumen')" :rows="array_values(array_filter([
    $invoice->invoice_number ? [__('Nº Factura'), $invoice->invoice_number] : null,
    $invoice->delivery_note_code ? [__('Albarán'), $invoice->delivery_note_code] : null,
    [__('Fecha'), ($invoice->invoice_date ?? now())->format('d/m/Y')],
    [__('Base imponible'), format_money((float) $invoice->subtotal)],
    (float) $invoice->tax_amount > 0 ? [__('IVA'), format_money((float) $invoice->tax_amount)] : null,
]))" :emphasis="[__('Total'), format_money((float) $invoice->total_amount)]" />

@if($invoice->items->count() > 0)
<x-mail::data-table :title="__('Detalle')" :headers="[__('Concepto'), __('Cant.'), __('Precio'), __('Total')]" :numeric-from="1" :rows="$invoice->items->map(fn ($item) => [
    $item->name,
    number_format($item->quantity, 2, ',', '.'),
    format_money((float) $item->unit_price, 'EUR', 4),
    format_money((float) $item->total),
])->values()->all()" />
@endif

@if($invoice->observations)
<x-mail::details tone="amber" :note="[rtrim(__('Observaciones:'), ':'), $invoice->observations]" />
@endif

<p>{{ __('Los documentos PDF están adjuntos a este correo.') }}</p>

@if($senderName)
<p>{{ __('Un saludo de') }} <strong>{{ $senderName }}</strong>.</p>
@endif

@component('mail::subcopy')
{{ __('Este correo ha sido enviado desde Agro365') }}
@endcomponent
@endcomponent
