@component('mail::message')
<h1>{{ __('✅ Informe Generado') }}</h1>

<p>{{ __('Hola') }} <strong>{{ $report->user->name }}</strong>,</p>

<p>{{ __('Tu informe oficial ha sido generado y firmado electrónicamente con éxito.') }}</p>

<x-mail::details tone="green" :title="__('📄 Detalles del Informe')" :rows="[
    [rtrim(__('Tipo:'), ':'), $report->report_type_name],
    [rtrim(__('Periodo:'), ':'), $report->period_start->format('d/m/Y').' - '.$report->period_end->format('d/m/Y')],
    [rtrim(__('Generado:'), ':'), $report->created_at->format('d/m/Y H:i')],
    [rtrim(__('Tamaño:'), ':'), $report->formatted_pdf_size],
]" />

<x-mail::details tone="amber" :note="[rtrim(__('🔐 Firma Electrónica:'), ':'), __('Este documento ha sido firmado con SHA-256 y es legalmente válido.')]" />

@component('mail::button', ['url' => route('viticulturist.official-reports.index')])
{{ __('Ver en Agro365') }}
@endcomponent

<x-mail::details tone="blue" :rows="[[rtrim(__('Código de Verificación:'), ':'), $report->verification_code]]" />

<p>{{ __('Puedes verificar este informe en:') }} <a href="{{ $report->verification_url }}">{{ $report->verification_url }}</a></p>

@component('mail::subcopy')
{{ __('Este es un correo automático. Por favor, no respondas a este mensaje.') }}
@endcomponent
@endcomponent
