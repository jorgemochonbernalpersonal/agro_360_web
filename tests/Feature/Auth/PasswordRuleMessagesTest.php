<?php

namespace Tests\Feature\Auth;

use App\Models\AppSetting;
use App\Services\Security\PasswordPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PasswordRuleMessagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    public static function locales(): array
    {
        return [['es'], ['en'], ['ca'], ['eu'], ['gl']];
    }

    #[DataProvider('locales')]
    public function test_strong_password_failures_are_explained_instead_of_showing_keys(string $locale): void
    {
        AppSetting::set('require_strong_password', '1');
        app()->setLocale($locale);

        $messages = [];
        foreach (['aaaaaaaaaaaa', '123456789012'] as $password) {
            $validator = Validator::make(['password' => $password], ['password' => [app(PasswordPolicy::class)->rule()]]);
            $messages = array_merge($messages, $validator->errors()->all());
        }

        $this->assertCount(5, $messages);
        foreach ($messages as $message) {
            $this->assertStringNotContainsString('validation.', $message);
            $this->assertStringNotContainsString(':attribute', $message);
        }
    }
}
