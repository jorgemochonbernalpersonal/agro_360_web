<?php

namespace Tests\Feature;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ValidationTranslationsTest extends TestCase
{
    public static function locales(): array
    {
        return [['es'], ['en'], ['ca'], ['eu'], ['gl']];
    }

    #[DataProvider('locales')]
    public function test_every_framework_validation_message_is_translated(string $locale): void
    {
        $reference = require base_path('vendor/laravel/framework/src/Illuminate/Translation/lang/en/validation.php');
        app()->setLocale($locale);

        $missing = array_filter(
            array_keys(Arr::dot(Arr::except($reference, ['custom', 'attributes']))),
            fn (string $key) => __("validation.{$key}") === "validation.{$key}",
        );

        $this->assertSame([], array_values($missing));
    }

    #[DataProvider('locales')]
    public function test_validator_messages_are_not_raw_keys(string $locale): void
    {
        app()->setLocale($locale);

        $message = Validator::make([], ['campaign_id' => 'required'])->errors()->first('campaign_id');

        $this->assertStringNotContainsString('validation.', $message);
    }

    #[DataProvider('locales')]
    public function test_validation_messages_have_a_single_source(string $locale): void
    {
        $catalog = json_decode(file_get_contents(lang_path("{$locale}.json")), true);

        $this->assertSame([], array_values(preg_grep('/^validation\./', array_keys($catalog))));
    }
}
