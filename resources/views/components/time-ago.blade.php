@props(['time'])

@if ($time !== null)
    <time datetime="{{ $time->toIso8601String() }}" title="{{ $time->isoFormat('D MMMM YYYY, HH:mm') }} {{ $time->tzName }}" {{ $attributes }}>{{ $time->diffForHumans() }}</time>
@endif
