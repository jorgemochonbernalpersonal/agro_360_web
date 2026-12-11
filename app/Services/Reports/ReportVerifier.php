<?php

namespace App\Services\Reports;

use App\Enums\ReportVerificationState;
use App\Models\OfficialReport;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class ReportVerifier
{
    public function verify(OfficialReport $report): ReportVerificationState
    {
        if (! $report->isValid()) {
            return ReportVerificationState::Invalidated;
        }

        try {
            $metadata = $report->signature_metadata ?? [];

            if (isset($metadata['signed_payload']) || $this->declaresVerifiableVersion($metadata)) {
                return $this->verifyAuthenticated($report, $metadata);
            }

            return $this->verifyLegacy($report, $metadata);
        } catch (\Throwable $e) {
            Log::error('Error verificando integridad del informe', [
                'report_id' => $report->id,
                'error' => $e->getMessage(),
            ]);

            return ReportVerificationState::Unverifiable;
        }
    }

    private function declaresVerifiableVersion(array $metadata): bool
    {
        $version = $metadata['signature_version'] ?? null;

        return is_string($version)
            && version_compare($version, OfficialReport::VERIFIABLE_SIGNATURE_VERSION, '>=');
    }

    private function verifyAuthenticated(OfficialReport $report, array $metadata): ReportVerificationState
    {
        $payload = $metadata['signed_payload'] ?? null;

        if (! is_array($payload) || ! $this->payloadIsAuthentic($report, $payload, $metadata)) {
            return ReportVerificationState::Unverifiable;
        }

        if (! $report->pdfExists()) {
            return ReportVerificationState::SignatureOnly;
        }

        $currentHash = hash('sha256', Storage::disk('local')->get($report->pdf_path));

        return hash_equals((string) $payload['pdf_hash'], $currentHash)
            ? ReportVerificationState::Authenticated
            : ReportVerificationState::Unverifiable;
    }

    private function payloadIsAuthentic(OfficialReport $report, array $payload, array $metadata): bool
    {
        if (! OfficialReport::verifySignatureHash($payload, $report->signature_hash)) {
            return false;
        }

        return $this->declaresVerifiableVersion($payload)
            && ($payload['type'] ?? null) === $report->report_type
            && (int) ($payload['user_id'] ?? 0) === (int) $report->user_id
            && ($payload['pdf_hash'] ?? null) === ($metadata['pdf_hash'] ?? false)
            && ($payload['nonce'] ?? null) === ($metadata['nonce'] ?? false)
            && ($payload['signature_version'] ?? null) === ($metadata['signature_version'] ?? false)
            && $this->payloadMatchesDisplayedData($report, $payload);
    }

    private function payloadMatchesDisplayedData(OfficialReport $report, array $payload): bool
    {
        if (isset($payload['campaign_id'])
            && (string) $payload['campaign_id'] !== (string) ($report->report_metadata['campaign_id'] ?? '')) {
            return false;
        }

        if ($report->report_type !== 'phytosanitary_treatments') {
            return true;
        }

        return ($payload['period_start'] ?? null) === $report->period_start->toDateString()
            && ($payload['period_end'] ?? null) === $report->period_end->toDateString();
    }

    private function verifyLegacy(OfficialReport $report, array $metadata): ReportVerificationState
    {
        $pdfHash = $metadata['pdf_hash'] ?? null;

        if (! $pdfHash) {
            return ReportVerificationState::Unverifiable;
        }

        if ($report->pdfExists()) {
            $currentHash = hash('sha256', Storage::disk('local')->get($report->pdf_path));

            return $pdfHash === $currentHash ? ReportVerificationState::Limited : ReportVerificationState::Unverifiable;
        }

        return ReportVerificationState::Unverifiable;
    }
}
