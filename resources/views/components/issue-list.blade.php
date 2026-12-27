@props(['heading', 'issues'])

{{-- Issues linked to the one on the page, each with its id, title and status. Each needs its project loaded. --}}
<section {{ $attributes->class('space-y-2') }}>
    <flux:heading level="2">{{ $heading }}</flux:heading>

    <ul class="divide-y divide-zinc-200 dark:divide-zinc-700">
        @foreach ($issues as $issue)
            <li wire:key="listed-{{ $issue->id }}" class="flex items-baseline gap-3 py-2 text-sm">
                <span class="shrink-0 text-zinc-500 tabular-nums dark:text-zinc-400">{{ $issue->identifier() }}</span>
                <span class="min-w-0 flex-1 wrap-anywhere">
                    <flux:link :href="route('issues.show', $issue->identifier())" variant="ghost" wire:navigate>{{ $issue->title }}</flux:link>
                </span>
                <span class="shrink-0 text-zinc-500 dark:text-zinc-400">{{ $issue->status->label() }}</span>
            </li>
        @endforeach
    </ul>
</section>
