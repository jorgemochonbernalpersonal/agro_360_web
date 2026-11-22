<?php

namespace Tests;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Lee las vistas Blade como texto, sin renderizarlas, y devuelve para cada etiqueta de un componente
 * <x-...> sus atributos, los slots que recibe y si deja contenido suelto en el cuerpo. Sirve a los
 * guardarraíles que comprueban que las vistas respetan el contrato real de un componente.
 *
 * Un slot pertenece al componente más interno que lo contiene: el <x-slot> de un componente anidado
 * dentro de un slot no cuenta como slot de la etiqueta que se analiza. Las directivas de control de
 * flujo (@if, @can, @foreach…) que solo envuelven un slot no son contenido.
 */
trait ScansBladeComponents
{
    /**
     * @return list<array{line: int, attributes: list<string>, slots: list<string>, hasLooseContent: bool}>
     */
    protected static function componentTags(string $blade, string $component): array
    {
        $blade = self::withoutBladeComments($blade);
        $opening = "<x-{$component}";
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
            $body = ['slots' => [], 'hasLooseContent' => false];

            if (! $selfClosing) {
                $close = strpos($blade, "</x-{$component}>", $end);
                $body = $close === false
                    ? ['slots' => [], 'hasLooseContent' => true]
                    : self::bodyOf(substr($blade, $end + 1, $close - $end - 1));
            }

            preg_match_all('/([:@\w][\w\-:.@%]*)(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+))?/', $selfClosing ? substr($inner, 0, -1) : $inner, $attributes);

            $tags[] = ['line' => substr_count($blade, "\n", 0, $start) + 1, 'attributes' => $attributes[1], ...$body];
        }

        return $tags;
    }

    /**
     * Slots propios del cuerpo y si hay algo más que slots (texto, HTML o componentes sueltos).
     *
     * @return array{slots: list<string>, hasLooseContent: bool}
     */
    private static function bodyOf(string $body): array
    {
        $slots = [];
        $loose = '';
        $depth = 0;
        $insideSlot = false;
        $position = 0;
        $tag = '/<(\/?)(x-slot|x-[\w.\-]+|flux:[\w.\-:]+|livewire:[\w.\-]+)(?=[\s\/>:])/';

        while (preg_match($tag, $body, $match, PREG_OFFSET_CAPTURE, $position)) {
            [$found, $offset] = $match[0];
            $isClosing = $match[1][0] === '/';
            $name = $match[2][0];

            $loose .= $depth === 0 && ! $insideSlot ? self::withoutBladeDirectives(substr($body, $position, $offset - $position)) : '';

            $end = self::tagEnd($body, $offset + strlen($found));
            if ($end === null) {
                break;
            }

            $text = substr($body, $offset, $end - $offset + 1);

            if ($name === 'x-slot') {
                if ($depth === 0 && $isClosing) {
                    $insideSlot = false;
                } elseif ($depth === 0) {
                    $slots[] = preg_match('/^<x-slot:([\w.\-]+)/', $text, $slot) || preg_match('/name\s*=\s*["\']([^"\']+)["\']/', $text, $slot) ? $slot[1] : '';
                    $insideSlot = true;
                }
            } elseif ($isClosing) {
                $depth = max(0, $depth - 1);
            } else {
                $loose .= $depth === 0 && ! $insideSlot ? $text : '';
                $depth += str_ends_with(rtrim(substr($text, 0, -1)), '/') ? 0 : 1;
            }

            $position = $end + 1;
        }

        $loose .= $depth === 0 && ! $insideSlot ? self::withoutBladeDirectives(substr($body, $position)) : '';

        return ['slots' => $slots, 'hasLooseContent' => trim($loose) !== ''];
    }

    /**
     * Quita las directivas que no escriben nada por sí solas, junto con los bloques @php y los comentarios HTML.
     */
    private static function withoutBladeDirectives(string $text): string
    {
        $text = (string) preg_replace(['/@php\b.*?@endphp/s', '/<!--.*?-->/s'], '', $text);
        $text = (string) preg_replace(
            '/@(?:if|elseif|unless|can|cannot|canany|isset|empty|foreach|forelse|for|while|switch|case|auth|guest|env|production)\b\s*(\((?:[^()]++|(?1))*\))?/',
            '',
            $text
        );

        return (string) preg_replace(
            '/@(?:else|endif|endunless|endcan|endcannot|endcanany|endisset|endempty|endforeach|endforelse|endfor|endwhile|endswitch|endauth|endguest|endenv|endproduction|break|default)\b/',
            '',
            $text
        );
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
    private static function withoutBladeComments(string $blade): string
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
     * Props de un @props([...]) plano (nombres solos o con valor por defecto sin comas), en kebab-case.
     *
     * @return list<string>
     */
    private static function declaredProps(string $componentSource): array
    {
        preg_match('/@props\(\[(.*?)\]\)/s', $componentSource, $block);
        preg_match_all("/'(\w+)'\s*(?:=>\s*[^,\]]+)?\s*(?:,|$)/", $block[1] ?? '', $names);

        return array_map(fn (string $name) => self::propName($name), $names[1]);
    }

    /**
     * @return array<string, string> ruta relativa => contenido de cada vista Blade
     */
    private static function bladeViews(): array
    {
        $root = dirname(__DIR__);
        $views = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/resources/views', FilesystemIterator::SKIP_DOTS)) as $file) {
            if (str_ends_with($file->getFilename(), '.blade.php')) {
                $views[str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1))] = (string) file_get_contents($file->getPathname());
            }
        }

        ksort($views);

        return $views;
    }
}
