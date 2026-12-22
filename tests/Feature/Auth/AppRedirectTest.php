<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AppRedirectTest extends TestCase
{
    use RefreshDatabase;

    private const APP_URL = 'https://agro365.test';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => self::APP_URL]);
    }

    public static function foreignTargets(): array
    {
        return [
            'absolute' => ['https://evil.test/x'],
            'protocol relative' => ['//evil.test'],
            'slash backslash' => ['/\\evil.test'],
            'slash tab slash' => ["/\t/evil.test"],
            'slash newline slash' => ["/\n/evil.test"],
            'leading space' => [' //evil.test'],
            'leading control character' => ["\x01//evil.test"],
            'null byte' => ["/\x00/evil.test"],
            'backslash before userinfo' => ['https://evil.test\\@agro365.test'],
            'userinfo' => ['https://agro365.test@evil.test'],
            'userinfo on app host' => ['https://evil.test:x@agro365.test'],
            'host prefix' => ['https://agro365.test.evil.test'],
            'scheme without slashes' => ['https:evil.test'],
            'other scheme' => ['javascript:alert(1)'],
            'array' => [['https://evil.test']],
        ];
    }

    #[DataProvider('foreignTargets')]
    public function test_a_signed_in_user_is_never_redirected_outside_the_app(mixed $target): void
    {
        $this->actingAs(User::factory()->create())
            ->get('/app/open?'.http_build_query(['web' => $target]))
            ->assertRedirect(self::APP_URL.'/login');
    }

    #[DataProvider('foreignTargets')]
    public function test_the_open_page_never_links_outside_the_app(mixed $target): void
    {
        $this->get('/app/open?'.http_build_query(['web' => $target, 'deep' => $target]))
            ->assertOk()
            ->assertViewHas('webUrl', self::APP_URL.'/login')
            ->assertViewHas('deepUrl', 'agro365://home');
    }

    public static function ownTargets(): array
    {
        return [
            'absolute' => [self::APP_URL.'/viticulturist/plots?page=2'],
            'relative' => ['/viticulturist/plots'],
        ];
    }

    #[DataProvider('ownTargets')]
    public function test_targets_inside_the_app_are_kept(string $target): void
    {
        $this->get('/app/open?'.http_build_query(['web' => $target, 'deep' => 'agro365://plots']))
            ->assertViewHas('webUrl', $target)
            ->assertViewHas('deepUrl', 'agro365://plots');
    }
}
