<?php

namespace Tests\Feature\Privacy;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\HtmlString;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CookieConsentTest extends TestCase
{
    use RefreshDatabase;

    private const GTM_ID = 'GTM-NGTPTZSQ';

    public function test_guest_pages_ask_before_loading_analytics(): void
    {
        $response = $this->get(route('login'))->assertOk();

        $response->assertSee('data-gtm-id="'.self::GTM_ID.'"', false);
        $this->assertAnalyticsWaitsForConsent($response->getContent());
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
    }

    public function test_application_layout_asks_before_loading_analytics(): void
    {
        $html = view('layouts.app', ['slot' => new HtmlString('')])->render();

        $this->assertStringContainsString('data-gtm-id="'.self::GTM_ID.'"', $html);
        $this->assertAnalyticsWaitsForConsent($html);
    }

    public function test_refusing_is_as_prominent_as_accepting(): void
    {
        $html = $this->get(route('login'))->getContent();

        preg_match('/data-consent="accepted"\s+class="([^"]+)"/', $html, $accept);
        preg_match('/data-consent="rejected"\s+class="([^"]+)"/', $html, $reject);

        $this->assertNotEmpty($accept);
        $this->assertNotEmpty($reject);
        $this->assertSame($accept[1], $reject[1]);
    }

    #[DataProvider('secretUrls')]
    public function test_pages_with_a_token_or_email_in_the_url_never_load_analytics(string $case): void
    {
        $response = $this->get($this->secretUrl($case))->assertOk();

        $response->assertDontSee(self::GTM_ID);
        $response->assertDontSee('ns.html', false);
        $response->assertHeader('Referrer-Policy', 'strict-origin');
    }

    public static function secretUrls(): array
    {
        return [
            'reset password' => ['reset'],
            'account claim' => ['claim'],
            'login with email' => ['login'],
            'register with email' => ['register'],
            'founder invitation' => ['founder'],
            'email verification' => ['verify'],
            'disease alert unsubscribe' => ['unsubscribe'],
        ];
    }

    public function test_landing_page_uses_the_shared_banner_without_loading_analytics(): void
    {
        $response = $this->get('/')->assertOk();

        $response->assertSee('data-consent="rejected"', false);
        $response->assertSee('data-gtm-id=""', false);
        $response->assertDontSee(self::GTM_ID);
        $response->assertDontSee('cookieConsent');
    }

    public function test_cookie_policy_states_the_real_cookies_and_durations(): void
    {
        config([
            'session.cookie' => 'agro365-session',
            'session.lifetime' => 480,
            'services.recaptcha.enabled' => false,
        ]);

        $response = $this->get(route('cookies'))->assertOk();

        foreach (['agro365-session', '8 horas', 'XSRF-TOKEN', 'remember_web_', '400 días', 'app_locale', '1 año', 'agro365_consent', '6 meses', '_ga', '2 años'] as $text) {
            $response->assertSee($text);
        }

        $response->assertSee('data-consent-open', false);
        $response->assertDontSee('agro365_session');
        $response->assertDontSee('Sesión del navegador');
        $response->assertDontSee('3 horas');
        $response->assertDontSee('_GRECAPTCHA');
    }

    public function test_cookie_policy_lists_recaptcha_only_when_enabled(): void
    {
        config(['session.lifetime' => 120, 'services.recaptcha.enabled' => true]);

        $this->get(route('cookies'))->assertSee('_GRECAPTCHA')->assertSee('2 horas');
    }

    private function assertAnalyticsWaitsForConsent(string $html): void
    {
        $this->assertStringContainsString('data-consent="accepted"', $html);
        $this->assertStringContainsString('data-consent="rejected"', $html);
        $this->assertStringContainsString("if (choice === 'accepted') loadAnalytics();", $html);
        $this->assertStringNotContainsString('ns.html', $html);
        $this->assertStringNotContainsString("'dataLayer','".self::GTM_ID."'", $html);
    }

    private function secretUrl(string $case): string
    {
        return match ($case) {
            'reset' => $this->resetPasswordUrl(),
            'claim' => route('auth.claim-account', ['token' => 'unknown-token']),
            'login' => route('login', ['reset_email' => 'viti@example.com']),
            'register' => route('register', ['email' => 'viti@example.com']),
            'founder' => route('register', ['founder_code' => 'secret-code']),
            'verify' => $this->verificationUrl(),
            'unsubscribe' => route('tools.disease-alerts.unsubscribe', 'unknown-token'),
        };
    }

    private function resetPasswordUrl(): string
    {
        $user = User::factory()->create();

        DB::table('password_reset_tokens')->insert([
            'email' => $user->email,
            'token' => Hash::make('reset-token'),
            'created_at' => now(),
        ]);

        return route('password.reset', ['token' => 'reset-token', 'email' => $user->email]);
    }

    private function verificationUrl(): string
    {
        $user = User::factory()->unverified()->create();

        return URL::signedRoute('verification.verify', [
            'id' => $user->id,
            'hash' => sha1($user->getEmailForVerification()),
            'platform' => 'mobile',
        ]);
    }
}
