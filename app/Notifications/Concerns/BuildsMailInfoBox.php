<?php

namespace App\Notifications\Concerns;

use Illuminate\Support\HtmlString;

trait BuildsMailInfoBox
{
    protected function infoBox(array $rows, string $tone = 'gray', ?array $emphasis = null, ?array $note = null, ?array $link = null): HtmlString
    {
        return $this->mailComponent('details', compact('rows', 'tone', 'emphasis', 'note', 'link'));
    }

    protected function dataTable(array $headers, array $rows, string $tone = 'gray', ?string $title = null): HtmlString
    {
        return $this->mailComponent('data-table', compact('headers', 'rows', 'tone', 'title'));
    }

    private function mailComponent(string $component, array $data): HtmlString
    {
        return new HtmlString(trim(view('vendor.mail.html.'.$component, $data)->render()));
    }
}
