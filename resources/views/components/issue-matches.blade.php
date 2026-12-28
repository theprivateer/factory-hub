@props(['matches', 'search' => '', 'ownId' => null, 'showOriginals' => false])

{{-- What a search for an issue finds, to pick one from. The page has the search in `search` and the choice in `originalId`.
     `ownId` is the id of the issue left out of the results, to say so when it's searched for. With `showOriginals`, a
     result that's a duplicate says of which; each then needs its outgoing links loaded. --}}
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
                @php($original = $showOriginals ? $match->issuesLinkedAs(\App\Enums\IssueLinkType::DuplicateOf)->first() : null)

                <flux:radio
                    wire:key="match-{{ $match->id }}"
                    value="{{ $match->id }}"
                    :label="$match->identifier().' '.$match->title"
                    :description="$original === null ? $match->status->label() : __('Duplicate of :issue', ['issue' => $original->identifier()])"
                    class="wrap-anywhere"
                />
            @endforeach
        </flux:radio.group>
    @elseif ($ownId !== null && strcasecmp(trim($search), $ownId) === 0)
        <flux:text>{{ __(':issue is this issue.', ['issue' => $ownId]) }}</flux:text>
    @elseif (trim($search) !== '')
        <flux:text>{{ __('No issues match.') }}</flux:text>
    @endif
</div>
