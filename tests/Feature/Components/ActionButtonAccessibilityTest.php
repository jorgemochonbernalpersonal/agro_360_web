<?php

namespace Tests\Feature\Components;

use Illuminate\Support\Facades\Blade;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ActionButtonAccessibilityTest extends TestCase
{
    public static function namedVariants(): array
    {
        return [
            'view' => ['view', 'Ver'],
            'edit' => ['edit', 'Editar'],
            'delete' => ['delete', 'Eliminar'],
            'archive' => ['archive', 'Archivar'],
            'restore' => ['restore', 'Restaurar'],
            'activate' => ['activate', 'Activar'],
            'deactivate' => ['deactivate', 'Desactivar'],
            'map' => ['map', 'Ver mapa'],
            'info' => ['info', 'Más información'],
            'generate' => ['generate', 'Generar'],
            'history' => ['history', 'Ver historial'],
            'send' => ['send', 'Enviar'],
            'download' => ['download', 'Descargar'],
        ];
    }

    #[DataProvider('namedVariants')]
    public function test_semantic_variants_get_an_accessible_name_by_default(string $variant, string $name): void
    {
        $html = Blade::render('<x-agro.action-button variant="'.$variant.'" wire:click="go" />');

        $this->assertStringContainsString('<button', $html);
        $this->assertStringContainsString('aria-label="'.$name.'"', $html);
    }

    public function test_links_also_get_the_default_accessible_name(): void
    {
        $html = Blade::render('<x-agro.action-button variant="view" href="/detalle" />');

        $this->assertStringContainsString('<a', $html);
        $this->assertStringContainsString('aria-label="Ver"', $html);
    }

    public function test_an_explicit_aria_label_is_never_overwritten(): void
    {
        $html = Blade::render('<x-agro.action-button variant="delete" aria-label="Eliminar parcela Norte" />');

        $this->assertStringContainsString('aria-label="Eliminar parcela Norte"', $html);
        $this->assertSame(1, substr_count($html, 'aria-label='));
    }

    public function test_an_existing_title_or_labelledby_is_respected(): void
    {
        $withTitle = Blade::render('<x-agro.action-button variant="edit" title="Editar viñedo" />');
        $withLabelledBy = Blade::render('<x-agro.action-button variant="edit" aria-labelledby="etiqueta" />');

        $this->assertStringContainsString('title="Editar viñedo"', $withTitle);
        $this->assertStringNotContainsString('aria-label=', $withTitle);
        $this->assertStringNotContainsString('aria-label=', $withLabelledBy);
    }

    public function test_color_only_variants_get_no_generic_label(): void
    {
        foreach (['default', 'danger', 'warning', 'primary', 'success', 'planting'] as $variant) {
            $html = Blade::render('<x-agro.action-button variant="'.$variant.'" icon="cog-6-tooth" />');

            $this->assertStringNotContainsString('aria-label=', $html, "La variante {$variant} no tiene significado fijo");
        }
    }

    public function test_the_existing_contract_is_preserved(): void
    {
        $html = Blade::render('<x-agro.action-button variant="delete" wire:click="borrar(1)" wire:confirm="¿Seguro?" class="extra" disabled />');

        $this->assertStringContainsString('wire:click="borrar(1)"', $html);
        $this->assertStringContainsString('wire:confirm="¿Seguro?"', $html);
        $this->assertStringContainsString('extra', $html);
        $this->assertStringContainsString('hover:text-red-500', $html);
        $this->assertStringContainsString('disabled', $html);
    }
}
