<?php

namespace App\Jobs;

use App\Exceptions\ReportIssuanceBlockedException;
use App\Mail\ReportGeneratedMail;
use App\Mail\ReportGenerationFailedMail;
use App\Models\OfficialReport;
use App\Models\User;
use App\Services\OfficialReportService;
use App\Services\Reports\ReportActivityLoader;
use App\Services\Reports\ReportIssuanceGuard;
use App\Services\Validators\PacComplianceValidator;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class GenerateOfficialReportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 3;

    public $timeout = 600;  // 10 minutos (aumentado para informes grandes)

    public $backoff = [60, 120, 300];  // Reintentos: 1min, 2min, 5min

    public function __construct(
        public int $reportId,
        public int $userId,
        public string $reportType,
        public array $parameters
    ) {}

    public function handle(OfficialReportService $service)
    {
        // Optimización: Aumentar límites de memoria y tiempo para trabajos largos
        ini_set('memory_limit', '512M');
        set_time_limit(600);  // 10 minutos

        $report = OfficialReport::find($this->reportId);

        if (! $report) {
            Log::error('Report not found for job', ['id' => $this->reportId]);

            // Notificar al usuario del fallo
            $user = User::find($this->userId);
            if ($user) {
                // Crear un reporte temporal solo para la notificación
                $tempReport = new OfficialReport([
                    'id' => $this->reportId,
                    'report_type' => $this->reportType,
                    'user_id' => $this->userId,
                ]);

                $user->notify(new \App\Notifications\ReportFailedNotification(
                    $tempReport,
                    'El informe no fue encontrado en la base de datos. Puede haber sido eliminado antes de procesarse.'
                ));
            }

            return;
        }

        // A redelivered job must never re-sign or invalidate an issued report.
        if ($this->wasIssued($report)) {
            return;
        }

        try {
            // Marcar como procesando
            $report->update(['processing_status' => 'processing', 'is_valid' => false, 'processing_error' => null]);

            Log::info('Starting report generation', [
                'report_id' => $this->reportId,
                'type' => $this->reportType,
                'memory_usage_mb' => round(memory_get_usage(true) / 1024 / 1024, 2),
                'peak_memory_mb' => round(memory_get_peak_usage(true) / 1024 / 1024, 2),
            ]);

            // Generar datos según tipo
            if ($this->reportType === 'phytosanitary_treatments') {
                $treatments = app(ReportActivityLoader::class)->phytosanitaryQuery(
                    $this->userId,
                    Carbon::parse($this->parameters['start_date']),
                    Carbon::parse($this->parameters['end_date'])
                )->get();

                Log::info('Treatments loaded', [
                    'count' => $treatments->count(),
                    'memory_usage_mb' => round(memory_get_usage(true) / 1024 / 1024, 2),
                ]);

                // OPTIMIZACIÓN: Calcular estadísticas de forma más eficiente
                $stats = [
                    'total_treatments' => $treatments->count(),
                    'total_area_treated' => $treatments->sum(fn ($t) => $t->phytosanitaryTreatment->area_treated ?? 0),
                    'products_used' => $treatments
                        ->pluck('phytosanitaryTreatment.product.name')
                        ->filter()
                        ->unique()
                        ->values()
                        ->toArray(),
                    'plots_affected' => $treatments
                        ->pluck('plot.name')
                        ->filter()
                        ->unique()
                        ->count(),
                ];

                // Revalidar con los datos actuales antes de generar nada
                app(ReportIssuanceGuard::class)->assertPhytosanitaryReport($treatments);

                // Validar cumplimiento PAC
                $pacValidator = new PacComplianceValidator;
                $pacCompliance = $pacValidator->validateActivities($treatments);

                // Metadata y validez se persisten solo si la emisión termina
                $report->fill(['is_valid' => true, 'report_metadata' => array_merge($stats, [
                    'pac_compliance' => $pacCompliance,
                    'compliance_percentage' => $pacValidator->getCompliancePercentage($pacCompliance),
                ])]);

                // Generar PDF
                $user = \App\Models\User::find($this->userId);
                $pdfPath = $service->generatePDF($report, $user, $treatments, $stats);

                // OPTIMIZACIÓN: Calcular hash sin cargar todo en memoria
                $pdfHash = $this->calculateFileHash($pdfPath);
                $pdfSize = \Illuminate\Support\Facades\Storage::disk('local')->size($pdfPath);

                // Generar firma
                $signatureData = [
                    'type' => 'phytosanitary_treatments',
                    'user_id' => $this->userId,
                    'period_start' => $this->parameters['start_date'],
                    'period_end' => $this->parameters['end_date'],
                    'treatment_ids' => $treatments->pluck('id')->toArray(),
                    'stats' => $stats,
                    'pdf_hash' => $pdfHash,
                    'timestamp' => now()->toIso8601String(),
                    'signature_version' => \App\Models\OfficialReport::VERIFIABLE_SIGNATURE_VERSION,
                ];

                $signatureResult = \App\Models\OfficialReport::generateSignatureHash($signatureData);

                // Actualizar report con datos reales
                $report->update([
                    'signature_hash' => $signatureResult['hash'],
                    'signature_metadata' => [
                        'password_verified' => true,
                        'signed_by_name' => $user->name,
                        'signed_by_email' => $user->email,
                        'signature_algorithm' => 'SHA-256',
                        'signature_version' => $signatureResult['version'],
                        'nonce' => $signatureResult['nonce'],
                        'pdf_hash' => $pdfHash,
                        'signed_payload' => $signatureResult['payload'],
                    ],
                    'pdf_path' => $pdfPath,
                    'pdf_size' => $pdfSize,
                    'is_valid' => true,
                    'processing_status' => 'completed',
                    'completed_at' => now(),
                ]);
            } else {
                // Cuaderno digital completo
                $campaignId = $this->parameters['campaign_id'];
                $campaign = \App\Models\Campaign::findOrFail($campaignId);

                $activitiesQuery = app(ReportActivityLoader::class)->notebookQuery(
                    $this->userId,
                    $campaignId,
                    $this->parameters['start_date'] ?? null,
                    $this->parameters['end_date'] ?? null
                );
                $totalActivities = $activitiesQuery->count();

                // Para grandes volúmenes, cargar por lotes
                $activities = $totalActivities > 1000
                    ? $activitiesQuery->lazy(500)->collect()
                    : $activitiesQuery->get();

                Log::info('Activities loaded for full notebook', [
                    'campaign_id' => $campaignId,
                    'total_activities' => $totalActivities,
                    'memory_usage_mb' => round(memory_get_usage(true) / 1024 / 1024, 2),
                ]);

                app(ReportIssuanceGuard::class)->assertFullNotebook($activities);

                // Estadísticas
                $stats = [
                    'total_activities' => $activities->count(),
                    'phytosanitary_count' => $activities->where('activity_type', 'phytosanitary')->count(),
                    'fertilization_count' => $activities->where('activity_type', 'fertilization')->count(),
                    'irrigation_count' => $activities->where('activity_type', 'irrigation')->count(),
                    'cultural_count' => $activities->where('activity_type', 'cultural')->count(),
                    'observation_count' => $activities->where('activity_type', 'observation')->count(),
                    'harvest_count' => $activities->where('activity_type', 'harvest')->count(),
                ];

                // Validar cumplimiento PAC
                $pacValidator = new PacComplianceValidator;
                $pacCompliance = $pacValidator->validateActivities($activities);

                // Metadata y validez se persisten solo si la emisión termina
                $requestedPeriod = ($this->parameters['start_date'] ?? null) && ($this->parameters['end_date'] ?? null)
                    ? [
                        'period_start' => Carbon::parse($this->parameters['start_date'])->toDateString(),
                        'period_end' => Carbon::parse($this->parameters['end_date'])->toDateString(),
                        'selection' => 'activity_date_or_harvest_overlap',
                    ]
                    : [];
                $report->fill(['is_valid' => true, 'report_metadata' => array_merge($stats, $requestedPeriod, [
                    'campaign_id' => $campaignId,
                    'campaign_name' => $campaign->name,
                    'pac_compliance' => $pacCompliance,
                    'compliance_percentage' => $pacValidator->getCompliancePercentage($pacCompliance),
                ])]);

                // Generar PDF
                $user = \App\Models\User::find($this->userId);
                $service = app(OfficialReportService::class);
                $pdfPath = $service->generateFullNotebookPDF($report, $user, $campaign, $activities, $stats);

                // OPTIMIZACIÓN: Calcular hash sin cargar todo en memoria
                $pdfHash = $this->calculateFileHash($pdfPath);
                $pdfSize = \Illuminate\Support\Facades\Storage::disk('local')->size($pdfPath);

                // Generar firma
                $signatureData = [
                    'type' => 'full_digital_notebook',
                    'user_id' => $this->userId,
                    'campaign_id' => $campaignId,
                    'campaign_name' => $campaign->name,
                    'period_start' => $campaign->start_date->toDateString(),
                    'period_end' => $campaign->end_date->toDateString(),
                    'activity_ids' => $activities->pluck('id')->toArray(),
                    'stats' => $stats,
                    'pdf_hash' => $pdfHash,
                    'timestamp' => now()->toIso8601String(),
                    'signature_version' => \App\Models\OfficialReport::VERIFIABLE_SIGNATURE_VERSION,
                ];

                $signatureResult = \App\Models\OfficialReport::generateSignatureHash($signatureData);

                // Actualizar report con datos reales
                $report->update([
                    'signature_hash' => $signatureResult['hash'],
                    'signature_metadata' => [
                        'password_verified' => true,
                        'signed_by_name' => $user->name,
                        'signed_by_email' => $user->email,
                        'signature_algorithm' => 'SHA-256',
                        'signature_version' => $signatureResult['version'],
                        'nonce' => $signatureResult['nonce'],
                        'pdf_hash' => $pdfHash,
                        'signed_payload' => $signatureResult['payload'],
                    ],
                    'pdf_path' => $pdfPath,
                    'pdf_size' => $pdfSize,
                    'is_valid' => true,
                    'processing_status' => 'completed',
                    'completed_at' => now(),
                ]);
            }

            Log::info('Report generation completed', [
                'report_id' => $this->reportId,
                'memory_usage_mb' => round(memory_get_usage(true) / 1024 / 1024, 2),
                'peak_memory_mb' => round(memory_get_peak_usage(true) / 1024 / 1024, 2),
            ]);

            // Enviar notificación en la app
            try {
                $report->user->notify(new \App\Notifications\ReportGeneratedNotification($report));
            } catch (\Exception $notifError) {
                Log::warning('Failed to send notification', [
                    'report_id' => $this->reportId,
                    'error' => $notifError->getMessage(),
                ]);
            }

            // Enviar email de éxito
            try {
                Mail::to($report->user->email)
                    ->send(new ReportGeneratedMail($report));
            } catch (\Exception $mailError) {
                Log::warning('Failed to send success email', [
                    'report_id' => $this->reportId,
                    'error' => $mailError->getMessage(),
                ]);
            }
        } catch (ReportIssuanceBlockedException $e) {
            // Permanent: only a data correction can change the outcome, so no retry
            Log::warning('Report issuance blocked', ['report_id' => $this->reportId, 'reason' => $e->getMessage()]);
            $this->reportFailure($report, $e->getMessage());
        } catch (\Throwable $e) {
            Log::error('Report generation failed', [
                'report_id' => $this->reportId,
                'error' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            // The report is already signed: only the notification of success failed
            if ($this->wasIssued($report->refresh())) {
                return;
            }

            $this->reportFailure($report, OfficialReport::technicalFailureMessage());

            // Re-lanzar para reintentos automáticos
            throw $e;
        }
    }

    /**
     * Manejar fallo del job (después de todos los reintentos)
     */
    public function failed(\Throwable $exception)
    {
        $report = OfficialReport::find($this->reportId);

        if ($report && ! $this->wasIssued($report)) {
            $report->markAsNotIssued(OfficialReport::technicalFailureMessage());
        }

        Log::critical('Report job permanently failed', [
            'report_id' => $this->reportId,
            'attempts' => $this->tries,
            'error' => $exception->getMessage(),
            'memory_usage_mb' => round(memory_get_usage(true) / 1024 / 1024, 2),
            'peak_memory_mb' => round(memory_get_peak_usage(true) / 1024 / 1024, 2),
        ]);
    }

    private function wasIssued(OfficialReport $report): bool
    {
        return $report->processing_status === 'completed' && $report->signature_metadata !== null;
    }

    private function reportFailure(OfficialReport $report, string $message): void
    {
        // Another delivery may have signed it in the meantime
        if ($this->wasIssued($report->refresh())) {
            return;
        }

        $report->markAsNotIssued($message);

        // Enviar notificación en la app
        try {
            $report->user->notify(new \App\Notifications\ReportFailedNotification($report, $message));
        } catch (\Exception $notifError) {
            Log::warning('Failed to send failure notification', [
                'report_id' => $this->reportId,
                'error' => $notifError->getMessage(),
            ]);
        }

        // Enviar email de error
        try {
            Mail::to($report->user->email)
                ->send(new ReportGenerationFailedMail($report, $message));
        } catch (\Exception $mailError) {
            Log::warning('Failed to send error email', [
                'report_id' => $this->reportId,
                'error' => $mailError->getMessage(),
            ]);
        }
    }

    /**
     * Calcular hash de archivo sin cargar todo en memoria
     * Optimización para archivos grandes (PDFs)
     */
    private function calculateFileHash(string $filePath): string
    {
        // Usar Storage para obtener el path correcto (funciona con fake en tests)
        $fullPath = \Illuminate\Support\Facades\Storage::disk('local')->path($filePath);

        if (! file_exists($fullPath)) {
            // Fallback: intentar con storage_path si el método anterior falla
            $fullPath = storage_path('app/'.$filePath);
            if (! file_exists($fullPath)) {
                throw new \Exception("Archivo no encontrado: {$filePath}");
            }
        }

        $hash = hash_init('sha256');
        $stream = fopen($fullPath, 'rb');

        if (! $stream) {
            throw new \Exception(__('No se pudo abrir el archivo para calcular hash'));
        }

        // Leer en chunks de 8KB para no cargar todo en memoria
        while (! feof($stream)) {
            $chunk = fread($stream, 8192);
            if ($chunk !== false) {
                hash_update($hash, $chunk);
            }
        }

        fclose($stream);

        return hash_final($hash);
    }
}
