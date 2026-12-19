<?php

namespace Tests\Feature\Components;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class FilterModalAccessibilityTest extends TestCase
{
    public function test_the_icon_only_close_button_has_a_translated_accessible_name(): void
    {
        app()->setLocale('en');

        $html = Blade::render('<x-agro.filter-modal name="demo-filters">x</x-agro.filter-modal>');

        $this->assertStringContainsString('aria-label="'.__('Cerrar').'"', $html);
        $this->assertSame('Close', __('Cerrar'));
    }

    public function test_the_filter_button_label_is_translated(): void
    {
        app()->setLocale('en');

        $html = Blade::render('<x-agro.filter-button modal="demo-filters" />');

        $this->assertStringContainsString(__('Filtros'), $html);
        $this->assertStringNotContainsString('Filtros', $html);
    }
}
