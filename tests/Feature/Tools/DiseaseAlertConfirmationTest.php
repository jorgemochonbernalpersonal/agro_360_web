<?php

namespace Tests\Feature\Tools;

use App\Livewire\Tools\DiseaseAlerts;
use App\Mail\DiseaseAlertConfirmMail;
use App\Models\AutonomousCommunity;
use App\Models\DiseaseAlertSubscription;
use App\Models\Municipality;
use App\Models\Province;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Tests\TestCase;

class DiseaseAlertConfirmationTest extends TestCase
{
    use RefreshDatabase;

    private Municipality $municipality;

    protected function setUp(): void
    {
        parent::setUp();

        RateLimiter::clear('disease-alerts:127.0.0.1');
        RateLimiter::clear('disease-alerts-email:viti@example.com');
        Notification::fake();
        Mail::fake();
        Http::fake(['api.open-meteo.com/*' => Http::response('error', 500)]);

        $this->municipality = Municipality::create([
            'code' => '99999',
            'name' => 'Villaprueba de la Vid',
            'province_id' => Province::value('id') ?? Province::create([
                'code' => '99', 'name' => 'Provincia de prueba',
                'autonomous_community_id' => AutonomousCommunity::firstOrCreate(['code' => '99'], ['name' => 'Comunidad de prueba'])->id,
            ])->id,
            'lat' => 38.76,
            'lng' => -3.38,
        ]);
    }

    public function test_opening_the_link_does_not_confirm_and_offers_a_post_form(): void
    {
        $subscription = $this->pendingSubscription();

        $this->get($this->confirmUrl($subscription))
            ->assertOk()
            ->assertSee('method="POST"', false)
            ->assertSee('action="'.$this->confirmUrl($subscription).'"', false)
            ->assertSee('Confirmar suscripción');

        $this->assertNull($subscription->fresh()->confirmed_at);
    }

    public function test_posting_the_form_confirms_the_subscription(): void
    {
        $subscription = $this->pendingSubscription();

        $this->post($this->confirmUrl($subscription))->assertOk()->assertSee('Suscripción confirmada');

        $subscription->refresh();
        $this->assertNotNull($subscription->confirmed_at);
        $this->assertNull($subscription->confirmation_token);
    }

    public function test_link_still_works_before_seven_days(): void
    {
        $subscription = $this->pendingSubscription();
        $url = $this->confirmUrl($subscription);

        $this->travel(6)->days();
        $this->post($url)->assertOk();

        $this->assertNotNull($subscription->fresh()->confirmed_at);
    }

    public function test_link_expires_after_seven_days(): void
    {
        $subscription = $this->pendingSubscription();
        $url = $this->confirmUrl($subscription);

        $this->travel(8)->days();

        $this->get($url)->assertStatus(410)->assertSee('Enlace caducado')->assertDontSee('method="POST"', false);
        $this->post($url)->assertStatus(410);
        $this->assertNull($subscription->fresh()->confirmed_at);
    }

    public function test_unsubscribed_pending_link_cannot_confirm(): void
    {
        $subscription = $this->pendingSubscription(['unsubscribed_at' => now()]);

        $this->post($this->confirmUrl($subscription))->assertStatus(410);

        $this->assertNull($subscription->fresh()->confirmed_at);
    }

    public function test_unknown_link_is_not_found(): void
    {
        $url = route('tools.disease-alerts.confirm', 'no-existe');

        $this->get($url)->assertNotFound();
        $this->post($url)->assertNotFound();
    }

    public function test_resubscribing_after_unsubscribing_needs_a_new_confirmation(): void
    {
        $subscription = $this->pendingSubscription([
            'confirmation_token' => null,
            'confirmed_at' => now()->subMonth(),
            'unsubscribed_at' => now()->subDay(),
        ]);

        $this->subscribe();

        $subscription->refresh();
        $this->assertNull($subscription->confirmed_at);
        $this->assertNull($subscription->unsubscribed_at);
        $this->assertNotNull($subscription->confirmation_token);
        $this->assertSame(0, DiseaseAlertSubscription::active()->count());
        Mail::assertQueuedCount(0);
        Mail::assertSent(DiseaseAlertConfirmMail::class, 1);
    }

    public function test_an_active_subscription_stays_confirmed(): void
    {
        $subscription = $this->pendingSubscription(['confirmation_token' => null, 'confirmed_at' => now()->subMonth()]);

        $this->subscribe();

        $this->assertNotNull($subscription->fresh()->confirmed_at);
        Mail::assertNothingSent();
    }

    public function test_resending_the_confirmation_restarts_the_seven_days(): void
    {
        $subscription = $this->pendingSubscription();
        $this->travel(8)->days();

        $this->subscribe();

        $this->post($this->confirmUrl($subscription->fresh()))->assertOk();
        $this->assertNotNull($subscription->fresh()->confirmed_at);
    }

    private function subscribe(): void
    {
        Livewire::test(DiseaseAlerts::class)
            ->call('selectMunicipality', $this->municipality->id)
            ->set('email', 'viti@example.com')
            ->set('consent', true)
            ->call('subscribe')
            ->assertHasNoErrors();
    }

    private function pendingSubscription(array $attributes = []): DiseaseAlertSubscription
    {
        return DiseaseAlertSubscription::create($attributes + [
            'email' => 'viti@example.com',
            'municipality_id' => $this->municipality->id,
            'lat' => 38.76,
            'lng' => -3.38,
            'confirmation_token' => str_repeat('a', 48),
        ]);
    }

    private function confirmUrl(DiseaseAlertSubscription $subscription): string
    {
        return route('tools.disease-alerts.confirm', $subscription->confirmation_token);
    }
}
