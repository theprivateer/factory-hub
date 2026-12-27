@props(['matches', 'search' => ''])

{{-- What a search for an issue finds, to pick one from. The page has the search in `search` and the choice in `originalId`. --}}
<div wire:loading.class="opacity-60" wire:target="search">
    @if ($matches->isNotEmpty())
        {{-- Keyed by the results, so new ones get a new group: Flux makes a radio reachable by Tab
             only when its group starts, so one that lost that radio couldn't be tabbed into. A starting
             group picks its first radio even with a later one chosen, and tabbing to the first would
             choose it instead, so the chosen one takes that place, without taking the focus. --}}
        <flux:radio.group
            wire:key="matches-{{ implode('-', $matches->modelKeys()) }}"
            wire:model="originalId"
            x-init="$nextTick(() => $el.querySelector('[aria-checked=true]')?._focusable.focus(false))"
            aria-label="{{ __('Matching issues') }}"
        >
            @foreach ($matches as $match)
                <flux:radio
                    wire:key="match-{{ $match->id }}"
                    value="{{ $match->id }}"
                    :label="$match->identifier().' '.$match->title"
                    :description="$match->status->label()"
                    class="wrap-anywhere"
                />
            @endforeach
        </flux:radio.group>
    @elseif (trim($search) !== '')
        <flux:text>{{ __('No issues match.') }}</flux:text>
    @endif
</div>
