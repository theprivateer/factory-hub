@props(['matches', 'label', 'issue' => null, 'search' => '', 'showOriginals' => false])

{{-- A search for an issue other than `issue`, if there's one yet, what it finds, and why nothing could be picked. The page
     has the search in `search` and the choice in `originalId`. Attributes such as autofocus go to the search field. --}}
<flux:input
    wire:model.live.debounce.300ms="search"
    :$label
    :placeholder="__('Search by id or title')"
    icon="magnifying-glass"
    autocomplete="off"
    :$attributes
/>

<x-issue-matches :$matches :$search :own-id="$issue?->identifier()" :$showOriginals />

<flux:error name="originalId" />
