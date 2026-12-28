<?php

use App\Actions\Projects\ListProjectsWithTriageCounts;
use App\Models\Project;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * The sidebar's links, with how many issues are in Triage. It's a component of its own so the counts can follow a move
 * without a reload.
 */
new class extends Component
{
    /**
     * The page's route name and project. They're passed in because, on an update, the request is Livewire's own.
     */
    #[Locked]
    public ?string $current = null;

    #[Locked]
    public ?int $projectId = null;

    /**
     * Re-render, which counts again.
     */
    #[On('triage-changed')]
    public function refreshCounts(): void {}

    /**
     * @return Collection<int, Project>
     */
    #[Computed]
    public function projects(): Collection
    {
        return app(ListProjectsWithTriageCounts::class)->handle();
    }

    public function isCurrent(string $route, ?Project $project = null): bool
    {
        return $this->current === $route && ($project === null || $this->projectId === $project->id);
    }
};
?>

{{-- Its children take part in the sidebar's flex layout, so the project list still scrolls. --}}
<div class="contents">
    <flux:sidebar.nav aria-label="{{ __('Main') }}">
        <flux:sidebar.item icon="plus" :href="route('issues.create')" :current="$this->isCurrent('issues.create')" wire:navigate>{{ __('New issue') }}</flux:sidebar.item>
        <flux:sidebar.item icon="inbox" :href="route('triage')" :current="$this->isCurrent('triage')" :badge="$this->projects->sum('triage_count')" wire:navigate>{{ __('Triage') }}</flux:sidebar.item>
        <flux:sidebar.item icon="flag" :href="route('initiatives')" :current="$this->isCurrent('initiatives')" wire:navigate>{{ __('Initiatives') }}</flux:sidebar.item>
        <flux:sidebar.item icon="magnifying-glass" :href="route('search')" :current="$this->isCurrent('search')" wire:navigate>{{ __('Search') }}</flux:sidebar.item>

        @can('admin')
            <flux:sidebar.item icon="cog-6-tooth" :href="route('admin')" :current="$this->isCurrent('admin')" wire:navigate>{{ __('Admin') }}</flux:sidebar.item>
        @endcan
    </flux:sidebar.nav>

    {{-- No gap below it, so the list scrolls away right under the line. --}}
    <flux:separator class="-mb-4" />

    {{-- Each page starts with this list at the top, so scroll down to the current item when it's below the fold. --}}
    <flux:sidebar.nav
        class="min-h-0 flex-1 gap-3 overflow-y-auto pt-3"
        aria-label="{{ __('Projects') }}"
        x-init="$el.scrollTop = Math.max(0, ($el.querySelector('[data-current]')?.getBoundingClientRect().bottom ?? 0) - $el.getBoundingClientRect().bottom)"
    >
        @foreach ($this->projects as $project)
            {{-- Flux's own heading colour is too faint to read in light mode. The heading is the group's first child. --}}
            <flux:sidebar.group wire:key="sidebar-project-{{ $project->id }}" :heading="$project->name" class="*:first:text-zinc-700 dark:*:first:text-zinc-400">
                <flux:sidebar.item icon="queue-list" :href="route('projects.show', $project)" :current="$this->isCurrent('projects.show', $project)" wire:navigate>{{ __('Issues') }}</flux:sidebar.item>
                <flux:sidebar.item icon="inbox" :href="route('projects.triage', $project)" :current="$this->isCurrent('projects.triage', $project)" :badge="$project->triage_count ?: null" wire:navigate>{{ __('Triage') }}</flux:sidebar.item>
            </flux:sidebar.group>
        @endforeach
    </flux:sidebar.nav>
</div>
