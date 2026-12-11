<?php

namespace Tests\Feature\Viticulturist\OfficialReports;

use App\Livewire\Producer\Settings as ProducerSettings;
use App\Livewire\Viticulturist\Settings as ViticulturistSettings;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ProducerTestCase;

class SignatureSettingsClaimsTest extends ProducerTestCase
{
    private const FORBIDDEN = ['No repudio', 'no puedes negar la firma', 'legalmente válida', 'Autenticidad garantizada', 'Cumplimiento normativo', 'garantizar la autenticidad', 'garantiza la autenticidad'];

    public function test_the_signature_tab_of_both_roles_makes_no_legal_claims(): void
    {
        foreach ($this->components() as $component => $user) {
            $page = Livewire::actingAs($user)->test($component)->set('currentTab', 'signature');
            foreach (self::FORBIDDEN as $claim) {
                $page->assertDontSee($claim, false);
            }
            $page->assertSee('Trazabilidad de la emisión e integridad técnica del documento', false)
                ->assertSee('Comprobación técnica de la firma', false)
                ->assertSee('Estado de verificación consultable por QR', false)
                ->assertSee('no equivale a una firma electrónica cualificada', false)
                ->assertSee('Contraseña específica para firmar', false);
        }
    }

    public static function locales(): array
    {
        return [
            'en' => ['en', 'Issuance traceability and technical integrity of the document', 'Technical signature check', 'Verification status available via QR', 'not equivalent to a qualified electronic signature'],
            'ca' => ['ca', "Traçabilitat de l'emissió i integritat tècnica del document", 'Comprovació tècnica de la signatura', 'Estat de verificació consultable per QR', 'no equival a una signatura electrònica qualificada'],
            'eu' => ['eu', 'Jaulkipenaren trazabilitatea eta dokumentuaren osotasun teknikoa', 'Sinaduraren egiaztapen teknikoa', 'QR bidez kontsulta daitekeen egiaztapen-egoera', 'ez dago sinadura elektroniko kualifikatuaren pareko'],
            'gl' => ['gl', 'Trazabilidade da emisión e integridade técnica do documento', 'Comprobación técnica da sinatura', 'Estado de verificación consultable por QR', 'non equivale a unha sinatura electrónica cualificada'],
        ];
    }

    #[DataProvider('locales')]
    public function test_the_signature_tab_copy_is_translated_in_every_language(string $locale, string $traceability, string $check, string $qr, string $qualified): void
    {
        foreach ($this->components() as $component => $user) {
            app()->setLocale($locale);
            Livewire::actingAs($user)->test($component)->set('currentTab', 'signature')
                ->assertSee($traceability)->assertSee($check)->assertSee($qr)->assertSee($qualified)
                ->assertDontSee('Trazabilidad de la emisión', false)->assertDontSee('Comprobación técnica de la firma', false);
        }
    }

    private function components(): array
    {
        return [ProducerSettings::class => $this->makeProducer(), ViticulturistSettings::class => $this->makeViticulturist()];
    }
}
