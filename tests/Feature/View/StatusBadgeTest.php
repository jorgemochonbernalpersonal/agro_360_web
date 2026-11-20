<?php

namespace Tests\Feature\View;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Contrato de x-agro.status-badge: sin color ni type pinta el punto de estado
 * activo/inactivo; con color, type o un estado textual pinta un flux:badge.
 */
class StatusBadgeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->app->setLocale('es');
    }

    public function test_red_color_with_explicit_label_renders_a_red_badge(): void
    {
        $html = $this->renderBadge('<x-agro.status-badge :label="$label" color="red" />', ['label' => 'Caducado']);

        $this->assertStringContainsString('bg-red-400/', $this->badgeTag($html));
        $this->assertStringContainsString('Caducado', $html);
        $this->assertStringNotContainsString('animate-ping', $html);
    }

    public function test_slot_text_is_rendered_with_and_without_color(): void
    {
        $withColor = $this->renderBadge('<x-agro.status-badge color="green">Pendiente de recogida</x-agro.status-badge>');
        $withoutColor = $this->renderBadge('<x-agro.status-badge :active="true">Abierta</x-agro.status-badge>');

        $this->assertStringContainsString('bg-green-400/', $this->badgeTag($withColor));
        $this->assertStringContainsString('Pendiente de recogida', $withColor);
        $this->assertStringContainsString('animate-ping', $withoutColor);
        $this->assertStringContainsString('Abierta', $withoutColor);
    }

    public function test_explicit_label_takes_precedence_over_slot(): void
    {
        $html = $this->renderBadge('<x-agro.status-badge color="blue" label="Presentada">Texto del slot</x-agro.status-badge>');

        $this->assertStringContainsString('Presentada', $html);
        $this->assertStringNotContainsString('Texto del slot', $html);
    }

    #[DataProvider('activeStates')]
    public function test_active_state_without_new_color_keeps_the_pulsing_dot(string $template): void
    {
        $html = $this->renderBadge($template);

        $this->assertStringContainsString('animate-ping', $html);
        $this->assertStringContainsString('bg-agro-500', $html);
        $this->assertStringContainsString('text-agro-700', $html);
        $this->assertStringContainsString('Activa', $html);
        $this->assertStringNotContainsString('data-flux-badge', $html);
    }

    public static function activeStates(): array
    {
        return [
            'sin props' => ['<x-agro.status-badge />'],
            'active true' => ['<x-agro.status-badge :active="true" />'],
            'status true' => ['<x-agro.status-badge :status="true" />'],
            'status entero 1' => ['<x-agro.status-badge :status="1" />'],
            'status cadena 1' => ['<x-agro.status-badge status="1" />'],
        ];
    }

    #[DataProvider('inactiveStates')]
    public function test_inactive_state_without_new_color_keeps_the_grey_dot(string $template): void
    {
        $html = $this->renderBadge($template);

        $this->assertStringContainsString('bg-zinc-300', $html);
        $this->assertStringContainsString('text-zinc-400', $html);
        $this->assertStringContainsString('Inactiva', $html);
        $this->assertStringNotContainsString('animate-ping', $html);
        $this->assertStringNotContainsString('data-flux-badge', $html);
    }

    public static function inactiveStates(): array
    {
        return [
            'active false' => ['<x-agro.status-badge :active="false" />'],
            'status false' => ['<x-agro.status-badge :status="false" />'],
            'status entero 0' => ['<x-agro.status-badge :status="0" />'],
            'status cadena 0' => ['<x-agro.status-badge status="0" />'],
        ];
    }

    #[DataProvider('existingTypes')]
    public function test_existing_type_keeps_its_badge_color(string $type, string $fluxColor): void
    {
        $html = $this->renderBadge('<x-agro.status-badge :label="$label" type="'.$type.'" />', ['label' => 'Beta activo']);

        $this->assertStringContainsString("bg-{$fluxColor}-400/", $this->badgeTag($html));
        $this->assertStringContainsString('Beta activo', $html);
        $this->assertStringNotContainsString('animate-ping', $html);
    }

    public static function existingTypes(): array
    {
        return [
            'success' => ['success', 'green'],
            'warning' => ['warning', 'yellow'],
            'danger' => ['danger', 'red'],
            'info' => ['info', 'blue'],
            'gray' => ['gray', 'zinc'],
            'type desconocido' => ['primary', 'zinc'],
        ];
    }

    public function test_type_default_with_boolean_status_keeps_the_dot_and_its_label(): void
    {
        $inbound = $this->renderBadge(
            '<x-agro.status-badge :status="true" :label="$label" :type="$type" />',
            ['label' => 'Entrada de stock', 'type' => 'default'],
        );
        $outbound = $this->renderBadge(
            '<x-agro.status-badge :status="false" :label="$label" :type="$type" />',
            ['label' => 'Salida de stock', 'type' => 'danger'],
        );

        $this->assertStringContainsString('animate-ping', $inbound);
        $this->assertStringContainsString('Entrada de stock', $inbound);
        $this->assertStringContainsString('bg-red-400/', $this->badgeTag($outbound));
        $this->assertStringContainsString('Salida de stock', $outbound);
    }

    #[DataProvider('semanticColors')]
    public function test_semantic_color_maps_to_its_flux_color(string $color, string $fluxColor): void
    {
        $html = $this->renderBadge('<x-agro.status-badge color="'.$color.'" label="Estado" />');

        $this->assertStringContainsString("bg-{$fluxColor}-400/", $this->badgeTag($html));
        $this->assertStringNotContainsString('animate-ping', $html);
    }

    public static function semanticColors(): array
    {
        return [
            'success' => ['success', 'green'],
            'warning' => ['warning', 'yellow'],
            'danger' => ['danger', 'red'],
            'info' => ['info', 'blue'],
        ];
    }

    #[DataProvider('projectColors')]
    public function test_agro_and_gray_map_to_flux_palette(string $color, string $fluxColor): void
    {
        $html = $this->renderBadge('<x-agro.status-badge color="'.$color.'" label="Emitida" />');

        $this->assertStringContainsString("bg-{$fluxColor}-400/", $this->badgeTag($html));
        $this->assertStringContainsString('Emitida', $html);
    }

    public static function projectColors(): array
    {
        return [
            'agro' => ['agro', 'green'],
            'gray' => ['gray', 'zinc'],
        ];
    }

    #[DataProvider('fluxColorsUsedByViews')]
    public function test_flux_palette_color_passes_through(string $color): void
    {
        $html = $this->renderBadge('<x-agro.status-badge color="'.$color.'" label="Estado" />');

        $this->assertStringContainsString("bg-{$color}-400/", $this->badgeTag($html));
    }

    public static function fluxColorsUsedByViews(): array
    {
        return array_combine(
            $colors = ['zinc', 'red', 'orange', 'amber', 'yellow', 'green', 'blue', 'indigo', 'violet', 'purple'],
            array_map(fn (string $color) => [$color], $colors),
        );
    }

    public function test_unknown_color_falls_back_to_neutral_zinc(): void
    {
        $html = $this->renderBadge('<x-agro.status-badge color="verde-botella" label="En revisión" />');

        $this->assertStringContainsString('bg-zinc-400/', $this->badgeTag($html));
        $this->assertStringContainsString('En revisión', $html);
        $this->assertStringNotContainsString('verde-botella', $html);
    }

    public function test_class_is_applied_to_the_root_element(): void
    {
        $dot = $this->renderBadge('<x-agro.status-badge :active="true" class="shrink-0" />');
        $badge = $this->renderBadge('<x-agro.status-badge color="red" label="Caducado" class="shrink-0" />');

        $this->assertStringStartsWith('<span class="inline-flex items-center gap-1.5 shrink-0">', trim($dot));
        $this->assertStringContainsString('shrink-0', $this->badgeTag($badge));
    }

    #[DataProvider('templatesWithForeignAttributes')]
    public function test_attributes_outside_the_contract_are_not_rendered(string $template): void
    {
        $html = $this->renderBadge($template);

        foreach (['id="estado-1"', 'data-cy="estado"', 'wire:click', 'title="Detalle"'] as $attribute) {
            $this->assertStringNotContainsString($attribute, $html);
        }
    }

    public static function templatesWithForeignAttributes(): array
    {
        $foreign = 'id="estado-1" data-cy="estado" wire:click="toggle" title="Detalle"';

        return [
            'punto' => ['<x-agro.status-badge :active="true" '.$foreign.' />'],
            'badge de color' => ['<x-agro.status-badge color="red" label="Caducado" '.$foreign.' />'],
        ];
    }

    #[DataProvider('otherTexts')]
    public function test_active_text_does_not_appear_when_another_text_is_given(string $template, array $data, string $text): void
    {
        $html = $this->renderBadge($template, $data);

        $this->assertStringContainsString($text, $html);
        $this->assertStringNotContainsString('Activa', $html);
    }

    public static function otherTexts(): array
    {
        return [
            'label sin color' => ['<x-agro.status-badge :active="true" :label="$label" />', ['label' => 'Con acceso'], 'Con acceso'],
            'label con color' => ['<x-agro.status-badge :label="$label" color="red" />', ['label' => 'Cancelada'], 'Cancelada'],
            'slot con color' => ['<x-agro.status-badge color="blue">Presentada</x-agro.status-badge>', [], 'Presentada'],
            'slot sin color' => ['<x-agro.status-badge>Abierta</x-agro.status-badge>', [], 'Abierta'],
            'status textual' => ['<x-agro.status-badge :status="$status" />', ['status' => 'rejected'], 'rejected'],
            'status textual con label' => ['<x-agro.status-badge :status="$status" :label="$label" />', ['status' => 'pending', 'label' => 'Pendiente'], 'Pendiente'],
        ];
    }

    public function test_textual_status_renders_safely_as_a_neutral_badge(): void
    {
        $plain = $this->renderBadge('<x-agro.status-badge :status="$status" />', ['status' => 'rejected']);
        $colored = $this->renderBadge('<x-agro.status-badge status="cancelled" :label="$label" color="red" />', ['label' => 'Cancelada']);
        $markup = $this->renderBadge('<x-agro.status-badge :status="$status" />', ['status' => '<b>x</b>']);

        $this->assertStringContainsString('bg-zinc-400/', $this->badgeTag($plain));
        $this->assertStringContainsString('rejected', $plain);
        $this->assertStringNotContainsString('animate-ping', $plain);
        $this->assertStringContainsString('bg-red-400/', $this->badgeTag($colored));
        $this->assertStringContainsString('Cancelada', $colored);
        $this->assertStringNotContainsString('<b>x</b>', $markup);
        $this->assertStringContainsString('&lt;b&gt;x&lt;/b&gt;', $markup);
    }

    private function renderBadge(string $template, array $data = []): string
    {
        return (string) $this->blade($template, $data);
    }

    private function badgeTag(string $html): string
    {
        $found = preg_match('/<[a-z]+\b[^>]*\bdata-flux-badge\b[^>]*>/', $html, $match);

        $this->assertSame(1, $found, 'No se ha pintado un flux:badge: '.trim($html));

        return $match[0];
    }
}
