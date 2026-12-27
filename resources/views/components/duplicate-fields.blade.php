@props(['issue', 'matches', 'search' => ''])

{{-- What's in the duplicate box's form, to pick the original of `issue`. The page has the search in `search`, the choice
     in `originalId` and the move in `markDuplicate`. Attributes such as autofocus go to the search field. --}}
<div class="space-y-2">
    <flux:heading size="lg">{{ __('Mark :issue as a duplicate', ['issue' => $issue->identifier()]) }}</flux:heading>
    <flux:text class="wrap-anywhere">{{ $issue->title }}</flux:text>
</div>

<flux:input
    wire:model.live.debounce.300ms="search"
    :label="__('Original issue')"
    :placeholder="__('Search by id or title')"
    icon="magnifying-glass"
    autocomplete="off"
    :$attributes
/>

<x-issue-matches :matches="$matches" :search="$search" />

<flux:error name="originalId" />
<flux:error name="link" />

<div class="flex justify-end gap-2">
    <flux:modal.close>
        <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
    </flux:modal.close>

    {{-- Not a submit button: wire:submit disables those while it runs, which drops the focus out of the box. Enter in
         the search field still submits the form. --}}
    <flux:button wire:click="markDuplicate" variant="primary">{{ __('Mark as duplicate') }}</flux:button>
</div>
