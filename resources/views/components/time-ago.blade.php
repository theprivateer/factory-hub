@props(['time'])

{{-- @endif is on the same line so that no space comes after it, for a full stop to follow. --}}
@if ($time !== null)
    <time datetime="{{ $time->toIso8601String() }}" title="{{ $time->isoFormat('D MMMM YYYY, HH:mm') }} {{ $time->tzName }}" {{ $attributes }}>{{ $time->diffForHumans() }}</time>@endif
