@props(['heading', 'issues', 'remove' => null])

{{-- A list of issues, such as those linked to an issue or in an initiative, each with its id, title and status. Each needs
     its project loaded. `remove`, if given, takes an issue and gives the name of its remove button and the page's call it
     makes. --}}
<section {{ $attributes->class('space-y-2') }}>
    <flux:heading level="2">{{ $heading }}</flux:heading>

    {{-- The rows move up when one goes, so the second click of a double click could remove the next. It goes no further.
         Only on the buttons: wire:navigate needs every click on a title, or the browser follows the link itself. --}}
    <ul
        @if ($remove !== null) x-on:click.capture="if ($event.detail > 1 && $event.target.closest('button')) $event.stopPropagation()" @endif
        class="divide-y divide-zinc-200 dark:divide-zinc-700"
    >
        @foreach ($issues as $issue)
            <li wire:key="listed-{{ $issue->id }}" class="flex items-baseline gap-3 py-2 text-sm">
                <span class="shrink-0 text-zinc-500 tabular-nums dark:text-zinc-400">{{ $issue->identifier() }}</span>
                <span class="min-w-0 flex-1 wrap-anywhere">
                    <flux:link :href="route('issues.show', $issue->identifier())" variant="ghost" wire:navigate>{{ $issue->title }}</flux:link>
                </span>
                <span class="shrink-0 text-zinc-500 dark:text-zinc-400">{{ $issue->status->label() }}</span>

                @if ($remove !== null)
                    @php(['name' => $name, 'call' => $call] = $remove($issue))

                    <flux:button wire:click="{{ $call }}" size="xs" variant="ghost" icon="x-mark" aria-label="{{ $name }}" class="-my-1 shrink-0 self-center" />
                @endif
            </li>
        @endforeach
    </ul>
</section>
