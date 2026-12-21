@props(['headers', 'rows', 'tone' => 'gray', 'title' => null, 'numericFrom' => null])
@if($title)
{{ $title }}
@endif
{{ implode(' | ', $headers) }}
@foreach($rows as $row)
{{ implode(' | ', $row) }}
@endforeach
