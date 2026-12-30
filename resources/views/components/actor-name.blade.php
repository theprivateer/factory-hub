@props(['actor', 'unknown' => __('Someone')])

{{-- A person's or program's name, with a badge on a program's. `unknown` is what to show when there's no actor. --}}
<span {{ $attributes->class('inline-flex flex-wrap items-center gap-x-2 gap-y-1 font-medium wrap-anywhere text-zinc-800 dark:text-white') }}>
    {{ $actor instanceof \App\Contracts\Actor ? $actor->actorName() : $unknown }}

    @if ($actor instanceof \App\Models\Program)
        <flux:badge size="sm" color="zinc">{{ __('Program') }}</flux:badge>
    @endif
</span>
