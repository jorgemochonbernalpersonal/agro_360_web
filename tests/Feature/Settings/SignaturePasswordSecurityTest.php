<?php

namespace Tests\Feature\Settings;

use App\Jobs\GenerateOfficialReportJob;
use App\Livewire\Producer\Settings as ProducerSettings;
use App\Livewire\Viticulturist\OfficialReports\Create;
use App\Livewire\Viticulturist\Settings;
use App\Mail\SignaturePasswordChanged;
use App\Models\AgriculturalActivity;
use App\Models\Campaign;
use App\Models\DigitalSignature;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SignaturePasswordSecurityTest extends TestCase
{
    use RefreshDatabase;

    private const CURRENT = 'FirmaActual9';

    private const NEXT = 'FirmaNueva77';

    public static function settingsScreens(): array
    {
        return [
            'viticulturist' => ['viticulturist', Settings::class],
            'producer' => ['producer', ProducerSettings::class],
        ];
    }

    #[DataProvider('settingsScreens')]
    public function test_replacing_the_signature_password_requires_proof(string $role, string $component): void
    {
        Mail::fake();
        $user = $this->signer($role);

        foreach (['', 'no-es-ninguna'] as $proof) {
            $this->replace($component, $proof)->assertHasErrors(['currentPasswordForSignature']);
        }

        $this->assertTrue(DigitalSignature::forUser($user->id)->verifyPassword(self::CURRENT));
        Mail::assertNothingSent();
    }

    #[DataProvider('settingsScreens')]
    public function test_the_screen_asks_for_the_proof(string $role, string $component): void
    {
        $this->signer($role);

        Livewire::test($component)
            ->set('currentTab', 'signature')
            ->assertSeeHtml('wire:model="currentPasswordForSignature"');
    }

    public static function proofs(): array
    {
        return ['login password' => ['password'], 'current signature password' => [self::CURRENT]];
    }

    #[DataProvider('proofs')]
    public function test_a_valid_proof_replaces_the_password_and_sends_an_email(string $proof): void
    {
        Mail::fake();
        $user = $this->signer('viticulturist');

        $this->replace(Settings::class, $proof)
            ->assertHasNoErrors()
            ->assertSet('currentPasswordForSignature', '');

        $this->assertTrue(DigitalSignature::forUser($user->id)->verifyPassword(self::NEXT));
        Mail::assertSent(SignaturePasswordChanged::class, fn ($mail) => $mail->hasTo($user->email));
    }

    public function test_the_first_signature_password_needs_no_proof(): void
    {
        Mail::fake();
        $user = User::factory()->create(['role' => 'viticulturist']);
        $this->actingAs($user);

        $this->replace(Settings::class, '')->assertHasNoErrors();

        $this->assertTrue(DigitalSignature::forUser($user->id)->verifyPassword(self::NEXT));
        Mail::assertNothingSent();
    }

    public function test_replacing_the_signature_password_is_rate_limited(): void
    {
        Mail::fake();
        $user = $this->signer('viticulturist');

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->replace(Settings::class, 'intento-'.$attempt);
        }

        $this->replace(Settings::class, 'password')->assertHasErrors(['currentPasswordForSignature']);
        $this->assertTrue(DigitalSignature::forUser($user->id)->verifyPassword(self::CURRENT));
    }

    public function test_resetting_a_forgotten_signature_password_is_rate_limited(): void
    {
        Mail::fake();
        $user = $this->signer('viticulturist');

        for ($attempt = 0; $attempt < 5; $attempt++) {
            Livewire::test(Settings::class)
                ->set('loginPasswordForReset', 'intento-'.$attempt)
                ->call('resetForgottenSignaturePassword');
        }

        Livewire::test(Settings::class)
            ->set('loginPasswordForReset', 'password')
            ->call('resetForgottenSignaturePassword')
            ->assertHasErrors(['loginPasswordForReset']);

        $this->assertNotNull(DigitalSignature::forUser($user->id));
    }

    public static function signingActions(): array
    {
        return [
            'queued' => ['confirmAndGenerateReport'],
            'batch' => ['generateBatchReports'],
            'direct' => ['generateReport'],
        ];
    }

    #[DataProvider('signingActions')]
    public function test_report_signing_is_rate_limited(string $action): void
    {
        Queue::fake();
        Mail::fake();
        $user = $this->signer('viticulturist');
        $campaign = Campaign::create([
            'viticulturist_id' => $user->id, 'year' => 2026, 'name' => 'Campaña 2026',
            'start_date' => '2026-01-01', 'end_date' => '2026-12-31',
        ]);
        AgriculturalActivity::create([
            'viticulturist_id' => $user->id, 'campaign_id' => $campaign->id,
            'activity_type' => 'irrigation', 'activity_date' => '2026-03-01',
        ]);
        $sign = fn (string $password) => Livewire::test(Create::class)
            ->set('reportType', 'full_digital_notebook')
            ->set('campaignId', $campaign->id)
            ->set('password', $password)
            ->call($action);

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $sign('intento-'.$attempt);
        }

        $sign(self::CURRENT)->assertHasErrors(['password']);
        Queue::assertNotPushed(GenerateOfficialReportJob::class);
        $this->assertDatabaseCount('official_reports', 0);
    }

    private function signer(string $role): User
    {
        $user = User::factory()->create(['role' => $role]);
        DigitalSignature::createOrUpdateForUser($user->id, self::CURRENT);
        $this->actingAs($user);

        return $user;
    }

    private function replace(string $component, string $proof): Testable
    {
        return Livewire::test($component)
            ->set('currentPasswordForSignature', $proof)
            ->set('signaturePassword', self::NEXT)
            ->set('signaturePassword_confirmation', self::NEXT)
            ->call('saveDigitalSignature');
    }
}
