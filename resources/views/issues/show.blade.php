<x-layouts::app :title="$issue->identifier().' '.$issue->title">
    <div class="max-w-3xl space-y-6">
        <div class="space-y-1">
            <flux:text class="tabular-nums">{{ $issue->identifier() }}</flux:text>
            <flux:heading size="xl" level="1" class="wrap-anywhere">{{ $issue->title }}</flux:heading>
        </div>

        @if ($issue->description === null)
            <flux:text>{{ __('No description.') }}</flux:text>
        @else
            <x-markdown :content="$issue->description" />
        @endif

        <flux:separator variant="subtle" />

        <flux:text>{{ __("The rest of this page isn't built yet.") }}</flux:text>
    </div>
</x-layouts::app>
