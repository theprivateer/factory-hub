@props(['label'])

<flux:badge size="sm" color="zinc" {{ $attributes->class('gap-1.5') }}>
    <span class="size-2 shrink-0 rounded-full" style="background-color: {{ $label->colour }}" aria-hidden="true"></span>
    {{ $label->name }}
</flux:badge>
