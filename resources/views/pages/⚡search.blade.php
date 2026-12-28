<?php

use App\Actions\Issues\SearchIssues;
use App\Enums\IssueStatus;
use App\Models\Issue;
use App\Models\Project;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Search across every project, filtered by project and status. It only reads. An issue's id goes straight to the issue.
 */
new class extends Component
{
    use WithPagination;

    /**
     * What's searched for. A new search is a new page load, so it never changes here. The URL can put anything here, so
     * it has no type and is cleaned before it's used.
     *
     * @var string
     */
    #[Url(as: 'q', except: '')]
    #[Locked]
    public $q = '';

    /**
     * The key of the project to filter to; an empty one means them all. The URL and the browser can put anything here, so
     * it has no type and is cleaned before it's used.
     *
     * @var string
     */
    #[Url(as: 'project', except: '')]
    public $projectKey = '';

    /**
     * The values of the statuses whose pills are on, in the order they were chosen; none means every one. They're cleaned
     * as the project is.
     *
     * @var list<string>
     */
    #[Url(as: 'status', except: [])]
    public $statuses = [];

    public function mount(): void
    {
        // As the address has it: Livewire reads `true` or `1e3` there as a boolean or a number, not as words.
        $text = request()->query('q');
        $search = app(SearchIssues::class);
        $this->q = is_string($text) ? $search->clean($text) : '';

        $issue = $search->exact($this->q);

        if ($issue !== null) {
            $this->redirectRoute('issues.show', $issue->identifier());

            return;
        }

        $this->cleanProjectKey();
        $this->cleanStatuses();
    }

    /**
     * Livewire fails on a key below a string, so one is given an array to land in, which is then cleaned away.
     */
    public function updatingProjectKey(mixed $value, ?string $key = null): void
    {
        if ($key !== null) {
            $this->projectKey = [];
        }
    }

    /**
     * The pills only set the list or one of its items, so a key below anything but a list, or deeper than an item,
     * empties the list first.
     */
    public function updatingStatuses(mixed $value, ?string $key = null): void
    {
        if ($key !== null && (! is_array($this->statuses) || str_contains($key, '.'))) {
            $this->statuses = [];
        }
    }

    public function updatedProjectKey(): void
    {
        $this->cleanProjectKey();
        $this->resetPage();
    }

    public function updatedStatuses(): void
    {
        $this->cleanStatuses();
        $this->resetPage();
    }

    public function clearStatuses(): void
    {
        if ($this->statuses === []) {
            return;
        }

        $this->statuses = [];
        $this->resetPage();
    }

    /**
     * Keep only the key of a project there is.
     */
    private function cleanProjectKey(): void
    {
        $key = is_string($this->projectKey) ? Project::normaliseKey($this->projectKey) : '';

        $this->projectKey = $this->projects->firstWhere('key', $key)->key ?? '';
    }

    /**
     * Keep only the statuses there are, once each. Their order is left alone: a reply that reordered them could undo a
     * pill pressed while the request was running.
     */
    private function cleanStatuses(): void
    {
        $statuses = [];

        foreach (is_array($this->statuses) ? $this->statuses : [] as $value) {
            $status = is_string($value) ? IssueStatus::tryFrom($value) : null;

            if ($status !== null) {
                $statuses[$status->value] = $status->value;
            }
        }

        $this->statuses = array_values($statuses);
    }

    /**
     * The projects to filter by.
     *
     * @return Collection<int, Project>
     */
    #[Computed]
    public function projects(): Collection
    {
        return Project::query()->orderBy('name')->orderBy('id')->get();
    }

    /**
     * The page of results. A page past the last is the last one instead.
     *
     * @return LengthAwarePaginator<int, Issue>
     */
    #[Computed]
    public function results(): LengthAwarePaginator
    {
        $statuses = array_map(IssueStatus::from(...), $this->statuses);
        $project = $this->projects->firstWhere('key', $this->projectKey);
        $search = app(SearchIssues::class);
        $results = $search->handle($this->q, $project, $statuses);

        if ($results->isEmpty() && $results->currentPage() > 1) {
            $this->setPage($results->lastPage());
            $results = $search->handle($this->q, $project, $statuses);
        }

        return $results;
    }

    public function render(): View
    {
        return $this->view()->title(__('Search'));
    }
};
?>

<div class="space-y-6">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <flux:heading size="xl" level="1">{{ __('Search') }}</flux:heading>

        <flux:select wire:model.live="projectKey" aria-label="{{ __('Filter by project') }}" class="w-60!">
            <flux:select.option value="">{{ __('All projects') }}</flux:select.option>

            @foreach ($this->projects as $option)
                <flux:select.option value="{{ $option->key }}" wire:key="project-{{ $option->id }}">{{ $option->name }}</flux:select.option>
            @endforeach
        </flux:select>
    </div>

    {{-- A plain form: it searches on Enter or the button, since only whole words match, and an id goes to its issue
         without the search staying in the browser's history. The filters go with it. --}}
    <form method="get" action="{{ route('search') }}" role="search" class="flex items-center gap-3">
        <div class="min-w-0 max-w-xl flex-1">
            <flux:input name="q" value="{{ $q }}" maxlength="{{ SearchIssues::MAX_LENGTH }}" icon="magnifying-glass" aria-label="{{ __('Search issues') }}" autocomplete="off" :autofocus="$q === ''" />
        </div>

        <flux:button type="submit">{{ __('Search') }}</flux:button>

        @if ($projectKey !== '')
            <input type="hidden" name="project" value="{{ $projectKey }}" wire:key="filter-project">
        @endif

        @foreach ($statuses as $status)
            <input type="hidden" name="status[]" value="{{ $status }}" wire:key="filter-status-{{ $status }}">
        @endforeach
    </form>

    <div class="flex flex-wrap items-center gap-3">
        <flux:checkbox.group wire:model.live="statuses" variant="pills" aria-label="{{ __('Filter by status') }}">
            @foreach (IssueStatus::cases() as $status)
                <flux:checkbox value="{{ $status->value }}" label="{{ $status->label() }}" wire:key="status-{{ $status->value }}" />
            @endforeach
        </flux:checkbox.group>

        {{-- Always there and never disabled, so pressing it doesn't drop the focus. --}}
        <flux:button wire:click="clearStatuses" size="sm" variant="ghost">{{ __('Clear') }}</flux:button>
    </div>

    <div wire:loading.class="opacity-60" wire:target="projectKey, statuses, clearStatuses, gotoPage, nextPage, previousPage">
        @if ($q === '')
            <flux:text>{{ __('Search titles, descriptions and comments, or type an issue\'s id.') }}</flux:text>
        @elseif ($this->results->total() === 0)
            <flux:text>{{ __('No issues match.') }}</flux:text>
        @else
            <flux:table :paginate="$this->results">
                <flux:table.columns>
                    <flux:table.column>{{ __('Issue') }}</flux:table.column>
                    <flux:table.column>{{ __('Title') }}</flux:table.column>
                    <flux:table.column>{{ __('Project') }}</flux:table.column>
                    <flux:table.column>{{ __('Status') }}</flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($this->results as $issue)
                        <flux:table.row :key="$issue->id">
                            <flux:table.cell class="tabular-nums">{{ $issue->identifier() }}</flux:table.cell>
                            <flux:table.cell variant="strong" class="min-w-64 whitespace-normal! wrap-anywhere">
                                <flux:link :href="route('issues.show', $issue->identifier())" variant="ghost" wire:navigate>{{ $issue->title }}</flux:link>
                            </flux:table.cell>
                            <flux:table.cell class="min-w-32 whitespace-normal! wrap-anywhere">{{ $issue->project->name }}</flux:table.cell>
                            <flux:table.cell>{{ $issue->status->label() }}</flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        @endif
    </div>
</div>
