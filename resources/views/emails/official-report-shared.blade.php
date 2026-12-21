@component('mail::message')
<h1>{{ __('📄 Informe Oficial Compartido') }}</h1>

<p><strong>{{ $senderName }}</strong> {{ __('te ha compartido un informe oficial:') }}</p>

@if($customMessage)
<x-mail::panel>
<p class="user-text"><em>"{!! str_replace(["\r", "\n"], '', nl2br(e($customMessage))) !!}"</em></p>
</x-mail::panel>
@endif

<x-mail::details tone="blue" :title="__('📋 Detalles del Informe')" :rows="[
    [rtrim(__('Tipo:'), ':'), $report->report_type_name],
    [rtrim(__('Periodo:'), ':'), $report->period_start->format('d/m/Y').' - '.$report->period_end->format('d/m/Y')],
    [rtrim(__('Generado:'), ':'), $report->created_at->format('d/m/Y H:i')],
    [rtrim(__('Titular:'), ':'), $report->user->name],
]" />

<x-mail::details tone="green" :note="[rtrim(__('🔐 Firma Electrónica Válida:'), ':'), __('Este documento está firmado digitalmente y es legalmente válido.')]" />

@component('mail::button', ['url' => $report->verification_url])
🔍 {{ __('Verificar Autenticidad') }}
@endcomponent

<x-mail::details tone="amber" :note="['⚠️ '.rtrim(__('Importante:'), ':'), __('El PDF adjunto contiene un código QR que puedes escanear para verificar su autenticidad en cualquier momento.')]" />

@component('mail::subcopy')
{{ __('Este correo ha sido enviado desde Agro365') }}
@endcomponent
@endcomponent
