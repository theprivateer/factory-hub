<?php

use App\Actions\Issues\ListProjectIssues;
use App\Enums\IssueSort;
use App\Enums\IssueStatus;
use App\Models\Issue;
use App\Models\Project;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * One project's issues, filtered by status and sorted. It only reads them.
 */
new class extends Component
{
    use WithPagination;

    #[Locked]
    public Project $project;

    /**
     * The values of the statuses whose pills are on, in the order they were chosen; none means every open one. The URL
     * and the browser can put anything here, so it has no type and is cleaned before it's used.
     *
     * @var list<string>
     */
    #[Url(as: 'status', except: [])]
    public $statuses = [];

    /**
     * The value of an IssueSort, cleaned as the statuses are.
     *
     * @var string
     */
    #[Url(except: 'priority')]
    public $sort = 'priority';

    public function mount(): void
    {
        $this->cleanStatuses();
        $this->cleanSort();
    }

    /**
     * A forged update can name a key below a value, which Livewire fails on when that value is a string or null,
     * even one set earlier in the same request. The pills only set the list or one of its items, so a key below
     * anything but a list, or deeper than an item, empties the list first.
     */
    public function updatingStatuses(mixed $value, ?string $key = null): void
    {
        if ($key !== null && (! is_array($this->statuses) || str_contains($key, '.'))) {
            $this->statuses = [];
        }
    }

    /**
     * The sort has no keys at all, so one is given an array to land in, which is then cleaned away.
     */
    public function updatingSort(mixed $value, ?string $key = null): void
    {
        if ($key !== null) {
            $this->sort = [];
        }
    }

    public function updatedStatuses(): void
    {
        $this->cleanStatuses();
        $this->resetPage();
    }

    public function updatedSort(): void
    {
        $this->cleanSort();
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

    private function cleanSort(): void
    {
        $this->sort = ((is_string($this->sort) ? IssueSort::tryFrom($this->sort) : null) ?? IssueSort::Priority)->value;
    }

    /**
     * The page of issues. A page past the last is the last one instead.
     *
     * @return LengthAwarePaginator<int, Issue>
     */
    #[Computed]
    public function issues(): LengthAwarePaginator
    {
        $statuses = array_map(IssueStatus::from(...), $this->statuses);
        $sort = IssueSort::from($this->sort);
        $list = app(ListProjectIssues::class);
        $issues = $list->handle($this->project, $statuses, $sort);

        if ($issues->isEmpty() && $issues->currentPage() > 1) {
            $this->setPage($issues->lastPage());
            $issues = $list->handle($this->project, $statuses, $sort);
        }

        return $issues;
    }

    public function render(): View
    {
        return $this->view()->title($this->heading());
    }

    public function heading(): string
    {
        return __(':project issues', ['project' => $this->project->name]);
    }
};
?>

<div class="space-y-6">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <flux:heading size="xl" level="1">{{ $this->heading() }}</flux:heading>

        <div class="flex flex-wrap items-center gap-3">
            {{-- A menu, not a radio group: tabbing into one of those can choose its first option. --}}
            <flux:dropdown position="bottom" align="end">
                <flux:button icon:trailing="chevron-down">{{ __('Sort: :sort', ['sort' => IssueSort::from($sort)->label()]) }}</flux:button>

                <flux:menu>
                    <flux:menu.radio.group wire:model.live="sort">
                        @foreach (IssueSort::cases() as $option)
                            <flux:menu.radio value="{{ $option->value }}" wire:key="sort-{{ $option->value }}">{{ $option->label() }}</flux:menu.radio>
                        @endforeach
                    </flux:menu.radio.group>
                </flux:menu>
            </flux:dropdown>

            <flux:button :href="route('initiatives', ['project' => $project->key])" icon="flag" wire:navigate>{{ __('Initiatives') }}</flux:button>
            <flux:button :href="route('issues.create', ['project' => $project->key])" icon="plus" wire:navigate>{{ __('New issue') }}</flux:button>
        </div>
    </div>

    <div class="flex flex-wrap items-center gap-3">
        <flux:checkbox.group wire:model.live="statuses" variant="pills" aria-label="{{ __('Filter by status') }}">
            @foreach (IssueStatus::cases() as $status)
                <flux:checkbox value="{{ $status->value }}" label="{{ $status->label() }}" wire:key="status-{{ $status->value }}" />
            @endforeach
        </flux:checkbox.group>

        {{-- Always there and never disabled, so pressing it doesn't drop the focus. --}}
        <flux:button wire:click="clearStatuses" size="sm" variant="ghost">{{ __('Clear') }}</flux:button>
    </div>

    <div wire:loading.class="opacity-60" wire:target="statuses, clearStatuses, sort, gotoPage, nextPage, previousPage">
        @if ($this->issues->total() === 0)
            <flux:text>{{ $statuses === [] ? __('No open issues.') : __('No issues with these statuses.') }}</flux:text>
        @else
            <flux:table :paginate="$this->issues">
                <flux:table.columns>
                    <flux:table.column>{{ __('Issue') }}</flux:table.column>
                    <flux:table.column>{{ __('Title') }}</flux:table.column>
                    <flux:table.column>{{ __('Status') }}</flux:table.column>
                    <flux:table.column>{{ __('Priority') }}</flux:table.column>
                    <flux:table.column>{{ __('Labels') }}</flux:table.column>
                    <flux:table.column>{{ __('Initiative') }}</flux:table.column>
                    <flux:table.column>{{ __('Reporter') }}</flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($this->issues as $issue)
                        <flux:table.row :key="$issue->id">
                            <flux:table.cell class="tabular-nums">{{ $issue->identifier() }}</flux:table.cell>
                            <flux:table.cell variant="strong" class="min-w-64 whitespace-normal! wrap-anywhere">
                                <flux:link :href="route('issues.show', $issue->identifier())" variant="ghost" wire:navigate>{{ $issue->title }}</flux:link>
                            </flux:table.cell>
                            <flux:table.cell>{{ $issue->status->label() }}</flux:table.cell>
                            <flux:table.cell>{{ $issue->priority->label() }}</flux:table.cell>
                            <flux:table.cell class="min-w-36 whitespace-normal!">
                                <div class="flex flex-wrap gap-1">
                                    @foreach ($issue->labels as $label)
                                        <x-issue-label :label="$label" wire:key="issue-{{ $issue->id }}-label-{{ $label->id }}" />
                                    @endforeach
                                </div>
                            </flux:table.cell>
                            <flux:table.cell class="min-w-32 whitespace-normal! wrap-anywhere">
                                @if ($issue->initiative !== null)
                                    <flux:link :href="route('initiatives.show', $issue->initiative)" variant="ghost" wire:navigate>{{ $issue->initiative->name }}</flux:link>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell>{{ $issue->reporter->name }}</flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        @endif
    </div>
</div>
