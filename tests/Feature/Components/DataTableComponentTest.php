<?php

namespace Tests\Feature\Components;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class DataTableComponentTest extends TestCase
{
    public function test_a_slot_with_only_livewire_markers_and_whitespace_renders_the_empty_state(): void
    {
        $html = Blade::render(
            '<x-agro.data-table :headers="[\'A\']" emptyMessage="Nada que ver" emptyDescription="Sin filas">
                <!--[if BLOCK]><![endif]-->
                <!--[if ENDBLOCK]><![endif]-->
            </x-agro.data-table>'
        );

        $this->assertStringContainsString('Nada que ver', $html);
        $this->assertStringContainsString('Sin filas', $html);
        $this->assertStringNotContainsString('<table', $html);
    }

    public function test_a_slot_with_rows_renders_the_table_headers_rows_and_pagination(): void
    {
        $html = Blade::render(
            '<x-agro.data-table :headers="[\'Columna uno\']" emptyMessage="Nada que ver">
                <tr><td>fila visible</td></tr>
                <x-slot name="pagination">paginador</x-slot>
            </x-agro.data-table>'
        );

        $this->assertStringContainsString('<table', $html);
        $this->assertStringContainsString('Columna uno', $html);
        $this->assertStringContainsString('fila visible', $html);
        $this->assertStringContainsString('paginador', $html);
        $this->assertStringNotContainsString('Nada que ver', $html);
    }
}
