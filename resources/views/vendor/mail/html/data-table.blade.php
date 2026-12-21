@props(['headers', 'rows', 'tone' => 'gray', 'title' => null, 'numericFrom' => null])
@if($title)
<p class="data-title accent-{{ $tone }}">{{ $title }}</p>
@endif
<table class="data-table" width="100%" cellpadding="0" cellspacing="0">
<tr>
@foreach($headers as $header)
<th class="head-{{ $tone }}{{ $numericFrom !== null && $loop->index >= $numericFrom ? ' align-right' : '' }}">{{ $header }}</th>
@endforeach
</tr>
@foreach($rows as $row)
<tr>
@foreach($row as $cell)
<td class="{{ $numericFrom !== null && $loop->index >= $numericFrom ? 'align-right' : '' }}">{{ $cell }}</td>
@endforeach
</tr>
@endforeach
</table>
