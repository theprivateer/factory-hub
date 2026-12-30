@props(['open', 'changes', 'hasMore', 'limit', 'describe'])

{{-- What has changed on an issue or an initiative, newest first, behind a button that calls the page's toggleChanges.
     Each change needs its actor loaded. `describe` takes one and says what happened, after the name of whoever made it.
     The page reads the changes only when it's open. --}}
<section {{ $attributes->class('space-y-3') }}>
    <flux:heading level="2" size="lg">
        <flux:button
            wire:click="toggleChanges"
            id="toggle-changes"
            size="sm"
            variant="ghost"
            inset="left"
            :icon="$open ? 'chevron-down' : 'chevron-right'"
            aria-expanded="{{ $open ? 'true' : 'false' }}"
        >{{ __('Changes') }}</flux:button>
    </flux:heading>

    @if ($open)
        @if ($changes->isEmpty())
            <flux:text>{{ __('No changes yet.') }}</flux:text>
        @else
            <ul class="space-y-2 text-sm text-zinc-600 dark:text-zinc-300">
                @foreach ($changes as $change)
                    <li wire:key="{{ class_basename($change) }}-{{ $change->id }}" class="wrap-anywhere">
                        <x-actor-name :actor="$change->actor" />
                        {{ $describe($change) }}
                        <span aria-hidden="true">·</span>
                        <x-time-ago :time="$change->created_at" class="text-zinc-500 dark:text-zinc-400" />
                    </li>
                @endforeach
            </ul>

            @if ($hasMore)
                <flux:text>{{ __('Only the newest :count changes are shown.', ['count' => $limit]) }}</flux:text>
            @endif
        @endif
    @endif
</section>
