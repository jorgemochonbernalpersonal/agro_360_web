@props(['rows' => [], 'tone' => 'gray', 'title' => null, 'emphasis' => null, 'note' => null, 'link' => null])
@if($title)
{{ $title }}
@endif
@foreach($rows as [$label, $value])
{{ $label }}: {{ $value ?? '—' }}
@endforeach
@if($emphasis !== null)
{{ $emphasis[0] }}{{ array_key_exists(1, $emphasis) ? ': '.($emphasis[1] ?? '—') : '' }}
@endif
@if($note !== null && filled($note[1]))
{{ $note[0] }}: {{ $note[1] }}
@endif
@if($link !== null)
{{ $link[0] }}: {{ $link[1] }}
@endif
