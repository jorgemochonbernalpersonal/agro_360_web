<?php

namespace Tests\Feature\Components;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class TabsComponentTest extends TestCase
{
    public function test_tab_bar_scrolls_horizontally_and_keeps_its_contract(): void
    {
        $html = Blade::render(
            '<x-agro.tabs :tabs="$tabs" active="b" wireMethod="cambiar" />',
            ['tabs' => ['a' => 'Primera', 'b' => ['label' => 'Segunda', 'count' => 7]]]
        );

        $this->assertStringContainsString('overflow-x-auto', $html);
        $this->assertStringContainsString("cambiar('a')", $html);
        $this->assertStringContainsString("cambiar('b')", $html);
        $this->assertStringContainsString('Primera', $html);
        $this->assertStringContainsString('Segunda', $html);
        $this->assertStringContainsString('(7)', $html);
        $this->assertStringContainsString('border-agro-500', $html);
    }
}
