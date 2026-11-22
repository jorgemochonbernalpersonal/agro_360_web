<?php

namespace Tests;

use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * Lee la cabecera de página (x-agro.page-header) de un HTML renderizado: título, descripción y los
 * enlaces y botones de sus acciones. Se apoya en el marcado del propio componente (título y
 * descripción de Flux en el primer bloque, acciones en el segundo) y no en clases de estilo.
 */
trait ReadsPageHeader
{
    /**
     * `actions` es null si la cabecera no pinta el contenedor de acciones; los botones envueltos en un
     * enlace cuentan una sola vez, con el href del enlace.
     *
     * @return array{
     *     title: string,
     *     description: string|null,
     *     actions: list<array{text: string, href: string|null}>|null,
     *     wraps: bool
     * }
     */
    protected function pageHeader(string $html): array
    {
        $previous = libxml_use_internal_errors(true);

        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="utf-8"?>'.$html);

        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $xpath = new DOMXPath($document);
        $headings = $xpath->query('//h1[@data-flux-heading]');

        $this->assertCount(1, $headings, 'Se esperaba un único título de página (h1).');

        $heading = $headings->item(0);
        /** @var DOMElement $header */
        $header = $heading->parentNode->parentNode;
        $subheading = $xpath->query('./*[@data-flux-subheading]', $heading->parentNode)->item(0);
        $actions = $xpath->query('./div[2]', $header)->item(0);
        $text = fn (?\DOMNode $node): string => trim((string) preg_replace('/\s+/', ' ', (string) $node?->textContent));

        return [
            'title' => $text($heading),
            'description' => $subheading === null ? null : $text($subheading),
            'actions' => $actions === null ? null : array_map(
                fn (DOMElement $control) => ['text' => $text($control), 'href' => $control->getAttribute('href') ?: null],
                iterator_to_array($xpath->query('.//a | .//button[not(ancestor::a)]', $actions), false)
            ),
            'wraps' => str_contains($header->getAttribute('class'), 'flex-wrap'),
        ];
    }

    /**
     * @param array{actions: list<array{text: string, href: string|null}>|null} $header
     */
    protected function assertHeaderHasAction(array $header, string $text, ?string $href): void
    {
        $this->assertNotNull($header['actions'], "La cabecera no tiene acciones: se esperaba «{$text}».");
        $this->assertContains(['text' => $text, 'href' => $href], $header['actions'], "La cabecera no tiene la acción «{$text}» hacia ".($href ?? 'ninguna URL').'.');
    }
}
