@props(['actor'])

{{-- A person's or program's name, with a badge on a program's. --}}
<span {{ $attributes->class('inline-flex flex-wrap items-center gap-x-2 gap-y-1 font-medium wrap-anywhere text-zinc-800 dark:text-white') }}>
    {{ $actor instanceof \App\Contracts\Actor ? $actor->actorName() : __('Someone') }}

    @if ($actor instanceof \App\Models\Program)
        <flux:badge size="sm" color="zinc">{{ __('Program') }}</flux:badge>
    @endif
</span>
