<?php

namespace Tests;

use DOMDocument;
use DOMXPath;

/**
 * Lee los badges de estado (flux:badge) de un HTML renderizado: texto visible y color.
 */
trait ReadsStatusBadges
{
    /**
     * @return list<array{text: string, color: string}>
     */
    protected function statusBadges(string $html): array
    {
        $previous = libxml_use_internal_errors(true);

        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="utf-8"?>'.$html);

        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $badges = [];

        foreach ((new DOMXPath($document))->query('//*[@data-flux-badge and not(@data-flux-badge-icon)]') as $node) {
            preg_match('/\bbg-([a-z]+)-400\//', $node->getAttribute('class'), $color);

            $badges[] = [
                'text' => trim((string) preg_replace('/\s+/', ' ', $node->textContent)),
                'color' => $color[1] ?? '?',
            ];
        }

        return $badges;
    }

    /**
     * Cada estado esperado debe pintarse como un badge con su etiqueta y su color a la vez,
     * y ningún badge puede mostrar el código interno como texto.
     *
     * @param array<string, array{0: string, 1: string}> $expected código interno => [etiqueta, color]
     */
    protected function assertStatusBadges(string $html, array $expected): void
    {
        $badges = $this->statusBadges($html);
        $painted = array_map(fn (array $badge) => "«{$badge['text']}» {$badge['color']}", $badges);
        $texts = array_column($badges, 'text');

        foreach ($expected as $code => [$label, $color]) {
            $this->assertContains(
                "«{$label}» {$color}",
                $painted,
                "Estado {$code}: se esperaba un badge «{$label}» de color {$color}. Badges pintados: ".implode(', ', $painted)
            );
            $this->assertNotContains($code, $texts, "Estado {$code}: el código interno se muestra como texto de un badge.");
        }
    }
}
