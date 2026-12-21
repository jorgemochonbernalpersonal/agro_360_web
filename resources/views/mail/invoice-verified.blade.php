@component('mail::message')
<h1>{{ __('Facturación electrónica — Verifactu') }}</h1>

<p class="accent-green">✓ {{ __('Factura verificada por la AEAT') }}</p>

<p>{{ __('Hola') }}{{ $invoice->billing_first_name ? ', '.$invoice->billing_first_name : '' }},</p>

<p>{{ __('Tu factura ha sido registrada correctamente en el sistema Verifactu de la Agencia Tributaria. Puedes comprobar su autenticidad en la sede electrónica de la AEAT.') }}</p>

<x-mail::details tone="green" :rows="[
    [__('Número de factura'), $invoice->invoice_number],
    [__('Fecha'), $invoice->invoice_date?->format('d/m/Y')],
    [__('Importe total'), format_money((float) $invoice->total_amount)],
    [__('Emisor'), $invoice->user->name],
]" />

@if($invoice->sif_uuid)
<x-mail::details tone="blue" :rows="[[__('Código Seguro de Verificación (CSV)'), $invoice->sif_uuid]]" />
@endif

<p>{{ __('Si tienes cualquier duda sobre esta factura, contacta directamente con el emisor.') }}</p>

@component('mail::subcopy')
{{ __('Este mensaje ha sido enviado automáticamente por :app.', ['app' => config('app.name')]) }} {{ __('No respondas a este correo.') }}
@endcomponent
@endcomponent
