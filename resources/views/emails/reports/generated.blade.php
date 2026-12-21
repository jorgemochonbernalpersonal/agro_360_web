@component('mail::message')
# ✅ {{ __('Tu informe está listo') }}

{{ __('Hola') }} **{{ $report->user->name }}**,

{{ __('Tu informe oficial se ha generado correctamente y está listo para descargar.') }}

@component('mail::panel')
**{{ __('Tipo:') }}** {{ $report->report_type_name }}

**{{ __('Periodo:') }}** {{ $report->period_start->format('d/m/Y') }} - {{ $report->period_end->format('d/m/Y') }}

**{{ __('Generado:') }}** {{ $report->created_at->format('d/m/Y H:i') }}
@if($report->pdfExists())

**{{ __('Tamaño:') }}** {{ $report->formatted_pdf_size }}
@endif
@endcomponent

@component('mail::button', ['url' => route('viticulturist.official-reports.index')])
{{ __('Ver mis informes') }}
@endcomponent

{{ __('Puedes descargar, compartir o verificar tu informe desde el panel de control.') }}

**{{ __('Código de Verificación:') }}** `{{ $report->verification_code }}`

{{ __('Saludos,') }}<br>
{{ __('El equipo de :app', ['app' => config('app.name')]) }}
@endcomponent
