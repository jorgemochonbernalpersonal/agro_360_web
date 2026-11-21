<?php

namespace Tests\Unit\View;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * x-agro.form-actions solo conoce las props que declara con @props (cancelUrl y submitLabel) y no
 * pinta ningún slot: un atributo con otro nombre y el contenido de la etiqueta se descartan sin
 * avisar. Así, `:back-url` dejaba el formulario sin «Cancelar»; `submit-:label` (con los dos puntos
 * mal colocados por una conversión masiva a __()) dejaba «Guardar» en lugar de la etiqueta del
 * formulario; y un botón pasado como cuerpo o como <x-slot> no llegaba a pintarse.
 *
 * Esta prueba lee las vistas como texto, sin renderizarlas: un uso nuevo que no respete el
 * contrato falla aquí, con su fichero y su línea. Los casos del escáner comprueban que detecta cada
 * tipo de error y que no da falsos positivos.
 */
class FormActionsContractTest extends TestCase
{
    private const COMPONENT = 'resources/views/components/agro/form-actions.blade.php';

    /**
     * Vistas con contenido dentro de la etiqueta que se mantienen a propósito.
     *
     * @var array<string, string>
     */
    private const CONTENT_PENDING = [
        'resources/views/livewire/winery/wines/edit.blade.php' => 'slot «extra» con «Añadir operación», que nunca se ha pintado: decisión de producto pendiente',
    ];

    public function test_the_component_declares_the_props_and_renders_no_slot_that_this_guard_assumes(): void
    {
        $component = $this->read(self::COMPONENT);

        $this->assertSame(['cancel-url', 'submit-label'], self::declaredProps($component));
        $this->assertStringNotContainsString(
            '$slot',
            $component,
            'form-actions ya pinta un slot: actualiza esta prueba y el contrato del componente.'
        );
    }

    public function test_every_attribute_given_to_form_actions_is_one_of_its_props(): void
    {
        $props = self::declaredProps($this->read(self::COMPONENT));
        $found = [];

        foreach (self::views() as $path => $blade) {
            foreach (self::scan($blade, $props) as $problem) {
                if (str_starts_with($problem['problem'], 'atributo')) {
                    $found[] = "{$path}:{$problem['line']}  {$problem['problem']}";
                }
            }
        }

        $this->assertEmpty($found, sprintf(
            "x-agro.form-actions solo acepta %s; descarta en silencio cualquier otro atributo:\n%s",
            implode(' y ', array_map(fn (string $prop) => ':'.$prop, $props)),
            implode("\n", $found)
        ));
    }

    public function test_form_actions_is_never_given_content(): void
    {
        $props = self::declaredProps($this->read(self::COMPONENT));
        $found = [];

        foreach (self::views() as $path => $blade) {
            foreach (self::scan($blade, $props) as $problem) {
                if ($problem['problem'] === 'contenido' && ! array_key_exists($path, self::CONTENT_PENDING)) {
                    $found[] = "{$path}:{$problem['line']}  el contenido de la etiqueta (cuerpo o <x-slot>) no se pinta";
                }
            }
        }

        $this->assertEmpty($found, "x-agro.form-actions no tiene slots: se ignora todo lo que se escriba dentro.\n".implode("\n", $found));
    }

    public function test_the_pending_exceptions_are_still_needed(): void
    {
        $props = self::declaredProps($this->read(self::COMPONENT));

        foreach (self::CONTENT_PENDING as $path => $reason) {
            $stillHasContent = array_filter(
                self::scan($this->read($path), $props),
                fn (array $problem) => $problem['problem'] === 'contenido'
            );

            $this->assertNotEmpty($stillHasContent, "{$path} ya no pasa contenido ({$reason}): quítala de CONTENT_PENDING.");
        }
    }

    public function test_the_scan_sees_every_use_of_the_component(): void
    {
        $scanned = 0;
        $literal = 0;

        foreach (self::views() as $blade) {
            $scanned += count(self::formActionsTags($blade));
            $literal += (int) preg_match_all('/<x-agro\.form-actions(?=[\s\/>])/', self::withoutComments($blade));
        }

        $this->assertGreaterThan(150, $literal, 'No se encuentran los usos esperados: ¿ha cambiado la carpeta de vistas?');
        $this->assertSame($literal, $scanned, 'El escáner no ha leído alguna etiqueta (¿sin cerrar o con un formato nuevo?).');
    }

    /**
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function usages(): array
    {
        return [
            'sin atributos' => ['<x-agro.form-actions />', []],
            'props en kebab-case' => ['<x-agro.form-actions :cancel-url="roleRoute(\'a.index\')" :submit-label="__(\'Guardar\')" />', []],
            'props en camelCase' => ['<x-agro.form-actions :cancelUrl="roleRoute(\'a.index\')" :submitLabel="__(\'Guardar\')" />', []],
            'props como texto literal' => ['<x-agro.form-actions cancel-url="/lista" submit-label="Guardar" />', []],
            'valor con -> y => dentro' => ['<x-agro.form-actions :cancel-url="route(\'a.show\', [\'id\' => $wine->id])" :submit-label="__(\'Guardar\')" />', []],
            'cuerpo vacío con cierre explícito' => ['<x-agro.form-actions :cancel-url="\'/lista\'"></x-agro.form-actions>', []],
            'comentario de Blade con la etiqueta dentro' => ['{{-- <x-agro.form-actions :back-url="\'/lista\'" /> --}}', []],
            'otro componente con el mismo prefijo' => ['<x-agro.form-actions-extra :back-url="\'/lista\'" />', []],
            ':back-url en lugar de :cancel-url' => ['<x-agro.form-actions :back-url="roleRoute(\'a.index\')" :submit-label="__(\'Guardar\')" />', ['1: atributo «:back-url»']],
            'submit-:label con los dos puntos mal colocados' => ['<x-agro.form-actions :cancel-url="roleRoute(\'a.index\')" submit-:label="__(\'Crear\')" />', ['1: atributo «submit-:label»']],
            'atributo inventado' => ['<x-agro.form-actions :cancel-url="\'/lista\'" :submit-label="__(\'Guardar\')" submit-method="update" />', ['1: atributo «submit-method»']],
            'los dos errores a la vez' => ['<x-agro.form-actions :back-url="roleRoute(\'a.index\')" submit-:label="__(\'Crear\')" />', ['1: atributo «:back-url»', '1: atributo «submit-:label»']],
            'cuerpo por defecto' => ['<x-agro.form-actions><flux:button type="submit">Guardar</flux:button></x-agro.form-actions>', ['1: contenido']],
            'slots con nombre' => ['<x-agro.form-actions><x-slot:submit>Guardar</x-slot:submit><x-slot:cancel>Cancelar</x-slot:cancel></x-agro.form-actions>', ['1: contenido']],
            'etiqueta en varias líneas' => ["<div>\n    <x-agro.form-actions\n        :back-url=\"roleRoute('a.index')\"\n        :submit-label=\"__('Guardar')\"\n    />\n</div>", ['2: atributo «:back-url»']],
            'dos etiquetas, la segunda incorrecta' => ["<x-agro.form-actions :cancel-url=\"'/a'\" />\n\n<x-agro.form-actions :cancel-url=\"'/b'\" submit-:label=\"__('X')\" />", ['3: atributo «submit-:label»']],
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
            self::scan($blade, ['cancel-url', 'submit-label'])
        );

        $this->assertSame($expected, $problems);
    }

    /**
     * Problemas de cada etiqueta <x-agro.form-actions>: atributos que no son props y contenido.
     *
     * @param list<string> $props nombres de las props en kebab-case
     *
     * @return list<array{line: int, problem: string}>
     */
    private static function scan(string $blade, array $props): array
    {
        $problems = [];

        foreach (self::formActionsTags($blade) as $tag) {
            foreach ($tag['attributes'] as $name) {
                if (! in_array(self::propName($name), $props, true)) {
                    $problems[] = ['line' => $tag['line'], 'problem' => "atributo «{$name}»"];
                }
            }

            if ($tag['hasContent']) {
                $problems[] = ['line' => $tag['line'], 'problem' => 'contenido'];
            }
        }

        return $problems;
    }

    /**
     * @return list<array{line: int, attributes: list<string>, hasContent: bool}>
     */
    private static function formActionsTags(string $blade): array
    {
        $blade = self::withoutComments($blade);
        $opening = '<x-agro.form-actions';
        $tags = [];
        $offset = 0;

        while (($start = strpos($blade, $opening, $offset)) !== false) {
            $cursor = $start + strlen($opening);
            $offset = $cursor;

            if (! in_array($blade[$cursor] ?? '', [' ', "\t", "\r", "\n", '/', '>'], true)) {
                continue;
            }

            $end = self::tagEnd($blade, $cursor);
            if ($end === null) {
                continue;
            }

            $inner = rtrim(substr($blade, $cursor, $end - $cursor));
            $selfClosing = str_ends_with($inner, '/');

            $hasContent = false;
            if (! $selfClosing) {
                $close = strpos($blade, '</x-agro.form-actions>', $end);
                $hasContent = $close === false || trim(substr($blade, $end + 1, $close - $end - 1)) !== '';
            }

            preg_match_all('/([:@\w][\w\-:.@%]*)(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+))?/', $selfClosing ? substr($inner, 0, -1) : $inner, $attributes);

            $tags[] = [
                'line' => substr_count($blade, "\n", 0, $start) + 1,
                'attributes' => $attributes[1],
                'hasContent' => $hasContent,
            ];
        }

        return $tags;
    }

    /**
     * Posición del «>» que cierra la etiqueta: el primero fuera de comillas y que no sea el de «->» o «=>».
     */
    private static function tagEnd(string $blade, int $from): ?int
    {
        $quote = null;

        for ($i = $from, $length = strlen($blade); $i < $length; $i++) {
            $char = $blade[$i];

            if ($quote !== null) {
                $quote = $char === $quote ? null : $quote;
            } elseif ($char === '"' || $char === "'") {
                $quote = $char;
            } elseif ($char === '>' && ! in_array($blade[$i - 1], ['-', '='], true)) {
                return $i;
            }
        }

        return null;
    }

    /**
     * Los comentarios de Blade no se renderizan: se vacían conservando los saltos de línea.
     */
    private static function withoutComments(string $blade): string
    {
        return (string) preg_replace_callback(
            '/\{\{--.*?--\}\}/s',
            fn (array $comment) => (string) preg_replace('/[^\n]/', ' ', $comment[0]),
            $blade
        );
    }

    /**
     * Blade acepta cancel-url y cancelUrl como la misma prop; el «:» inicial solo indica que el valor es una expresión.
     */
    private static function propName(string $attribute): string
    {
        return strtolower((string) preg_replace('/(?<!^)[A-Z]/', '-$0', ltrim($attribute, ':')));
    }

    /**
     * @return list<string> props de @props([...]) en kebab-case
     */
    private static function declaredProps(string $component): array
    {
        preg_match('/@props\(\[(.*?)\]\)/s', $component, $block);
        preg_match_all("/'(\w+)'\s*=>/", $block[1] ?? '', $names);

        return array_map(fn (string $name) => self::propName($name), $names[1]);
    }

    /**
     * @return array<string, string> ruta relativa => contenido de cada vista Blade
     */
    private static function views(): array
    {
        $root = dirname(__DIR__, 3);
        $views = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/resources/views', FilesystemIterator::SKIP_DOTS)) as $file) {
            if (str_ends_with($file->getFilename(), '.blade.php')) {
                $views[str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1))] = (string) file_get_contents($file->getPathname());
            }
        }

        ksort($views);

        return $views;
    }

    private function read(string $relativePath): string
    {
        $path = dirname(__DIR__, 3).'/'.$relativePath;

        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }
}
