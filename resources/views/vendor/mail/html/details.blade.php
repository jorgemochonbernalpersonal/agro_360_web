@props(['rows' => [], 'tone' => 'gray', 'title' => null, 'emphasis' => null, 'note' => null, 'link' => null])
<div class="details details-{{ $tone }}">
@if($title)
<p class="accent-{{ $tone }}">{{ $title }}</p>
@endif
@foreach($rows as [$label, $value])
<p><strong>{{ $label }}:</strong> {{ $value ?? '—' }}</p>
@endforeach
@if($emphasis !== null)
<p class="accent-{{ $tone }}">{{ $emphasis[0] }}{{ array_key_exists(1, $emphasis) ? ': '.($emphasis[1] ?? '—') : '' }}</p>
@endif
@if($note !== null && filled($note[1]))
@if($rows !== [] || $emphasis !== null)
<hr>
@endif
<p><strong>{{ $note[0] }}:</strong></p>
<p class="user-text">{!! str_replace(["\r", "\n"], '', nl2br(e($note[1]))) !!}</p>
@endif
@if($link !== null)
<p><a href="{{ $link[1] }}">{{ $link[0] }}</a></p>
@endif
</div>
