<?php

namespace Tests\Feature\Mail;

use App\Models\Payment;
use App\Models\Plot;
use App\Models\User;
use App\Notifications as N;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MailLinkTest extends TestCase
{
    use RefreshDatabase;

    public static function links(): array
    {
        $plot = fn () => (new Plot)->forceFill(['id' => 7, 'name' => 'La Loma']);

        return [
            'digest' => [fn () => new N\DailyDigestNotification(new Collection), 'dashboard'],
            'export' => [fn () => new N\ExportReadyNotification('a.csv', 'plots', 'csv'), 'dashboard'],
            'payment' => [fn () => new N\PaymentConfirmation((new Payment)->forceFill(['id' => 1, 'amount' => 12.5, 'plan_type' => 'pro', 'paypal_order_id' => 'X'])), 'subscription.manage'],
            'remote sensing' => [fn () => new N\RemoteSensingAlertNotification($plot(), 0.2, 0.4, true), 'remote-sensing.plot'],
        ];
    }

    #[DataProvider('links')]
    public function test_mail_button_points_to_an_existing_page(\Closure $notification, string $route): void
    {
        $mail = $notification()->toMail(User::factory()->create());

        $this->assertSame($route, $this->routeNameOf($mail->actionUrl));
    }

    public function test_remote_sensing_bell_alert_points_to_the_plot(): void
    {
        $plot = (new Plot)->forceFill(['id' => 7, 'name' => 'La Loma']);

        $data = (new N\RemoteSensingAlertNotification($plot, 0.2, 0.4))->toArray(User::factory()->create());

        $this->assertSame('remote-sensing.plot', $this->routeNameOf($data['action_url']));
    }

    public static function roles(): array
    {
        return [
            'admin' => ['admin', 'admin.dashboard'],
            'supervisor' => ['supervisor', 'supervisor.dashboard'],
            'winery' => ['winery', 'winery.dashboard'],
            'producer' => ['producer', 'producer.dashboard'],
            'viticulturist' => ['viticulturist', 'viticulturist.dashboard'],
        ];
    }

    #[DataProvider('roles')]
    public function test_dashboard_redirects_to_the_panel_of_the_role(string $role, string $route): void
    {
        $this->actingAs(User::factory()->create(['role' => $role]))
            ->get('/dashboard')
            ->assertRedirect(route($route));
    }

    public function test_dashboard_requires_a_session(): void
    {
        $this->get('/dashboard')->assertRedirect(route('login'));
    }

    private function routeNameOf(string $url): ?string
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $target = $query['web'] ?? $url;

        return Route::getRoutes()->match(Request::create($target))->getName();
    }
}
