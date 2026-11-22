<?php

namespace Tests\Unit\View;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\ScansBladeComponents;

/**
 * x-agro.page-header solo conoce las props que declara con @props (title y description) y solo
 * pinta el slot «actions»: no imprime $attributes ni el slot por defecto. Un atributo con otro
 * nombre (icon, subtitle, back, back-url…) y el contenido suelto de la etiqueta se descartan sin
 * avisar, así que el subtítulo no se mostraba y las páginas de detalle se quedaban sin «Volver».
 *
 * Esta prueba lee las vistas como texto, sin renderizarlas: un uso nuevo que no respete el
 * contrato falla aquí, con su fichero y su línea. Los casos del escáner comprueban que detecta cada
 * tipo de error y que no da falsos positivos con los usos correctos (slot condicionado por @if,
 * componentes anidados con sus propios slots).
 */
class PageHeaderContractTest extends TestCase
{
    use ScansBladeComponents;

    private const COMPONENT = 'resources/views/components/agro/page-header.blade.php';

    /**
     * Vistas con botones sueltos en la etiqueta que se mantienen a propósito mientras se decide si
     * se muestran en la cabecera y con qué textos (hoy no tienen traducción).
     *
     * @var array<string, string>
     */
    private const CONTENT_PENDING = [
        'resources/views/livewire/winery/cellar/containers/map.blade.php' => '«Ver lista» y «Nuevo depósito» nunca se han pintado: decisión de producto pendiente',
        'resources/views/livewire/winery/wines/timeline.blade.php' => '«Ver lista» y «Nuevo vino» nunca se han pintado: decisión de producto pendiente',
    ];

    public function test_the_component_declares_the_contract_this_guard_assumes(): void
    {
        $component = $this->read(self::COMPONENT);

        $this->assertSame(['title', 'description'], self::declaredProps($component));
        $this->assertMatchesRegularExpression("/@props\(\['title',/", $component, 'title deja de ser obligatoria: actualiza esta prueba y el contrato del componente.');
        $this->assertStringContainsString('isset($actions)', $component, 'El slot «actions» ya no se pinta: actualiza esta prueba y el contrato del componente.');

        foreach (['$slot', '$attributes'] as $unsupported) {
            $this->assertStringNotContainsString($unsupported, $component, "page-header ya usa {$unsupported}: actualiza esta prueba y el contrato del componente.");
        }
    }

    public function test_every_attribute_given_to_page_header_is_one_of_its_props(): void
    {
        $found = $this->problems(fn (string $problem) => str_starts_with($problem, 'atributo'));

        $this->assertEmpty($found, sprintf(
            "x-agro.page-header solo acepta :title y :description; descarta en silencio cualquier otro atributo:\n%s",
            implode("\n", $found)
        ));
    }

    public function test_every_use_has_a_title(): void
    {
        $found = $this->problems(fn (string $problem) => $problem === 'sin title');

        $this->assertEmpty($found, "x-agro.page-header necesita :title:\n".implode("\n", $found));
    }

    public function test_page_header_only_receives_the_actions_slot(): void
    {
        $found = $this->problems(fn (string $problem) => str_starts_with($problem, 'slot'));

        $this->assertEmpty($found, "x-agro.page-header solo pinta el slot «actions»; los demás se ignoran:\n".implode("\n", $found));
    }

    public function test_page_header_is_never_given_loose_content(): void
    {
        $found = $this->problems(fn (string $problem) => $problem === 'contenido', self::CONTENT_PENDING);

        $this->assertEmpty($found, "x-agro.page-header no pinta el cuerpo de la etiqueta: lo que no va en <x-slot:actions> se ignora.\n".implode("\n", $found));
    }

    public function test_the_pending_exceptions_are_still_needed(): void
    {
        foreach (self::CONTENT_PENDING as $path => $reason) {
            $stillLoose = array_filter(
                self::scan($this->read($path), self::declaredProps($this->read(self::COMPONENT))),
                fn (array $problem) => $problem['problem'] === 'contenido'
            );

            $this->assertNotEmpty($stillLoose, "{$path} ya no deja contenido suelto ({$reason}): quítala de CONTENT_PENDING.");
        }
    }

    public function test_the_scan_sees_every_use_of_the_component(): void
    {
        $scanned = 0;
        $literal = 0;

        foreach (self::bladeViews() as $blade) {
            $scanned += count(self::componentTags($blade, 'agro.page-header'));
            $literal += (int) preg_match_all('/<x-agro\.page-header(?=[\s\/>])/', self::withoutBladeComments($blade));
        }

        $this->assertGreaterThan(200, $literal, 'No se encuentran los usos esperados: ¿ha cambiado la carpeta de vistas?');
        $this->assertSame($literal, $scanned, 'El escáner no ha leído alguna etiqueta (¿sin cerrar o con un formato nuevo?).');
    }

    public function test_the_component_is_only_used_through_its_tag(): void
    {
        $elsewhere = [];

        foreach (self::bladeViews() as $path => $blade) {
            $blade = self::withoutBladeComments($blade);

            if (preg_match_all('/agro\.page-header(?![\w\-])/', $blade) !== preg_match_all('/<\/?x-agro\.page-header(?=[\s\/>])/', $blade)) {
                $elsewhere[] = $path;
            }
        }

        $this->assertEmpty($elsewhere, "Se nombra agro.page-header fuera de su etiqueta (x-dynamic-component, @include…) y el escáner no lo ve:\n".implode("\n", $elsewhere));
    }

    /**
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function usages(): array
    {
        $actions = '<x-slot:actions><flux:button href="/x">X</flux:button></x-slot:actions>';

        return [
            'solo title' => ['<x-agro.page-header :title="__(\'A\')" />', []],
            'title y description' => ['<x-agro.page-header :title="__(\'A\')" :description="__(\'B\')" />', []],
            'props como texto literal' => ['<x-agro.page-header title="A" description="B" />', []],
            'title con eco de Blade' => ['<x-agro.page-header title="{{ __(\'A\') }}" :description="__(\'B\')" />', []],
            'valor con -> y => dentro' => ['<x-agro.page-header :title="$a->name" :description="route(\'a.show\', [\'id\' => $a->id])" />', []],
            'cuerpo vacío con cierre explícito' => ['<x-agro.page-header :title="\'A\'"></x-agro.page-header>', []],
            'slot actions' => ["<x-agro.page-header :title=\"'A'\">{$actions}</x-agro.page-header>", []],
            'slot actions con la sintaxis name=' => ['<x-agro.page-header :title="\'A\'"><x-slot name="actions"><flux:button>X</flux:button></x-slot></x-agro.page-header>', []],
            'slot actions condicionado por @if' => ["<x-agro.page-header :title=\"'A'\">\n    @if (\$unread > 0)\n        {$actions}\n    @endif\n</x-agro.page-header>", []],
            'slot actions con @can y @foreach dentro' => ['<x-agro.page-header :title="\'A\'"><x-slot:actions>@can(\'update\', $a) @foreach($links as $link) <a href="{{ $link }}">L</a> @endforeach @endcan</x-slot:actions></x-agro.page-header>', []],
            'slot actions con un componente anidado que lleva sus propios slots' => ['<x-agro.page-header :title="\'A\'"><x-slot:actions><x-agro.dropdown><x-slot:trigger>T</x-slot:trigger>Menú</x-agro.dropdown></x-slot:actions></x-agro.page-header>', []],
            'comentario de Blade con la etiqueta dentro' => ['{{-- <x-agro.page-header icon="x" /> --}}', []],
            'otro componente con el mismo prefijo' => ['<x-agro.page-header-extra icon="x" />', []],
            'icon' => ['<x-agro.page-header :title="\'A\'" icon="beaker" />', ['1: atributo «icon»']],
            ':icon con una variable' => ['<x-agro.page-header :icon="$icon" :title="\'A\'" />', ['1: atributo «:icon»']],
            'icon-color' => ['<x-agro.page-header :title="\'A\'" icon-color="from-agro-500 to-agro-700" />', ['1: atributo «icon-color»']],
            'subtitle en lugar de description' => ['<x-agro.page-header :title="\'A\'" :subtitle="__(\'B\')" />', ['1: atributo «:subtitle»']],
            ':back' => ['<x-agro.page-header :title="\'A\'" :back="roleRoute(\'a.index\')" />', ['1: atributo «:back»']],
            ':back-url' => ['<x-agro.page-header :title="\'A\'" :back-url="roleRoute(\'a.index\')" />', ['1: atributo «:back-url»']],
            'class, que no se imprime' => ['<x-agro.page-header :title="\'A\'" class="mb-2" />', ['1: atributo «class»']],
            'sin title' => ['<x-agro.page-header :description="\'B\'" />', ['1: sin title']],
            'botón como cuerpo' => ['<x-agro.page-header :title="\'A\'"><flux:button href="/x">X</flux:button></x-agro.page-header>', ['1: contenido']],
            'texto suelto' => ['<x-agro.page-header :title="\'A\'">Volver</x-agro.page-header>', ['1: contenido']],
            'HTML suelto' => ['<x-agro.page-header :title="\'A\'"><div class="x"></div></x-agro.page-header>', ['1: contenido']],
            'slot con otro nombre' => ['<x-agro.page-header :title="\'A\'"><x-slot:action><flux:button>X</flux:button></x-slot:action></x-agro.page-header>', ['1: slot «action»']],
            'actions y un botón suelto a la vez' => ["<x-agro.page-header :title=\"'A'\">{$actions}<flux:button href=\"/y\">Y</flux:button></x-agro.page-header>", ['1: contenido']],
            'varios problemas en una etiqueta' => ['<x-agro.page-header icon="x" :subtitle="\'S\'" />', ['1: atributo «icon»', '1: atributo «:subtitle»', '1: sin title']],
            'etiqueta en varias líneas' => ["<div>\n    <x-agro.page-header\n        :title=\"'A'\"\n        icon=\"beaker\"\n    />\n</div>", ['2: atributo «icon»']],
            'dos etiquetas, la segunda incorrecta' => ["<x-agro.page-header :title=\"'A'\" />\n\n<x-agro.page-header :title=\"'B'\" :subtitle=\"'S'\" />", ['3: atributo «:subtitle»']],
        ];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('usages')]
    public function test_the_scanner_flags_each_kind_of_misuse_and_nothing_else(string $blade, array $expected): void
    {
        $problems = array_map(
            fn (array $problem) => "{$problem['line']}: {$problem['problem']}",
            self::scan($blade, ['title', 'description'])
        );

        $this->assertSame($expected, $problems);
    }

    /**
     * Problemas de cada etiqueta <x-agro.page-header>: atributos que no son props, falta de title,
     * slots que no se pintan y contenido suelto.
     *
     * @param list<string> $props nombres de las props en kebab-case
     *
     * @return list<array{line: int, problem: string}>
     */
    private static function scan(string $blade, array $props): array
    {
        $problems = [];

        foreach (self::componentTags($blade, 'agro.page-header') as $tag) {
            foreach ($tag['attributes'] as $attribute) {
                if (! in_array(self::propName($attribute), $props, true)) {
                    $problems[] = ['line' => $tag['line'], 'problem' => "atributo «{$attribute}»"];
                }
            }

            if (! in_array('title', array_map(self::propName(...), $tag['attributes']), true)) {
                $problems[] = ['line' => $tag['line'], 'problem' => 'sin title'];
            }

            foreach ($tag['slots'] as $slot) {
                if ($slot !== 'actions') {
                    $problems[] = ['line' => $tag['line'], 'problem' => "slot «{$slot}»"];
                }
            }

            if ($tag['hasLooseContent']) {
                $problems[] = ['line' => $tag['line'], 'problem' => 'contenido'];
            }
        }

        return $problems;
    }

    /**
     * «ruta:línea  problema» de cada uso de las vistas cuyo problema cumple el filtro, salvo en las
     * rutas exceptuadas.
     *
     * @param callable(string): bool $filter
     * @param array<string, string>  $exceptions ruta => motivo
     *
     * @return list<string>
     */
    private function problems(callable $filter, array $exceptions = []): array
    {
        $props = self::declaredProps($this->read(self::COMPONENT));
        $found = [];

        foreach (self::bladeViews() as $path => $blade) {
            foreach (self::scan($blade, $props) as $problem) {
                if ($filter($problem['problem']) && ! array_key_exists($path, $exceptions)) {
                    $found[] = "{$path}:{$problem['line']}  {$problem['problem']}";
                }
            }
        }

        return $found;
    }

    private function read(string $relativePath): string
    {
        $path = dirname(__DIR__, 3).'/'.$relativePath;

        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }
}
