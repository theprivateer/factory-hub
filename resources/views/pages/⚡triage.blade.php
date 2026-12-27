<?php

use App\Actions\Issues\FindIssues;
use App\Actions\Issues\ListTriageIssues;
use App\Actions\Issues\TriageIssue;
use App\Actions\Projects\ListProjectsWithTriageCounts;
use App\Enums\IssueStatus;
use App\Models\Issue;
use App\Models\Project;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * The issues in Triage: every project's, filtered if asked, or one project's on its own page.
 */
new class extends Component
{
    use WithPagination;

    /**
     * The project whose page this is, from the route; null across all projects.
     */
    #[Locked]
    public ?Project $project = null;

    /**
     * The key of the project to filter to, across all projects. A project's own page ignores it.
     */
    #[Url(as: 'project')]
    public string $projectKey = '';

    /**
     * The issue being marked as a duplicate, while the box is open.
     */
    #[Locked]
    public ?int $duplicateId = null;

    public string $search = '';

    public string $originalId = '';

    public function mount(): void
    {
        $this->projectKey = Project::normaliseKey($this->projectKey);
    }

    public function updatedProjectKey(): void
    {
        $this->resetPage();
    }

    /**
     * A choice that has dropped out of the results isn't kept.
     */
    public function updatedSearch(): void
    {
        if (! $this->matches->contains('id', (int) $this->originalId)) {
            $this->originalId = '';
        }
    }

    /**
     * Move an issue to a status straight from the list.
     */
    public function move(int $issueId, string $status, TriageIssue $triageIssue): void
    {
        $status = IssueStatus::tryFrom($status);

        if ($status === null) {
            return;
        }

        $this->triage($triageIssue, Issue::query()->findOrFail($issueId), $status);
    }

    public function startDuplicate(int $issueId): void
    {
        $this->duplicateId = Issue::query()->findOrFail($issueId)->id;
        $this->reset('search', 'originalId');
        $this->resetValidation();

        $this->modal('duplicate')->show();
    }

    public function markDuplicate(TriageIssue $triageIssue): void
    {
        $this->resetValidation();

        if ($this->duplicateId === null) {
            return;
        }

        // Only one of the results on screen: a choice made while a search was on its way can be hidden by its reply.
        $original = $this->matches->firstWhere('id', (int) $this->originalId);

        if ($original === null) {
            $this->originalId = '';
            $this->addError('originalId', __("Say which issue it's a duplicate of."));

            return;
        }

        $this->triage($triageIssue, Issue::query()->findOrFail($this->duplicateId), IssueStatus::Duplicate, $original);
    }

    /**
     * Move an issue out of triage as the person signed in. A refusal about its status is shown as a toast, since the
     * list was out of date; one about the link is left to show in the duplicate box.
     */
    private function triage(TriageIssue $triageIssue, Issue $issue, IssueStatus $status, ?Issue $original = null): void
    {
        try {
            $triageIssue->handle(auth()->user(), $issue, $status, $original);

            Flux::toast(
                variant: 'success',
                text: __(':issue moved to :status.', ['issue' => $issue->identifier(), 'status' => $status->label()]),
            );
        } catch (ValidationException $e) {
            if (! isset($e->errors()['status'])) {
                // The counts are refreshed whether or not it moved.
                $this->dispatch('triage-changed');

                throw $e;
            }

            Flux::toast(variant: 'warning', text: $e->errors()['status'][0]);
        }

        $this->dispatch('triage-changed');
        $this->closeDuplicate();
    }

    private function closeDuplicate(): void
    {
        if ($this->duplicateId === null) {
            return;
        }

        $this->reset('duplicateId', 'search', 'originalId');
        unset($this->duplicate, $this->matches);
        $this->modal('duplicate')->close();
    }

    /**
     * The projects to filter by.
     *
     * @return Collection<int, Project>
     */
    #[Computed]
    public function projects(): Collection
    {
        return app(ListProjectsWithTriageCounts::class)->handle();
    }

    /**
     * The page of issues. When moving one leaves this page past the last, it's the last one instead.
     *
     * @return LengthAwarePaginator<int, Issue>
     */
    #[Computed]
    public function issues(): LengthAwarePaginator
    {
        $project = $this->project ?? ($this->projectKey === '' ? null : $this->projects->firstWhere('key', $this->projectKey));
        $list = app(ListTriageIssues::class);
        $issues = $list->handle($project);

        if ($issues->isEmpty() && $issues->currentPage() > 1) {
            $this->setPage($issues->lastPage());
            $issues = $list->handle($project);
        }

        return $issues;
    }

    #[Computed]
    public function duplicate(): ?Issue
    {
        return $this->duplicateId === null ? null : Issue::query()->with('project')->find($this->duplicateId);
    }

    /**
     * The issues the search finds to pick an original from.
     *
     * @return Collection<int, Issue>
     */
    #[Computed]
    public function matches(): Collection
    {
        return app(FindIssues::class)->handle($this->search, except: $this->duplicate);
    }

    public function render(): View
    {
        return $this->view()->title($this->heading());
    }

    public function heading(): string
    {
        return $this->project === null ? __('Triage') : __(':project triage', ['project' => $this->project->name]);
    }
};
?>

<div class="space-y-6">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <flux:heading size="xl" level="1">{{ $this->heading() }}</flux:heading>

        @if ($project === null)
            <flux:select wire:model.live="projectKey" aria-label="{{ __('Filter by project') }}" class="max-w-60">
                <flux:select.option value="">{{ __('All projects') }}</flux:select.option>

                @foreach ($this->projects as $option)
                    <flux:select.option value="{{ $option->key }}" wire:key="project-{{ $option->id }}">{{ $option->name }}</flux:select.option>
                @endforeach
            </flux:select>
        @endif
    </div>

    @if ($this->issues->total() === 0)
        <flux:text>{{ __('Nothing in triage.') }}</flux:text>
    @else
        <div wire:loading.class="opacity-60" wire:target="move, markDuplicate, projectKey, gotoPage, nextPage, previousPage">
            <flux:table :paginate="$this->issues">
                <flux:table.columns>
                    <flux:table.column>{{ __('Issue') }}</flux:table.column>
                    <flux:table.column>{{ __('Title') }}</flux:table.column>
                    <flux:table.column>{{ __('Project') }}</flux:table.column>
                    <flux:table.column>{{ __('Reporter') }}</flux:table.column>
                    <flux:table.column>{{ __('Labels') }}</flux:table.column>
                    <flux:table.column>{{ __('Waiting') }}</flux:table.column>
                    <flux:table.column><span class="sr-only">{{ __('Actions') }}</span></flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($this->issues as $issue)
                        <flux:table.row :key="$issue->id">
                            <flux:table.cell class="tabular-nums">{{ $issue->identifier() }}</flux:table.cell>
                            <flux:table.cell variant="strong" class="min-w-64 whitespace-normal! wrap-anywhere">
                                <flux:link :href="route('issues.show', $issue->identifier())" variant="ghost" wire:navigate>{{ $issue->title }}</flux:link>
                            </flux:table.cell>
                            <flux:table.cell>{{ $issue->project->name }}</flux:table.cell>
                            <flux:table.cell>{{ $issue->reporter->name }}</flux:table.cell>
                            <flux:table.cell class="min-w-36 whitespace-normal!">
                                <div class="flex flex-wrap gap-1">
                                    @foreach ($issue->labels as $label)
                                        <x-issue-label :label="$label" wire:key="issue-{{ $issue->id }}-label-{{ $label->id }}" />
                                    @endforeach
                                </div>
                            </flux:table.cell>
                            <flux:table.cell>{{ $issue->created_at?->diffForHumans(syntax: \Carbon\CarbonInterface::DIFF_ABSOLUTE) }}</flux:table.cell>
                            <flux:table.cell align="end">
                                <flux:dropdown position="bottom" align="end">
                                    <flux:button size="sm" icon:trailing="chevron-down" aria-label="{{ __('Move :issue', ['issue' => $issue->identifier()]) }}">{{ __('Move') }}</flux:button>

                                    <flux:menu>
                                        @foreach ([IssueStatus::Backlog, IssueStatus::Todo, IssueStatus::Canceled] as $status)
                                            <flux:menu.item wire:click="move({{ $issue->id }}, '{{ $status->value }}')">{{ $status->label() }}</flux:menu.item>
                                        @endforeach

                                        <flux:menu.separator />

                                        <flux:menu.item wire:click="startDuplicate({{ $issue->id }})">{{ __('Duplicate…') }}</flux:menu.item>
                                    </flux:menu>
                                </flux:dropdown>
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        </div>
    @endif

    <flux:modal name="duplicate" class="w-full max-w-lg">
        <form wire:submit="markDuplicate" class="space-y-6">
            @if ($this->duplicate)
                <div class="space-y-2">
                    <flux:heading size="lg">{{ __('Mark :issue as a duplicate', ['issue' => $this->duplicate->identifier()]) }}</flux:heading>
                    <flux:text class="wrap-anywhere">{{ $this->duplicate->title }}</flux:text>
                </div>

                <flux:input
                    wire:model.live.debounce.300ms="search"
                    :label="__('Original issue')"
                    :placeholder="__('Search by id or title')"
                    icon="magnifying-glass"
                    autocomplete="off"
                />

                <div wire:loading.class="opacity-60" wire:target="search">
                    @if ($this->matches->isNotEmpty())
                        {{-- Keyed by the results, so new ones get a new group: Flux makes a radio reachable by Tab
                             only when its group starts, so one that lost that radio couldn't be tabbed into. A starting
                             group picks its first radio even with a later one chosen, and tabbing to the first would
                             choose it instead, so the chosen one takes that place, without taking the focus. --}}
                        <flux:radio.group
                            wire:key="matches-{{ implode('-', $this->matches->modelKeys()) }}"
                            wire:model="originalId"
                            x-init="$nextTick(() => $el.querySelector('[aria-checked=true]')?._focusable.focus(false))"
                            aria-label="{{ __('Matching issues') }}"
                        >
                            @foreach ($this->matches as $match)
                                <flux:radio
                                    wire:key="match-{{ $match->id }}"
                                    value="{{ $match->id }}"
                                    :label="$match->identifier().' '.$match->title"
                                    :description="$match->status->label()"
                                    class="wrap-anywhere"
                                />
                            @endforeach
                        </flux:radio.group>
                    @elseif (trim($search) !== '')
                        <flux:text>{{ __('No issues match.') }}</flux:text>
                    @endif
                </div>

                <flux:error name="originalId" />
                <flux:error name="link" />

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    {{-- Not a submit button: wire:submit disables those while it runs, which drops the focus out of
                         the box. Enter in the search field still submits the form. --}}
                    <flux:button wire:click="markDuplicate" variant="primary">{{ __('Mark as duplicate') }}</flux:button>
                </div>
            @endif
        </form>
    </flux:modal>
</div>
