<?php

namespace App\Http\Controllers;

use App\Enums\ReportVerificationState;
use App\Models\OfficialReport;
use App\Services\Reports\ReportVerifier;

class ReportVerificationController extends Controller
{
    public const PUBLIC_STATISTICS = [
        'total_activities' => 'Total de actividades',
        'phytosanitary_count' => 'Tratamientos fitosanitarios',
        'fertilization_count' => 'Fertilizaciones',
        'irrigation_count' => 'Riegos',
        'cultural_count' => 'Labores culturales',
        'observation_count' => 'Observaciones',
        'harvest_count' => 'Cosechas',
        'total_treatments' => 'Total de tratamientos',
    ];

    public function verify(string $code, ReportVerifier $verifier)
    {
        $report = OfficialReport::where('verification_code', $code)
            ->with('user')
            ->first();

        if (! $report) {
            return view('reports.verification-result', [
                'found' => false,
                'code' => $code,
                'message' => __('Código de verificación inválido o informe no encontrado.'),
            ]);
        }

        $report->incrementVerificationCount();

        $state = $verifier->verify($report);

        return view('reports.verification-result', [
            'found' => true,
            'info' => $this->publicInfo($report, $state),
            'state' => $state,
            'is_valid' => $state->isCryptographic(),
            'integrity_valid' => in_array($state, [ReportVerificationState::Authenticated, ReportVerificationState::Limited], true),
            'message' => $this->message($state),
            'code' => $code,
        ]);
    }

    /**
     * Only what the public page prints; the model (signed_ip, holder NIF, signature metadata) never reaches the view.
     *
     * @return array<string, mixed>
     */
    private function publicInfo(OfficialReport $report, ReportVerificationState $state): array
    {
        return [
            'type' => $report->report_icon.' '.$report->report_type_name,
            'period' => $report->period_start->format('d/m/Y').' - '.$report->period_end->format('d/m/Y'),
            'generated_at' => $report->created_at->format('d/m/Y H:i:s'),
            'size' => $report->formatted_pdf_size,
            'holder_name' => $report->user->name,
            'signature_hash' => $report->signature_hash,
            'signed_at' => $report->signed_at->format('d/m/Y H:i:s'),
            'verification_count' => $report->verification_count,
            'statistics' => $state->isCryptographic() ? $this->statistics($report) : [],
        ];
    }

    /**
     * Whitelisted aggregate counts only, keyed by their technical key (labels are resolved when rendering).
     *
     * @return array<string, int>
     */
    private function statistics(OfficialReport $report): array
    {
        $metadata = is_array($report->report_metadata) ? $report->report_metadata : [];
        $statistics = [];

        foreach (array_keys(self::PUBLIC_STATISTICS) as $key) {
            if (isset($metadata[$key]) && is_int($metadata[$key])) {
                $statistics[$key] = $metadata[$key];
            }
        }

        return $statistics;
    }

    private function message(ReportVerificationState $state): string
    {
        return match ($state) {
            ReportVerificationState::Authenticated => __('✓ Informe verificado. La firma técnica del sistema ha sido autenticada y la integridad del PDF comprobada.'),
            ReportVerificationState::SignatureOnly => __('✓ Firma autenticada. El archivo PDF no está disponible, por lo que no se ha podido comprobar su integridad.'),
            ReportVerificationState::Limited => __('⚠ Verificación limitada. El PDF coincide con el hash registrado en su emisión, pero este documento es anterior a la firma verificable y no se ha podido comprobar su firma. Este resultado no acredita la autenticidad del documento.'),
            ReportVerificationState::Invalidated => __('✗ Este informe ha sido invalidado. Contacte con la entidad emisora si necesita más información.'),
            ReportVerificationState::Unverifiable => __('✗ No se ha podido verificar este informe: el documento o sus datos de firma no coinciden con lo registrado.'),
        };
    }
}
