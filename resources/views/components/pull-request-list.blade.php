@props(['pullRequests'])

{{-- An issue's GitHub pull requests, each with its repository and number, title, whether it says it fixes the issue, and
     state, in the style of x-issue-list. On a phone the repository goes above the title, which a long name would squeeze.
     Their text is written outside Hub. --}}
<section {{ $attributes->class('space-y-2') }}>
    <flux:heading level="2">{{ __('Pull requests') }}</flux:heading>

    <ul class="divide-y divide-zinc-200 dark:divide-zinc-700">
        @foreach ($pullRequests as $pullRequest)
            <li wire:key="pull-request-{{ $pullRequest->id }}" class="flex items-baseline gap-3 py-2 text-sm">
                <div class="flex min-w-0 flex-1 flex-col sm:flex-row sm:items-baseline sm:gap-3">
                    <span class="wrap-anywhere text-zinc-500 tabular-nums sm:max-w-2/5 sm:shrink-0 dark:text-zinc-400">{{ $pullRequest->repository_name }}#{{ $pullRequest->number }}</span>
                    <span class="min-w-0 wrap-anywhere sm:flex-1">
                        <flux:link :href="$pullRequest->url" variant="ghost">{{ $pullRequest->title }}</flux:link>
                    </span>
                </div>
                <span class="shrink-0 text-zinc-500 dark:text-zinc-400">{{ $pullRequest->fixesIssue() ? __('Fixes').' · ' : '' }}{{ $pullRequest->state->label() }}</span>
            </li>
        @endforeach
    </ul>
</section>
