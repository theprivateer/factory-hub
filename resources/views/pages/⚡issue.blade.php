<?php

use App\Actions\Issues\ChangeIssueInitiative;
use App\Actions\Issues\ChangeIssuePriority;
use App\Actions\Issues\ChangeIssueReporter;
use App\Actions\Issues\ChangeIssueTitle;
use App\Actions\Issues\ChooseIssueLabel;
use App\Actions\Issues\FindIssues;
use App\Actions\Issues\ListIssueChanges;
use App\Actions\Issues\MoveIssue;
use App\Actions\Issues\RemoveIssueLabels;
use App\Contracts\Actor;
use App\Enums\IssueField;
use App\Enums\IssueLinkType;
use App\Enums\IssuePriority;
use App\Enums\IssueStatus;
use App\Models\DescriptionVersion;
use App\Models\Initiative;
use App\Models\Issue;
use App\Models\IssueChange;
use App\Models\IssueStatusChange;
use App\Models\Label;
use App\Models\User;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as BaseCollection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * One issue: everything about it, with its title and fields changed in place. Its comments, the box its description is
 * edited in and the description's history are components of their own.
 *
 * What the browser sends is untrusted. The methods take anything, and use only a value that's one of those the page
 * offers.
 */
new class extends Component
{
    /**
     * The properties the browser sets. They have no types and are cleaned before they're used.
     */
    private const array TEXTS = ['title', 'search', 'originalId'];

    #[Locked]
    public Issue $issue;

    #[Locked]
    public bool $editingTitle = false;

    #[Locked]
    public bool $editingDescription = false;

    #[Locked]
    public bool $showingChanges = false;

    /**
     * The status the page showed when the duplicate box was opened, while it's open.
     */
    #[Locked]
    public ?string $duplicateFrom = null;

    /**
     * The title being written.
     *
     * @var string
     */
    public $title = '';

    /**
     * What to look for in the duplicate box.
     *
     * @var string
     */
    public $search = '';

    /**
     * The id of the original chosen in the duplicate box.
     *
     * @var string
     */
    public $originalId = '';

    public function mount(string $identifier): void
    {
        $this->issue = Issue::findByIdentifier($identifier) ?? abort(404);
    }

    /**
     * Livewire fails on a key below a string, so one is given an array to land in, which is then cleaned away.
     */
    public function updating(string $path): void
    {
        [$property, $key] = [...explode('.', $path, 2), null];

        if ($key !== null && in_array($property, self::TEXTS, true)) {
            $this->{$property} = [];
        }
    }

    /**
     * Every update has been applied by the time the first of these runs.
     */
    public function updated(): void
    {
        foreach (self::TEXTS as $property) {
            $this->{$property} = is_string($this->{$property}) ? $this->{$property} : '';
        }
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

    public function editTitle(): void
    {
        $this->title = $this->issue->title;
        $this->editingTitle = true;
        $this->resetValidation();
        $this->focus('issue-title');
    }

    public function cancelTitle(): void
    {
        $this->closeTitle();
    }

    /**
     * A refused title stays in the field, with the reason.
     */
    public function saveTitle(): void
    {
        if (! $this->editingTitle) {
            return;
        }

        $old = $this->issue->title;

        app(ChangeIssueTitle::class)->handle($this->actor(), $this->issue, $this->title);

        if ($this->issue->title !== $old) {
            Flux::toast(variant: 'success', text: __('Title changed.'));
        }

        // The tab's title is outside what Livewire updates. It's passed as data, so it's never run as script or HTML.
        $this->js('(title) => { document.title = title }', $this->pageTitle().' - '.config('app.name', 'Hub'));

        $this->closeTitle();
    }

    /**
     * The page's title. The layout adds the app's name after it.
     */
    private function pageTitle(): string
    {
        return $this->issue->identifier().' '.$this->issue->title;
    }

    private function closeTitle(): void
    {
        $this->reset('editingTitle', 'title');
        $this->resetValidation();
        $this->focus('edit-title');
    }

    public function editDescription(): void
    {
        $this->editingDescription = true;
        $this->focus('description-text');
    }

    /**
     * The editor has saved the description or given up on it, so it goes and the page shows the text as it is now.
     */
    #[On('description-closed')]
    public function closeDescription(): void
    {
        $this->editingDescription = false;
        $this->focus('edit-description');
    }

    /**
     * Move the issue from the status the page shows to another. Duplicate needs the original, so it opens the box.
     */
    public function move(mixed $from = null, mixed $to = null): void
    {
        $from = is_string($from) ? IssueStatus::tryFrom($from) : null;
        $to = is_string($to) ? IssueStatus::tryFrom($to) : null;

        if ($from === null || $to === null) {
            return;
        }

        if ($to === IssueStatus::Duplicate && $from !== $to) {
            $this->duplicateFrom = $from->value;
            $this->reset('search', 'originalId');
            $this->resetValidation();
            $this->modal('duplicate')->show();

            return;
        }

        $this->moveIssue($from, $to);
    }

    public function markDuplicate(): void
    {
        $this->resetValidation();

        if ($this->duplicateFrom === null) {
            return;
        }

        // Only one of the results on screen: a choice made while a search was on its way can be hidden by its reply.
        $original = $this->matches->firstWhere('id', (int) $this->originalId);

        if ($original === null) {
            $this->originalId = '';
            $this->addError('originalId', __("Say which issue it's a duplicate of."));

            return;
        }

        $this->moveIssue(IssueStatus::from($this->duplicateFrom), IssueStatus::Duplicate, $original);
    }

    /**
     * A refusal about the status is shown as a toast, since the page was out of date; one about the link is left to show
     * in the duplicate box. The sidebar's counts are refreshed whether or not it moved.
     */
    private function moveIssue(IssueStatus $from, IssueStatus $to, ?Issue $original = null): void
    {
        $this->dispatch('triage-changed');

        try {
            app(MoveIssue::class)->handle($this->actor(), $this->issue, $from, $to, $original);

            if ($from !== $to) {
                Flux::toast(variant: 'success', text: $from === IssueStatus::Duplicate
                    ? __(':issue moved to :status, and is no longer linked as a duplicate.', ['issue' => $this->issue->identifier(), 'status' => $to->label()])
                    : __(':issue moved to :status.', ['issue' => $this->issue->identifier(), 'status' => $to->label()]));
            }
        } catch (ValidationException $e) {
            if (! isset($e->errors()['status'])) {
                throw $e;
            }

            $this->issue->refresh();
            Flux::toast(variant: 'warning', text: $e->errors()['status'][0]);
        }

        if ($this->duplicateFrom !== null) {
            $this->reset('duplicateFrom', 'search', 'originalId');
            unset($this->matches);
            $this->modal('duplicate')->close();
        }
    }

    public function setPriority(mixed $priority = null): void
    {
        $priority = is_int($priority) ? IssuePriority::tryFrom($priority) : null;

        if ($priority === null || $priority === $this->issue->priority) {
            return;
        }

        app(ChangeIssuePriority::class)->handle($this->actor(), $this->issue, $priority);

        Flux::toast(variant: 'success', text: __('Priority changed to :priority.', ['priority' => $priority->label()]));
    }

    public function setReporter(mixed $userId = null): void
    {
        $reporter = $this->people->first(fn (User $person): bool => $person->id === $userId);

        if ($reporter === null || $reporter->id === $this->issue->reporter_id) {
            return;
        }

        app(ChangeIssueReporter::class)->handle($this->actor(), $this->issue, $reporter);

        Flux::toast(variant: 'success', text: __('Reporter changed to :person.', ['person' => $reporter->name]));
    }

    public function setInitiative(mixed $initiativeId = null): void
    {
        $initiative = $this->initiatives->first(fn (Initiative $initiative): bool => $initiative->id === $initiativeId);

        if ($initiative === null || $initiative->id === $this->issue->initiative_id) {
            return;
        }

        app(ChangeIssueInitiative::class)->handle($this->actor(), $this->issue, $initiative);

        Flux::toast(variant: 'success', text: __('Moved to the initiative :initiative.', ['initiative' => $initiative->name]));
    }

    public function clearInitiative(): void
    {
        if ($this->issue->initiative_id === null) {
            return;
        }

        app(ChangeIssueInitiative::class)->handle($this->actor(), $this->issue, null);

        Flux::toast(variant: 'success', text: __('Taken out of its initiative.'));
    }

    /**
     * Adding and removing are two methods, not one that does whichever is needed, so pressing twice does it once.
     */
    public function addLabel(mixed $labelId = null): void
    {
        $label = $this->offeredLabel($labelId);

        if ($label === null || $this->issue->labels->contains($label)) {
            return;
        }

        try {
            app(ChooseIssueLabel::class)->handle($this->actor(), $this->issue, $label);

            Flux::toast(variant: 'success', text: __('Label :label added.', ['label' => $label->name]));
        } catch (ValidationException $e) {
            $this->issue->refresh();
            Flux::toast(variant: 'warning', text: $e->errors()['labels'][0]);
        }

        unset($this->labels);
    }

    public function removeLabel(mixed $labelId = null): void
    {
        $label = $this->offeredLabel($labelId);

        if ($label === null || ! $this->issue->labels->contains($label)) {
            return;
        }

        app(RemoveIssueLabels::class)->handle($this->actor(), $this->issue, new Collection([$label]));

        Flux::toast(variant: 'success', text: __('Label :label removed.', ['label' => $label->name]));

        unset($this->labels);
    }

    private function offeredLabel(mixed $labelId): ?Label
    {
        return $this->labels->first(fn (Label $label): bool => $label->id === $labelId);
    }

    public function toggleChanges(): void
    {
        $this->showingChanges = ! $this->showingChanges;
    }

    private function actor(): Actor
    {
        return auth()->user();
    }

    /**
     * Put the focus on an element once the page has been updated.
     */
    private function focus(string $id): void
    {
        $this->js("document.getElementById('{$id}')?.focus()");
    }

    /**
     * @return Collection<int, User>
     */
    #[Computed]
    public function people(): Collection
    {
        return User::query()->orderBy('name')->orderBy('id')->get();
    }

    /**
     * The initiatives in the issue's project.
     *
     * @return Collection<int, Initiative>
     */
    #[Computed]
    public function initiatives(): Collection
    {
        return Initiative::query()->where('project_id', $this->issue->project_id)->orderBy('name')->orderBy('id')->get();
    }

    /**
     * The labels to choose from: those that can still be added, and any retired one the issue already has.
     *
     * @return Collection<int, Label>
     */
    #[Computed]
    public function labels(): Collection
    {
        return Label::query()
            ->where(fn (Builder $query) => $query->whereNull('retired_at')->orWhereKey($this->issue->labels->modelKeys()))
            ->with('group')
            ->orderBy('name')
            ->get();
    }

    /**
     * The same labels in their groups, by name, with those in none last.
     *
     * @return BaseCollection<int, Collection<int, Label>>
     */
    protected function labelGroups(): BaseCollection
    {
        return $this->labels
            ->groupBy(fn (Label $label): int => $label->label_group_id ?? 0)
            ->sortBy(fn (Collection $labels): array => [$labels->first()->group === null, $labels->first()->group?->name])
            ->toBase();
    }

    /**
     * The issues the search finds to pick an original from.
     *
     * @return Collection<int, Issue>
     */
    #[Computed]
    public function matches(): Collection
    {
        return app(FindIssues::class)->handle($this->search, except: $this->issue);
    }

    /**
     * What happened in a change, after the name of whoever made it.
     */
    protected function describe(IssueStatusChange|IssueChange|DescriptionVersion $change): string
    {
        if ($change instanceof DescriptionVersion) {
            return __('edited the description (version :version)', ['version' => $change->version]);
        }

        if ($change instanceof IssueStatusChange) {
            return $change->from_status === null
                ? __('created it in :status', ['status' => $change->to_status->label()])
                : __('moved it from :old to :new', ['old' => $change->from_status->label(), 'new' => $change->to_status->label()]);
        }

        $values = [
            'field' => Str::lower($change->field->label()),
            'old' => $change->old_value ?? __('none'),
            'new' => $change->new_value ?? __('none'),
        ];

        return match (true) {
            $change->field !== IssueField::Label => __('changed the :field from “:old” to “:new”', $values),
            $change->old_value === null => __('added the label “:new”', $values),
            default => __('removed the label “:old”', $values),
        };
    }

    /**
     * Everything shown is loaded here, afresh after a change, so the queries don't grow with links or sub-issues.
     */
    public function render(): View
    {
        $this->issue->load([
            'project',
            'reporter',
            'initiative',
            'labels' => fn ($query) => $query->orderBy('name'),
            'parent.project',
            'children' => fn ($query) => $query->orderBy('id'),
            'children.project',
            'outgoingLinks.relatedIssue.project',
            'incomingLinks.issue.project',
        ]);

        return $this->view()->title($this->pageTitle());
    }
};
?>

<div class="grid gap-x-8 gap-y-10 xl:grid-cols-[minmax(0,48rem)_16rem]">
    <div class="min-w-0 space-y-8">
        <div class="space-y-1">
            <flux:text class="tabular-nums">{{ $issue->identifier() }}</flux:text>

            @if ($editingTitle)
                <form wire:key="title-form" wire:submit="saveTitle" wire:keydown.escape="cancelTitle" class="space-y-3">
                    <flux:input wire:model="title" id="issue-title" aria-label="{{ __('Title') }}" autocomplete="off" />
                    <flux:error name="title" />

                    <div class="flex gap-2">
                        {{-- Not a submit button: wire:submit disables those while it runs, which drops the focus. Enter in
                             the field still saves. --}}
                        <flux:button wire:click="saveTitle" size="sm" variant="primary">{{ __('Save') }}</flux:button>
                        <flux:button wire:click="cancelTitle" size="sm" variant="ghost">{{ __('Cancel') }}</flux:button>
                    </div>
                </form>
            @else
                <div wire:key="title" class="flex items-start gap-2">
                    <flux:heading size="xl" level="1" class="min-w-0 wrap-anywhere">{{ $issue->title }}</flux:heading>
                    <flux:button wire:click="editTitle" id="edit-title" size="sm" variant="ghost" icon="pencil-square" aria-label="{{ __('Edit title') }}" class="shrink-0" />
                </div>
            @endif
        </div>

        @if ($editingDescription)
            <livewire:description-editor :issue="$issue" key="description-editor" />
        @else
            <div wire:key="description" class="space-y-2">
                <flux:button wire:click="editDescription" id="edit-description" size="sm" variant="ghost" inset="left" icon="pencil-square">
                    {{ $issue->description === null ? __('Add a description') : __('Edit description') }}
                </flux:button>

                @if ($issue->description === null)
                    <flux:text>{{ __('No description.') }}</flux:text>
                @else
                    {{-- Left alone by updates, which would close a section someone has opened, until the text itself changes. --}}
                    <div wire:ignore wire:key="description-{{ md5($issue->description) }}">
                        <x-markdown :content="$issue->description" />
                    </div>
                @endif
            </div>
        @endif

        @if ($issue->parent !== null)
            <x-issue-list wire:key="parent" :heading="__('Parent')" :issues="[$issue->parent]" />
        @endif

        @if ($issue->children->isNotEmpty())
            <x-issue-list wire:key="sub-issues" :heading="__('Sub-issues')" :issues="$issue->children" />
        @endif

        @foreach (IssueLinkType::cases() as $type)
            @if (($linked = $issue->issuesLinkedAs($type))->isNotEmpty())
                <x-issue-list wire:key="links-{{ $type->value }}" :heading="$type->label()" :issues="$linked" />
            @endif
        @endforeach

        {{-- GitHub's pull requests, with their state, go here once they're kept. --}}

        <livewire:issue-comments :issue="$issue" key="comments" />

        <livewire:description-history :issue="$issue" key="description-history" />

        <section class="space-y-3">
            <flux:heading level="2" size="lg">
                <flux:button
                    wire:click="toggleChanges"
                    id="toggle-changes"
                    size="sm"
                    variant="ghost"
                    inset="left"
                    :icon="$showingChanges ? 'chevron-down' : 'chevron-right'"
                    aria-expanded="{{ $showingChanges ? 'true' : 'false' }}"
                >{{ __('Changes') }}</flux:button>
            </flux:heading>

            @if ($showingChanges)
                @php(['changes' => $changes, 'hasMore' => $hasMore] = app(ListIssueChanges::class)->handle($issue))

                @if ($changes->isEmpty())
                    <flux:text>{{ __('No changes yet.') }}</flux:text>
                @else
                    <ul class="space-y-2 text-sm text-zinc-600 dark:text-zinc-300">
                        @foreach ($changes as $change)
                            <li wire:key="{{ class_basename($change) }}-{{ $change->id }}" class="wrap-anywhere">
                                <x-actor-name :actor="$change->actor" />
                                {{ $this->describe($change) }}
                                <span aria-hidden="true">·</span>
                                <x-time-ago :time="$change->created_at" class="text-zinc-500 dark:text-zinc-400" />
                            </li>
                        @endforeach
                    </ul>

                    @if ($hasMore)
                        <flux:text>{{ __('Only the newest :count changes are shown.', ['count' => ListIssueChanges::LIMIT]) }}</flux:text>
                    @endif
                @endif
            @endif
        </section>
    </div>

    <aside
        class="min-w-0 space-y-5"
        aria-label="{{ __('Details') }}"
        wire:loading.class="opacity-60"
        wire:target="move, markDuplicate, setPriority, setReporter, setInitiative, clearInitiative, addLabel, removeLabel"
    >
        <div class="space-y-1">
            <flux:text>{{ __('Status') }}</flux:text>
            <x-field-menu :name="__('Status')" :value="$issue->status->label()">
                @foreach (IssueStatus::cases() as $status)
                    <x-menu-choice
                        wire:key="status-{{ $status->value }}"
                        wire:click="move('{{ $issue->status->value }}', '{{ $status->value }}')"
                        :chosen="$status === $issue->status"
                    >{{ $status === IssueStatus::Duplicate && $status !== $issue->status ? __('Duplicate…') : $status->label() }}</x-menu-choice>
                @endforeach
            </x-field-menu>
        </div>

        <div class="space-y-1">
            <flux:text>{{ __('Priority') }}</flux:text>
            <x-field-menu :name="__('Priority')" :value="$issue->priority->label()">
                @foreach (IssuePriority::cases() as $priority)
                    <x-menu-choice
                        wire:key="priority-{{ $priority->value }}"
                        wire:click="setPriority({{ $priority->value }})"
                        :chosen="$priority === $issue->priority"
                    >{{ $priority->label() }}</x-menu-choice>
                @endforeach
            </x-field-menu>
        </div>

        <div class="space-y-1">
            <flux:text>{{ __('Reporter') }}</flux:text>
            <x-field-menu :name="__('Reporter')" :value="$issue->reporter->name">
                @foreach ($this->people as $person)
                    <x-menu-choice
                        wire:key="person-{{ $person->id }}"
                        wire:click="setReporter({{ $person->id }})"
                        :chosen="$person->id === $issue->reporter_id"
                    >{{ $person->name }}</x-menu-choice>
                @endforeach
            </x-field-menu>
        </div>

        @php($worker = $issue->lastMovedToInProgressBy())

        <div class="space-y-1 text-sm">
            <flux:text>
                {{ $worker === null || in_array($issue->status, [IssueStatus::InProgress, IssueStatus::InReview], true) ? __('Working on it') : __('Last worked on by') }}
            </flux:text>

            @if ($worker === null)
                <p class="text-zinc-800 dark:text-white">{{ __('Nobody yet') }}</p>
            @else
                <x-actor-name :actor="$worker" />
            @endif
        </div>

        <div class="space-y-1">
            <flux:text>{{ __('Initiative') }}</flux:text>
            <x-field-menu :name="__('Initiative')" :value="$issue->initiative->name ?? __('No initiative')">
                <x-menu-choice wire:key="no-initiative" wire:click="clearInitiative" :chosen="$issue->initiative === null">{{ __('No initiative') }}</x-menu-choice>

                @foreach ($this->initiatives as $initiative)
                    <x-menu-choice
                        wire:key="initiative-{{ $initiative->id }}"
                        wire:click="setInitiative({{ $initiative->id }})"
                        :chosen="$initiative->id === $issue->initiative_id"
                    >{{ $initiative->name }}</x-menu-choice>
                @endforeach
            </x-field-menu>
        </div>

        <div class="space-y-2">
            <flux:text>{{ __('Labels') }}</flux:text>

            @if ($issue->labels->isNotEmpty())
                <div class="flex flex-wrap gap-1">
                    @foreach ($issue->labels as $label)
                        <x-issue-label :label="$label" wire:key="label-{{ $label->id }}" class="whitespace-normal! wrap-anywhere" />
                    @endforeach
                </div>
            @endif

            <x-field-menu
                :name="__('Labels')"
                :value="$issue->labels->isEmpty() ? __('No labels') : trans_choice(':count label|:count labels', $issue->labels->count())"
                keep-open
            >
                @foreach ($this->labelGroups() as $labels)
                    <flux:menu.group wire:key="label-group-{{ $labels->first()->label_group_id ?? 'none' }}" :heading="$labels->first()->group->name ?? __('Other')">
                        @foreach ($labels as $label)
                            <x-menu-choice
                                wire:key="choose-label-{{ $label->id }}"
                                wire:click="{{ $issue->labels->contains($label) ? 'removeLabel' : 'addLabel' }}({{ $label->id }})"
                                :chosen="$issue->labels->contains($label)"
                            >{{ $label->isRetired() ? __(':label (retired)', ['label' => $label->name]) : $label->name }}</x-menu-choice>
                        @endforeach
                    </flux:menu.group>
                @endforeach
            </x-field-menu>
        </div>

        <div class="space-y-1">
            <flux:text>{{ __('Branch name') }}</flux:text>
            <x-copy-button :text="$issue->branchName()" :label="__('Copy branch name')" />
        </div>
    </aside>

    <flux:modal name="duplicate" class="w-full max-w-lg">
        <form wire:submit="markDuplicate" class="space-y-6">
            @if ($duplicateFrom !== null)
                <x-duplicate-fields :issue="$issue" :matches="$this->matches" :search="$search" autofocus />
            @endif
        </form>
    </flux:modal>
</div>
