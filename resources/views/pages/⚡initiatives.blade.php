<?php

use App\Actions\Initiatives\ListInitiatives;
use App\Enums\InitiativeStatus;
use App\Models\Initiative;
use App\Models\Project;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * The initiatives, by project, filtered by project and status. It only reads them.
 */
new class extends Component
{
    use WithPagination;

    /**
     * The key of the project to filter to; an empty one means them all. The URL and the browser can put anything here, so
     * it has no type and is cleaned before it's used.
     *
     * @var string
     */
    #[Url(as: 'project', except: '')]
    public $projectKey = '';

    /**
     * The values of the statuses whose pills are on, in the order they were chosen; none means every unfinished one.
     * They're cleaned as the project is.
     *
     * @var list<string>
     */
    #[Url(as: 'status', except: [])]
    public $statuses = [];

    public function mount(): void
    {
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
            $status = is_string($value) ? InitiativeStatus::tryFrom($value) : null;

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
     * The page of initiatives. A page past the last is the last one instead.
     *
     * @return LengthAwarePaginator<int, Initiative>
     */
    #[Computed]
    public function initiatives(): LengthAwarePaginator
    {
        $statuses = array_map(InitiativeStatus::from(...), $this->statuses);
        $project = $this->projects->firstWhere('key', $this->projectKey);
        $list = app(ListInitiatives::class);
        $initiatives = $list->handle($statuses, $project);

        if ($initiatives->isEmpty() && $initiatives->currentPage() > 1) {
            $this->setPage($initiatives->lastPage());
            $initiatives = $list->handle($statuses, $project);
        }

        return $initiatives;
    }

    public function render(): View
    {
        return $this->view()->title(__('Initiatives'));
    }
};
?>

<div class="space-y-6">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <flux:heading size="xl" level="1">{{ __('Initiatives') }}</flux:heading>

        <div class="flex flex-wrap items-center gap-3">
            <flux:select wire:model.live="projectKey" aria-label="{{ __('Filter by project') }}" class="w-60!">
                <flux:select.option value="">{{ __('All projects') }}</flux:select.option>

                @foreach ($this->projects as $option)
                    <flux:select.option value="{{ $option->key }}" wire:key="project-{{ $option->id }}">{{ $option->name }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:button :href="route('initiatives.create', array_filter(['project' => $projectKey]))" id="new-initiative" icon="plus" wire:navigate>{{ __('New initiative') }}</flux:button>
        </div>
    </div>

    <div class="flex flex-wrap items-center gap-3">
        <flux:checkbox.group wire:model.live="statuses" variant="pills" aria-label="{{ __('Filter by status') }}">
            @foreach (InitiativeStatus::cases() as $status)
                <flux:checkbox value="{{ $status->value }}" label="{{ $status->label() }}" wire:key="status-{{ $status->value }}" />
            @endforeach
        </flux:checkbox.group>

        {{-- Always there and never disabled, so pressing it doesn't drop the focus. --}}
        <flux:button wire:click="clearStatuses" size="sm" variant="ghost">{{ __('Clear') }}</flux:button>
    </div>

    <div wire:loading.class="opacity-60" wire:target="projectKey, statuses, clearStatuses, gotoPage, nextPage, previousPage">
        @if ($this->initiatives->total() === 0)
            <flux:text>{{ $statuses === [] ? __('No unfinished initiatives.') : __('No initiatives with these statuses.') }}</flux:text>
        @else
            <flux:table :paginate="$this->initiatives">
                <flux:table.columns>
                    <flux:table.column>{{ __('Initiative') }}</flux:table.column>
                    <flux:table.column>{{ __('Project') }}</flux:table.column>
                    <flux:table.column>{{ __('Status') }}</flux:table.column>
                    <flux:table.column>{{ __('Done') }}</flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($this->initiatives as $initiative)
                        <flux:table.row :key="$initiative->id">
                            <flux:table.cell variant="strong" class="min-w-64 whitespace-normal! wrap-anywhere">
                                <flux:link :href="route('initiatives.show', $initiative)" variant="ghost" wire:navigate>{{ $initiative->name }}</flux:link>

                                @if ($initiative->summary !== null)
                                    <flux:text class="mt-1">{{ $initiative->summary }}</flux:text>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell class="min-w-32 whitespace-normal! wrap-anywhere">{{ $initiative->project->name }}</flux:table.cell>
                            <flux:table.cell>{{ $initiative->status->label() }}</flux:table.cell>
                            <flux:table.cell><x-initiative-progress :$initiative /></flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        @endif
    </div>
</div>
