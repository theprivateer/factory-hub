@props(['initiative'])

{{-- How much of an initiative is done, such as "66% 4 of 6". Load Initiative::progressCounts() first.

     Relative, or the hidden text is placed outside a table's own scrolling and widens the page. --}}
@php($percentage = $initiative->progress())

<span {{ $attributes->class('relative whitespace-nowrap tabular-nums') }}>
    @if ($percentage === null)
        <span aria-hidden="true">–</span>
        <span class="sr-only">{{ __('No issues to count') }}</span>
    @else
        <span class="font-medium text-zinc-800 dark:text-white">{{ $percentage }}%</span>
        <span class="text-zinc-500 dark:text-zinc-400">{{ __(':done of :counted', ['done' => $initiative->done_issues_count, 'counted' => $initiative->counted_issues_count]) }}</span>
    @endif
</span>
