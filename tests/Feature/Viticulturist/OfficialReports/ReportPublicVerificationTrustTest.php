<?php

namespace Tests\Feature\Viticulturist\OfficialReports;

use App\Enums\ReportVerificationState;
use App\Http\Controllers\ReportVerificationController;
use App\Jobs\GenerateOfficialReportJob;
use App\Models\AgriculturalActivity;
use App\Models\DigitalSignature;
use App\Models\OfficialReport;
use App\Models\PhytosanitaryTreatment;
use App\Models\SigpacCode;
use App\Services\OfficialReportService;
use App\Services\Reports\ReportVerifier;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Viticulturist\PhytosanitaryProducts\Concerns\HistoricalForeignProductScenario;
use Tests\TestCase;

/**
 * Public verification contract: signature 1.1 documents are authenticated with APP_KEY over the stored signed payload and
 * the PDF bytes; historical 1.0 documents only get a limited PDF-hash check and are never presented as authenticated.
 * Synthetic data and the test database only.
 */
class ReportPublicVerificationTrustTest extends TestCase
{
    use HistoricalForeignProductScenario, RefreshDatabase;

    private const PASSWORD = 'firma-secreta';

    private const NOTEBOOK = 'full_digital_notebook';

    private const PERIOD = ['start_date' => '2026-05-01', 'end_date' => '2026-05-31'];

    private const PHYTO = 'phytosanitary_treatments';

    private const AUTHENTICATED = 'Informe verificado';

    private const SIGNATURE_ONLY = 'Firma autenticada. El archivo PDF no está disponible';

    private const LIMITED = 'Verificación limitada';

    private const UNVERIFIABLE = 'No se ha podido verificar este informe';

    private const INVALIDATED = 'Este informe ha sido invalidado';

    private const STATS = ['total_activities', 'phytosanitary_count', 'fertilization_count', 'irrigation_count', 'cultural_count', 'observation_count', 'harvest_count'];

    private const OTHER_KEY = 'base64:a2tra2tra2tra2tra2tra2tra2tra2tra2tra2tra2s=';

    private bool $preventedLazyLoading;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->setDate(2026, 6, 20)->setTime(10, 0));
        Storage::fake('local');
        Mail::fake();
        Notification::fake();
        $this->preventedLazyLoading = Model::preventsLazyLoading();
        Model::preventLazyLoading(false);
        $this->fakePdfEngine();
        $this->scenario();
        DigitalSignature::createOrUpdateForUser($this->owner->id, self::PASSWORD);
        $this->plot->update(['area' => 5]);
        $this->plot->sigpacCodes()->attach(SigpacCode::create(['code' => '2807900000100001001'])->id);
    }

    protected function tearDown(): void
    {
        Model::preventLazyLoading($this->preventedLazyLoading);

        parent::tearDown();
    }

    public static function newDocuments(): array
    {
        return [
            'notebook with a period' => [self::NOTEBOOK, self::PERIOD],
            'notebook without a period' => [self::NOTEBOOK, []],
            'phytosanitary report' => [self::PHYTO, self::PERIOD],
        ];
    }

    public static function historicalDocuments(): array
    {
        return [
            'notebook of the whole campaign' => ['notebook_whole_campaign'],
            'notebook of a batch period' => ['notebook_batch_period'],
            'phytosanitary report of a period' => ['phytosanitary_period'],
        ];
    }

    #[DataProvider('newDocuments')]
    public function test_1_11_12_13_an_intact_new_document_is_authenticated_and_stores_the_signed_payload(string $type, array $dates): void
    {
        $this->treat('2026-05-10');
        $report = $this->issue($type, $dates);

        $this->assertSame('1.1', $report->signature_metadata['signature_version']);
        $this->assertSame($report->signature_metadata['nonce'], $report->signature_metadata['signed_payload']['nonce']);
        $this->assertSame($report->signature_metadata['pdf_hash'], $report->signature_metadata['signed_payload']['pdf_hash']);
        $this->assertSame(hash('sha256', $this->pdf($report)), $report->signature_metadata['pdf_hash']);
        $this->assertState($report, ReportVerificationState::Authenticated, self::AUTHENTICATED);
    }

    #[DataProvider('newDocuments')]
    public function test_2_a_modified_pdf_is_not_verifiable(string $type, array $dates): void
    {
        $this->treat('2026-05-10');
        $report = $this->issue($type, $dates);
        $this->storePdf($report, $this->pdf($report).' ');

        $this->assertState($report, ReportVerificationState::Unverifiable, self::UNVERIFIABLE);
    }

    #[DataProvider('newDocuments')]
    public function test_3_a_modified_pdf_with_its_hash_updated_is_not_verifiable(string $type, array $dates): void
    {
        $this->treat('2026-05-10');
        $report = $this->issue($type, $dates);
        $forged = $this->pdf($report).' ';
        $forgedHash = hash('sha256', $forged);
        $this->storePdf($report, $forged);

        $metadata = $report->signature_metadata;
        $metadata['pdf_hash'] = $forgedHash;
        $report->update(['signature_metadata' => $metadata]);
        $this->assertState($report, ReportVerificationState::Unverifiable, self::UNVERIFIABLE);

        $metadata['signed_payload']['pdf_hash'] = $forgedHash;
        $report->update(['signature_metadata' => $metadata]);
        $this->assertState($report, ReportVerificationState::Unverifiable, self::UNVERIFIABLE);
    }

    #[DataProvider('newDocuments')]
    public function test_4_a_modified_signature_hash_is_not_verifiable(string $type, array $dates): void
    {
        $this->treat('2026-05-10');
        $report = $this->issue($type, $dates);
        $report->update(['signature_hash' => str_repeat('a', 64)]);

        $this->assertState($report, ReportVerificationState::Unverifiable, self::UNVERIFIABLE);
    }

    #[DataProvider('newDocuments')]
    public function test_5_a_wrong_app_key_makes_a_new_document_unverifiable_and_the_right_key_restores_it(string $type, array $dates): void
    {
        $this->treat('2026-05-10');
        $report = $this->issue($type, $dates);
        $key = config('app.key');

        config(['app.key' => self::OTHER_KEY]);
        $this->assertState($report, ReportVerificationState::Unverifiable, self::UNVERIFIABLE);

        config(['app.key' => $key]);
        $this->assertState($report, ReportVerificationState::Authenticated, self::AUTHENTICATED);
    }

    public function test_6_altered_authenticated_metadata_is_not_verifiable(): void
    {
        $this->treat('2026-05-10');
        $report = $this->issueNotebook(self::PERIOD);
        $original = $report->signature_metadata;

        $mutations = [
            'nonce' => fn (array $m) => [...$m, 'nonce' => str_repeat('0', 32)],
            'metadata version' => fn (array $m) => [...$m, 'signature_version' => '1.2'],
            'metadata pdf hash' => fn (array $m) => [...$m, 'pdf_hash' => str_repeat('b', 64)],
            'payload user' => fn (array $m) => [...$m, 'signed_payload' => [...$m['signed_payload'], 'user_id' => $this->owner->id + 1]],
            'payload type' => fn (array $m) => [...$m, 'signed_payload' => [...$m['signed_payload'], 'type' => self::PHYTO]],
            'payload stats' => fn (array $m) => [...$m, 'signed_payload' => [...$m['signed_payload'], 'stats' => ['total_activities' => 99]]],
            'payload activities' => fn (array $m) => [...$m, 'signed_payload' => [...$m['signed_payload'], 'activity_ids' => [999999]]],
            'payload timestamp' => fn (array $m) => [...$m, 'signed_payload' => [...$m['signed_payload'], 'timestamp' => '2001-01-01T00:00:00+00:00']],
            'payload removed' => fn (array $m) => array_diff_key($m, ['signed_payload' => true]),
            'payload not an array' => fn (array $m) => [...$m, 'signed_payload' => 'x'],
            'pdf hash removed' => fn (array $m) => array_diff_key($m, ['pdf_hash' => true]),
        ];

        foreach ($mutations as $name => $mutate) {
            $report->update(['signature_metadata' => $mutate($original)]);
            $this->assertState($report, ReportVerificationState::Unverifiable, self::UNVERIFIABLE, $name);
        }

        $report->update(['signature_metadata' => $original]);
        $this->assertState($report, ReportVerificationState::Authenticated, self::AUTHENTICATED);
    }

    public function test_6_a_signed_payload_moved_to_a_report_of_another_holder_is_not_verifiable(): void
    {
        $this->treat('2026-05-10');
        $report = $this->issueNotebook(self::PERIOD);
        $report->update(['user_id' => \App\Models\User::factory()->create()->id]);

        $this->assertState($report, ReportVerificationState::Unverifiable, self::UNVERIFIABLE);
    }

    public function test_6_downgrading_a_new_document_to_1_0_never_presents_it_as_authenticated(): void
    {
        $this->treat('2026-05-10');
        $report = $this->issueNotebook(self::PERIOD);
        $metadata = array_diff_key($report->signature_metadata, ['signed_payload' => true]);
        $report->update(['signature_metadata' => [...$metadata, 'signature_version' => '1.0']]);

        $this->assertState($report, ReportVerificationState::Limited, self::LIMITED);
    }

    public function test_7_display_only_metadata_is_not_authenticated_and_the_page_says_so(): void
    {
        $this->treat('2026-05-10');
        $report = $this->issueNotebook(self::PERIOD);
        $metadata = [...$report->signature_metadata, 'signed_by_name' => 'Otro', 'signed_by_email' => 'otro@example.test', 'signature_algorithm' => 'MD5', 'password_verified' => false];
        $report->update([
            'signature_metadata' => $metadata,
            'report_metadata' => [...$report->report_metadata, 'campaign_name' => 'Falsa', 'total_activities' => 42, 'period_start' => '2019-01-01'],
            'period_start' => '2001-01-01', 'pdf_size' => 1,
        ]);

        $this->assertState($report, ReportVerificationState::Authenticated, self::AUTHENTICATED);
        $this->get(route('reports.verify', $report->verification_code))->assertSee('no forman parte de la comprobación de firma', false);
    }

    public function test_7_the_campaign_and_the_phytosanitary_period_are_bound_to_the_signed_payload(): void
    {
        $this->treat('2026-05-10');
        $notebook = $this->issueNotebook(self::PERIOD);
        $notebook->update(['report_metadata' => [...$notebook->report_metadata, 'campaign_id' => $this->campaign->id + 1000]]);
        $this->assertState($notebook, ReportVerificationState::Unverifiable, self::UNVERIFIABLE);

        $phyto = $this->issue(self::PHYTO, self::PERIOD);
        $phyto->update(['period_start' => '2026-05-02']);
        $this->assertState($phyto, ReportVerificationState::Unverifiable, self::UNVERIFIABLE);
    }

    #[DataProvider('historicalDocuments')]
    public function test_8_a_historical_document_gets_a_limited_verification_and_nothing_is_rewritten(string $name): void
    {
        $fixture = $this->fixture($name);
        $report = $this->persistHistorical($fixture);
        $before = $this->frozen($report);

        $this->assertTrue(OfficialReport::verifySignatureHash($fixture['signed_payload'], $report->signature_hash), 'the historical signature is genuine for the test key');
        $this->assertState($report, ReportVerificationState::Limited, self::LIMITED);
        $this->assertSame($before, $this->frozen($report->fresh()));

        config(['app.key' => self::OTHER_KEY]);
        $this->assertState($report, ReportVerificationState::Limited, self::LIMITED);
    }

    #[DataProvider('historicalDocuments')]
    public function test_9_a_limited_document_never_claims_authenticity_even_when_hash_and_pdf_are_forged_together(string $name): void
    {
        $report = $this->persistHistorical($this->fixture($name));
        $forged = $this->pdf($report).' ';
        $this->storePdf($report, $forged);
        $report->update(['signature_metadata' => [...$report->signature_metadata, 'pdf_hash' => hash('sha256', $forged)], 'signature_hash' => str_repeat('a', 64)]);

        $this->assertState($report, ReportVerificationState::Limited, self::LIMITED);
    }

    #[DataProvider('historicalDocuments')]
    public function test_9_a_historical_document_with_a_modified_pdf_is_not_verifiable(string $name): void
    {
        $report = $this->persistHistorical($this->fixture($name));
        $this->storePdf($report, $this->pdf($report).' ');

        $this->assertState($report, ReportVerificationState::Unverifiable, self::UNVERIFIABLE);
    }

    public function test_9_historical_metadata_without_nonce_and_version_is_limited_and_without_pdf_hash_is_not_verifiable(): void
    {
        $fixture = $this->fixture('notebook_whole_campaign');
        $incomplete = $fixture;
        $incomplete['report']['signature_metadata'] = array_diff_key($fixture['report']['signature_metadata'], array_flip(['nonce', 'signature_version']));
        $this->assertState($this->persistHistorical($incomplete), ReportVerificationState::Limited, self::LIMITED);

        $report = OfficialReport::query()->latest('id')->first();
        $report->update(['signature_metadata' => array_diff_key($report->signature_metadata, ['pdf_hash' => true])]);
        $this->assertState($report, ReportVerificationState::Unverifiable, self::UNVERIFIABLE);
    }

    #[DataProvider('newDocuments')]
    public function test_10_without_a_pdf_a_new_document_keeps_an_authenticated_signature_without_claiming_pdf_integrity(string $type, array $dates): void
    {
        $this->treat('2026-05-10');
        $report = $this->issue($type, $dates);
        Storage::disk('local')->delete($report->pdf_path);

        $this->assertState($report, ReportVerificationState::SignatureOnly, self::SIGNATURE_ONLY);

        $report->update(['signature_hash' => str_repeat('a', 64)]);
        $this->assertState($report, ReportVerificationState::Unverifiable, self::UNVERIFIABLE);

        $report->update(['signature_hash' => $this->originalHash($report)]);
        config(['app.key' => self::OTHER_KEY]);
        $this->assertState($report, ReportVerificationState::Unverifiable, self::UNVERIFIABLE);
    }

    public function test_10_without_a_pdf_a_historical_document_is_not_verifiable_even_when_its_payload_could_be_rebuilt(): void
    {
        $historical = $this->persistHistorical($this->fixture('notebook_whole_campaign'));
        Storage::disk('local')->delete($historical->pdf_path);
        $this->assertState($historical, ReportVerificationState::Unverifiable, self::UNVERIFIABLE);

        $this->treat('2026-05-10');
        $report = $this->issueNotebook([]);
        $payload = [...$report->signature_metadata['signed_payload'], 'signature_version' => '1.0'];
        $metadata = [...array_diff_key($report->signature_metadata, ['signed_payload' => true]), 'signature_version' => '1.0'];
        $report->update([
            'signature_hash' => OfficialReport::generateSignatureHash($payload)['hash'],
            'signature_metadata' => $metadata, 'signed_at' => Carbon::parse($payload['timestamp']),
        ]);
        Storage::disk('local')->delete($report->pdf_path);

        $this->assertState($report, ReportVerificationState::Unverifiable, self::UNVERIFIABLE);
    }

    public function test_the_statistics_and_the_legal_claim_are_only_shown_for_authenticated_signatures(): void
    {
        $this->treat('2026-05-10');
        $report = $this->issueNotebook(self::PERIOD);
        $this->get(route('reports.verify', $report->verification_code))->assertSee('Estadísticas del Informe', false)->assertSee('clave del sistema', false);

        $historical = $this->persistHistorical($this->fixture('notebook_whole_campaign'));
        $this->get(route('reports.verify', $historical->verification_code))->assertDontSee('Estadísticas del Informe', false)->assertDontSee('clave del sistema', false);
    }

    #[DataProvider('newDocuments')]
    public function test_the_public_page_and_its_view_data_never_expose_the_signing_ip_or_the_nif(string $type, array $dates): void
    {
        $this->treat('2026-05-10');
        $report = $this->issue($type, $dates);
        $report->update(['signed_ip' => '203.0.113.77']);

        $this->assertNoPersonalIdentifiers($report);

        $historical = $this->persistHistorical($this->fixture('notebook_whole_campaign'));
        $historical->update(['signed_ip' => '198.51.100.9']);
        $this->assertNoPersonalIdentifiers($historical, ['198.51.100.9']);

        $this->assertSame('203.0.113.77', $report->fresh()->signed_ip, 'the stored data is not deleted');
    }

    public function test_the_public_page_keeps_the_holder_name_and_the_document_controls(): void
    {
        $this->treat('2026-05-10');
        $report = $this->issueNotebook(self::PERIOD);

        $this->get(route('reports.verify', $report->verification_code))
            ->assertSee($this->owner->name, false)->assertSee($report->signature_hash, false)->assertSee('Verificaciones:', false)
            ->assertDontSee('IP:', false)->assertDontSee('NIF', false);
    }

    public function test_the_limited_state_is_a_warning_and_is_not_reported_as_valid_to_view_consumers(): void
    {
        $historical = $this->persistHistorical($this->fixture('notebook_whole_campaign'));
        $response = $this->get(route('reports.verify', $historical->verification_code));

        $this->assertFalse($response->viewData('is_valid'));
        $this->assertTrue($response->viewData('integrity_valid'));
        $response->assertSee('no acredita la autenticidad', false)->assertSee('bg-yellow-50', false)->assertDontSee('bg-green-50', false);

        $this->treat('2026-05-10');
        $new = $this->issueNotebook(self::PERIOD);
        $this->assertTrue($this->get(route('reports.verify', $new->verification_code))->viewData('is_valid'));
    }

    public function test_6_the_downgrade_matrix_of_a_new_document(): void
    {
        $this->treat('2026-05-10');
        $report = $this->issueNotebook(self::PERIOD);
        $metadata = $report->signature_metadata;
        $without = fn (array $keys, array $extra = []) => [...array_diff_key($metadata, array_flip($keys)), ...$extra];

        $cases = [
            'A payload removed, version kept' => [$without(['signed_payload']), ReportVerificationState::Unverifiable],
            'B version 1.0, payload kept' => [$without([], ['signature_version' => '1.0']), ReportVerificationState::Unverifiable],
            'C payload removed and version 1.0' => [$without(['signed_payload'], ['signature_version' => '1.0']), ReportVerificationState::Limited],
            'C2 payload removed and version removed' => [$without(['signed_payload', 'signature_version']), ReportVerificationState::Limited],
        ];

        foreach ($cases as $case => [$changed, $expected]) {
            $report->update(['signature_metadata' => $changed]);
            $this->assertState($report, $expected, $expected === ReportVerificationState::Limited ? self::LIMITED : self::UNVERIFIABLE, $case);
        }
    }

    public function test_6_a_downgraded_new_document_has_no_persistent_marker_that_tells_it_from_a_legitimate_1_0(): void
    {
        $this->treat('2026-05-10');
        $report = $this->issueNotebook(self::PERIOD);
        $downgraded = [...array_diff_key($report->signature_metadata, ['signed_payload' => true]), 'signature_version' => '1.0'];
        $legitimate = $this->fixture('notebook_whole_campaign')['report']['signature_metadata'];

        $this->assertSame(array_keys($legitimate), array_keys($downgraded), 'same metadata keys: nothing independent identifies a 1.1 document once stripped');
    }

    public function test_the_public_page_has_no_unaccredited_certification_claims_in_any_state(): void
    {
        $this->treat('2026-05-10');
        $new = $this->issueNotebook(self::PERIOD);
        $historical = $this->persistHistorical($this->fixture('notebook_whole_campaign'));

        foreach ([$new, $historical] as $report) {
            $this->get(route('reports.verify', $report->verification_code))
                ->assertDontSee('sistema certificado', false)->assertDontSee('No repudio', false)->assertDontSee('Autenticidad:', false)
                ->assertDontSee('TSA', false)->assertDontSee('Real Decreto', false);
        }
    }

    #[DataProvider('newDocuments')]
    public function test_14_15_an_invalidated_report_is_never_trusted(string $type, array $dates): void
    {
        $this->treat('2026-05-10');
        $report = $this->issue($type, $dates);

        $report->update(['is_valid' => false]);
        $this->assertState($report, ReportVerificationState::Invalidated, self::INVALIDATED);

        $report->update(['is_valid' => true, 'invalidated_at' => now(), 'invalidation_reason' => 'Error de datos']);
        $this->assertState($report, ReportVerificationState::Invalidated, 'Contacte con la entidad emisora');
        $this->get(route('reports.verify', $report->verification_code))->assertDontSee('Error de datos', false)->assertDontSee('Motivo:', false);
        $this->assertSame('Error de datos', $report->fresh()->invalidation_reason);
    }

    public function test_the_invalidation_reason_is_never_published_and_stays_stored(): void
    {
        $this->treat('2026-05-10');
        $report = $this->issueNotebook(self::PERIOD);
        $secret = 'Cliente Pérez 600123456 factura interna 77';
        $report->update(['is_valid' => false, 'invalidated_at' => now(), 'invalidation_reason' => $secret]);

        $response = $this->get(route('reports.verify', $report->verification_code))->assertOk()->assertSee('Este informe ha sido invalidado. Contacte con la entidad emisora si necesita más información.', false);
        $response->assertDontSee('Pérez', false)->assertDontSee('600123456', false);
        $this->assertStringNotContainsString($secret, json_encode($response->viewData('message')));
        $this->assertSame($secret, $report->fresh()->invalidation_reason);
        $this->assertTrue($report->fresh()->invalidated_at !== null);
    }

    public function test_the_public_statistics_are_a_whitelist_of_aggregate_counts(): void
    {
        $this->treat('2026-05-10');
        $report = $this->issueNotebook(self::PERIOD);
        $metadata = array_merge($report->report_metadata, [
            'campaign_name' => 'Campaña privada Zeta', 'internal_error' => 'SQLSTATE[HY000] trace /var/www/secret.php',
            'pac_compliance' => ['x' => 'dato-pac-oculto'], 'contact_email' => 'dueno@ejemplo.test', 'total_activities_note' => 'texto libre',
            'harvest_count' => '12', 'plots_affected' => 4, 'total_area_treated' => 9.5,
        ]);
        $report->update(['report_metadata' => $metadata]);

        $response = $this->get(route('reports.verify', $report->verification_code))->assertOk();
        $statistics = $response->viewData('info')['statistics'];
        $response->assertSee('Estadísticas del Informe', false)->assertSee('Total de actividades', false);
        foreach (['Campaña privada Zeta', 'SQLSTATE', 'secret.php', 'dato-pac-oculto', 'dueno@ejemplo.test', 'texto libre'] as $needle) {
            $response->assertDontSee($needle, false);
            $this->assertStringNotContainsString($needle, json_encode($statistics, JSON_UNESCAPED_UNICODE));
        }
        $this->assertSame([], array_diff(array_keys($statistics), array_keys(ReportVerificationController::PUBLIC_STATISTICS)));
        $this->assertContainsOnly('int', $statistics);
        $this->assertArrayNotHasKey('harvest_count', $statistics, 'a non-integer value is not published even under a whitelisted key');
        $this->assertSame($metadata['total_activities'], $statistics['total_activities'], 'the technical key survives until the view translates its label');
    }

    public function test_two_statistics_with_the_same_translated_label_are_still_listed_separately(): void
    {
        $this->treat('2026-05-10');
        $report = $this->issueNotebook(self::PERIOD);
        $report->update(['report_metadata' => array_merge($report->report_metadata, ['irrigation_count' => 31, 'harvest_count' => 47])]);
        $translator = app('translator');
        $loaded = new \ReflectionProperty($translator, 'loaded');
        $loaded->setValue($translator, array_replace_recursive($loaded->getValue($translator), ['*' => ['*' => ['es' => ['Riegos' => 'Misma etiqueta', 'Cosechas' => 'Misma etiqueta']]]]));

        $response = $this->get(route('reports.verify', $report->verification_code))->assertOk();

        $this->assertSame(31, $response->viewData('info')['statistics']['irrigation_count']);
        $this->assertSame(47, $response->viewData('info')['statistics']['harvest_count']);
        $response->assertSeeInOrder(['Misma etiqueta:', '31'], false)->assertSeeInOrder(['Misma etiqueta:', '47'], false);
        $this->assertSame(2, substr_count($response->getContent(), 'Misma etiqueta:'));
    }

    public static function locales(): array
    {
        return [
            'es' => ['es', 'Informe verificado. La firma técnica', 'Total de actividades', 'Todos los derechos reservados', 'Este informe ha sido invalidado'],
            'en' => ['en', 'Report verified. The system', 'Total activities', 'All rights reserved', 'This report has been invalidated'],
            'ca' => ['ca', 'Informe verificat. La signatura', "Total d'activitats", 'Tots els drets reservats', 'Aquest informe ha estat invalidat'],
            'eu' => ['eu', 'Txostena egiaztatu da', 'Jarduera guztiak', 'Eskubide guztiak erreserbatuta', 'Txosten hau baliogabetu da'],
            'gl' => ['gl', 'Informe verificado. A sinatura', 'Total de actividades', 'Todos os dereitos reservados', 'Este informe foi invalidado'],
        ];
    }

    #[DataProvider('locales')]
    public function test_the_public_page_is_rendered_in_each_supported_language(string $locale, string $verified, string $statistic, string $footer, string $invalidated): void
    {
        $this->treat('2026-05-10');
        $report = $this->issueNotebook(self::PERIOD);
        $spanish = ['Informe verificado. La firma técnica', 'Estadísticas del Informe', 'Todos los derechos reservados', 'Información del Informe', 'Verificaciones:', 'Qué se ha comprobado en esta consulta'];
        $spanish = in_array($locale, ['en', 'ca', 'eu'], true) ? [...$spanish, 'veces'] : $spanish;

        $page = $this->withSession(['locale' => $locale])->get(route('reports.verify', $report->verification_code))->assertOk()
            ->assertSee('<html lang="'.$locale.'">', false)->assertSee($verified, false)->assertSee($statistic)->assertSee($footer);
        foreach ($locale === 'es' ? [] : $spanish as $text) {
            $page->assertDontSee($text, false);
        }
        $page->assertDontSee(':count', false);

        $report->update(['is_valid' => false, 'invalidated_at' => now(), 'invalidation_reason' => 'motivo interno']);
        $this->withSession(['locale' => $locale])->get(route('reports.verify', $report->verification_code))->assertSee($invalidated)->assertDontSee('motivo interno', false);
    }

    public function test_every_translation_key_used_by_the_public_page_and_the_signature_copy_exists_in_all_locales(): void
    {
        $sources = ['app/Http/Controllers/ReportVerificationController.php', 'resources/views/reports/verification-result.blade.php'];
        $required = ['Autenticidad de la firma:', 'Comprobación técnica de la firma', 'Estado de verificación consultable por QR', 'Trazabilidad de la emisión e integridad técnica del documento', ':count veces', 'Todos los derechos reservados',
            '🔐 FIRMA TÉCNICA Y ESTADO DE VERIFICACIÓN', '🔐 Firma técnica y estado de verificación', 'DOCUMENTO GENERADO Y FIRMADO TÉCNICAMENTE POR AGRO365', ...array_values(ReportVerificationController::PUBLIC_STATISTICS)];
        $reportKeys = [];
        foreach ($sources as $source) {
            preg_match_all("/__\\('((?:[^'\\\\]|\\\\.)*)'/", file_get_contents(base_path($source)), $found);
            $reportKeys = array_merge($reportKeys, array_map(fn ($key) => stripslashes($key), $found[1]));
        }
        foreach (['es', 'en', 'ca', 'eu', 'gl'] as $locale) {
            $translations = json_decode(file_get_contents(resource_path("lang/{$locale}.json")), true);
            foreach (array_unique([...$required, ...$reportKeys]) as $key) {
                $this->assertArrayHasKey($key, $translations, "{$locale}: {$key}");
            }
        }
    }

    public function test_the_verification_result_does_not_depend_on_having_statistics(): void
    {
        $this->treat('2026-05-10');
        $report = $this->issueNotebook(self::PERIOD);
        $report->update(['report_metadata' => ['campaign_id' => $report->report_metadata['campaign_id']]]);

        $response = $this->get(route('reports.verify', $report->verification_code))->assertOk()->assertSee(self::AUTHENTICATED, false)->assertDontSee('Estadísticas del Informe', false);
        $this->assertSame([], $response->viewData('info')['statistics']);
        $this->assertTrue($response->viewData('is_valid'));
    }

    #[DataProvider('newDocuments')]
    public function test_new_pdfs_carry_no_unaccredited_certification_claims(string $type, array $dates): void
    {
        $this->treat('2026-05-10');
        $html = $this->pdf($this->issue($type, $dates));

        foreach (['sistema certificado', 'Sistema Certificado', 'conforme al Real Decreto', 'firmado electrónicamente', 'No repudio', 'invalidará la firma electrónica', 'Gestión Agrícola Certificado', 'FIRMA ELECTRÓNICA', 'Firma Electrónica', 'FIRMADO ELECTRÓNICAMENTE'] as $claim) {
            $this->assertStringNotContainsString($claim, $html, $claim);
        }
        $this->assertStringContainsString('generado por Agro365', $html);
        $this->assertStringContainsString('no equivale a una firma electrónica cualificada', $html);
        $this->assertStringContainsString('ni certifica el cumplimiento fitosanitario', $html);
        $this->assertStringContainsString('código QR', $html);
    }

    public function test_no_official_pdf_template_keeps_the_unaccredited_claims(): void
    {
        foreach (glob(resource_path('views/reports/*official*.blade.php')) as $template) {
            $source = file_get_contents($template);
            foreach (['sistema certificado', 'Sistema Certificado', 'conforme al Real Decreto', 'Agrícola Certificado', 'invalidará la firma electrónica', 'FIRMA ELECTRÓNICA', 'Firma Electrónica', 'FIRMADO ELECTRÓNICAMENTE'] as $claim) {
                $this->assertStringNotContainsString($claim, $source, basename($template).': '.$claim);
            }
        }
    }

    public function test_an_unknown_code_is_reported_as_not_found(): void
    {
        $this->get(route('reports.verify', 'NO-EXISTE'))->assertOk()->assertSee('Informe No Encontrado', false);
    }

    private function assertNoPersonalIdentifiers(OfficialReport $report, array $extraIps = []): void
    {
        $response = $this->get(route('reports.verify', $report->verification_code))->assertOk();
        $fresh = $report->fresh();
        $needles = [$fresh->signed_ip, $this->owner->email, ...$extraIps];
        $response->assertDontSee('NIF', false);

        foreach (array_filter($needles) as $needle) {
            $response->assertDontSee($needle, false);
            $this->assertStringNotContainsString($needle, json_encode(array_diff_key($response->original->getData(), ['__env' => 1, 'app' => 1, 'errors' => 1])), 'view data: '.$needle);
        }
        $response->assertViewMissing('report');
        foreach (array_diff_key($response->original->getData(), ['__env' => 1, 'app' => 1, 'errors' => 1]) as $name => $value) {
            $this->assertNotInstanceOf(Model::class, $value, 'no model reaches the view: '.$name);
        }
    }

    private function assertState(OfficialReport $report, ReportVerificationState $state, string $text, string $case = ''): void
    {
        $this->assertSame($state, app(ReportVerifier::class)->verify($report->fresh()), $case);

        $page = $this->get(route('reports.verify', $report->verification_code))->assertOk()->assertSee($text, false)->assertDontSee('No repudio', false);

        if ($state !== ReportVerificationState::Authenticated) {
            $page->assertDontSee(self::AUTHENTICATED, false);
        }

        $page->assertDontSee('válido y auténtico', false)->assertDontSee('sistema certificado', false)->assertDontSee('Real Decreto 1311/2012', false);
    }

    private function originalHash(OfficialReport $report): string
    {
        return OfficialReport::generateSignatureHash($report->signature_metadata['signed_payload'])['hash'];
    }

    private function storePdf(OfficialReport $report, string $content): void
    {
        Storage::disk('local')->put($report->pdf_path, $content);
    }

    /** @return array<string, mixed> */
    private function frozen(OfficialReport $report): array
    {
        return [
            $report->signature_hash, $report->signature_metadata, $report->report_metadata, $report->pdf_path, $report->pdf_size,
            $report->period_start->toDateString(), $report->period_end->toDateString(), $report->signed_at->toDateTimeString(),
            hash('sha256', Storage::disk('local')->get($report->pdf_path)),
        ];
    }

    private function fixture(string $name): array
    {
        return json_decode(gzdecode(file_get_contents(__DIR__.'/../../../Fixtures/OfficialReports/head-cec05b15/'.$name.'.json.gz')), true, flags: JSON_THROW_ON_ERROR);
    }

    private function persistHistorical(array $fixture): OfficialReport
    {
        $stored = $fixture['report'];
        Storage::disk('local')->put($stored['pdf_path'], base64_decode($fixture['pdf_base64'], true));

        $report = new OfficialReport;
        $report->forceFill([
            'user_id' => $this->owner->id, 'report_type' => $stored['report_type'],
            'period_start' => $stored['period_start'], 'period_end' => $stored['period_end'],
            'signature_hash' => $stored['signature_hash'], 'signature_metadata' => $stored['signature_metadata'],
            'report_metadata' => $stored['report_metadata'], 'verification_code' => $stored['verification_code'],
            'signed_at' => $stored['signed_at'], 'signed_ip' => '127.0.0.1', 'pdf_path' => $stored['pdf_path'], 'pdf_size' => $stored['pdf_size'],
            'is_valid' => $stored['is_valid'], 'processing_status' => $stored['processing_status'], 'completed_at' => $stored['signed_at'],
        ])->save();

        return $report->fresh();
    }

    private function pdf(OfficialReport $report): string
    {
        return Storage::disk('local')->get($report->pdf_path);
    }

    private function issueNotebook(array $dates): OfficialReport
    {
        return $this->issue(self::NOTEBOOK, $dates);
    }

    private function issue(string $type, array $dates): OfficialReport
    {
        $this->travel(1)->seconds();
        $isNotebook = $type === self::NOTEBOOK;
        $report = OfficialReport::factory()->create([
            'user_id' => $this->owner->id, 'report_type' => $type, 'processing_status' => 'pending',
            'period_start' => $dates['start_date'] ?? $this->campaign->start_date, 'period_end' => $dates['end_date'] ?? $this->campaign->end_date,
            'report_metadata' => [], 'pdf_path' => null, 'signature_metadata' => null, 'signed_at' => now()->subMinutes(2),
        ]);

        (new GenerateOfficialReportJob($report->id, $this->owner->id, $type, $dates + ($isNotebook ? ['campaign_id' => $this->campaign->id] : [])))
            ->handle(app(OfficialReportService::class));

        return $report->fresh();
    }

    private function treat(string $date): void
    {
        $activity = AgriculturalActivity::create([
            'activity_type' => 'phytosanitary', 'viticulturist_id' => $this->owner->id, 'activity_date' => $date,
            'plot_id' => $this->plot->id, 'phenological_stage' => 'brotacion', 'campaign_id' => $this->campaign->id,
        ]);
        PhytosanitaryTreatment::create([
            'activity_id' => $activity->id,
            'product_id' => $this->product('own', ['withdrawal_period_days' => 10, 'registration_status' => 'active'])->id,
            'area_treated' => 1, 'dose_per_hectare' => 1, 'treatment_justification' => 'Mildiu', 'applicator_ropo_number' => 'ROPO-1',
            'reentry_period_days' => 1, 'spray_volume' => 100,
        ]);
    }

    private function fakePdfEngine(): void
    {
        $this->app->bind('dompdf.wrapper', fn () => new class
        {
            private string $view = '';

            private array $data = [];

            public function loadView(string $view, array $data = []): self
            {
                $this->view = $view;
                $this->data = $data;

                return $this;
            }

            public function setPaper(): self
            {
                return $this;
            }

            public function output(): string
            {
                return view($this->view, $this->data)->render();
            }
        });
        \Barryvdh\DomPDF\Facade\Pdf::clearResolvedInstances();
    }
}
