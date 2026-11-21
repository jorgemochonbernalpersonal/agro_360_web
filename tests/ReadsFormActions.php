<?php

namespace Tests;

use DOMDocument;
use DOMXPath;

/**
 * Lee el pie de un formulario (x-agro.form-actions) de un HTML renderizado: botón Cancelar,
 * etiqueta del botón de envío y sus estados de carga.
 */
trait ReadsFormActions
{
    /**
     * @return array{
     *     cancel: array{href: string, text: string}|null,
     *     submit: array{label: string, loading: string, disables: bool, dims: bool}
     * }
     */
    protected function formActions(string $html): array
    {
        $previous = libxml_use_internal_errors(true);

        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="utf-8"?>'.$html);

        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $xpath = new DOMXPath($document);
        $cancel = $xpath->query('//*[@data-cy="cancel-button"]');
        $submit = $xpath->query('//*[@data-cy="submit-button"]');

        $this->assertCount(1, $submit, 'Se esperaba un único botón de envío (data-cy="submit-button").');
        $this->assertLessThanOrEqual(1, $cancel->length, 'Se esperaba como máximo un botón Cancelar.');

        $button = $submit->item(0);
        $text = fn (string $attribute): string => trim((string) preg_replace('/\s+/', ' ', (string) $xpath->query(
            './/span[@*[name()="'.$attribute.'"]]',
            $button,
        )->item(0)?->textContent));

        return [
            'cancel' => $cancel->length === 0 ? null : [
                'href' => $cancel->item(0)->getAttribute('href'),
                'text' => trim((string) preg_replace('/\s+/', ' ', $cancel->item(0)->textContent)),
            ],
            'submit' => [
                'label' => $text('wire:loading.remove'),
                'loading' => $text('wire:loading'),
                'disables' => $button->getAttribute('wire:loading.attr') === 'disabled',
                'dims' => str_contains($button->getAttribute('wire:loading.class'), 'opacity-60')
                    && str_contains($button->getAttribute('wire:loading.class'), 'cursor-not-allowed'),
            ],
        ];
    }

    /**
     * El pie lleva el botón Cancelar hacia $cancelUrl (o ninguno si es null) y el de envío con
     * $submitLabel, que se deshabilita y muestra «Guardando...» mientras Livewire envía el formulario.
     */
    protected function assertFormActions(string $html, ?string $cancelUrl, string $submitLabel): void
    {
        $this->assertSame(
            [
                'cancel' => $cancelUrl === null ? null : ['href' => $cancelUrl, 'text' => __('Cancelar')],
                'submit' => ['label' => $submitLabel, 'loading' => __('Guardando...'), 'disables' => true, 'dims' => true],
            ],
            $this->formActions($html),
        );
    }
}
