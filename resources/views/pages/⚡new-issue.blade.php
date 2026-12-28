<?php

use App\Actions\Issues\CreateIssue;
use App\Actions\Issues\FindIssues;
use App\Actions\Labels\ListLabelsToChoose;
use App\Enums\IssuePriority;
use App\Enums\IssueStatus;
use App\Models\Initiative;
use App\Models\Issue;
use App\Models\Label;
use App\Models\Project;
use App\Models\User;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as BaseCollection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The form an issue is made with by hand. Nothing is saved until "Create issue" is pressed, and then only by CreateIssue,
 * so the rules are the same as for a program's issues.
 *
 * Each page has a creation key, so pressing again after an answer was lost finds the issue already made instead of making
 * another.
 *
 * What the browser sends is untrusted. The address can fill in only the project and the parent. The methods take
 * anything, and use only a value that's one of those the page offers.
 */
new class extends Component
{
    /**
     * The properties the browser sets. They have no types and are cleaned before they're used.
     */
    private const array TEXTS = ['title', 'text', 'search', 'originalId'];

    /**
     * The element that takes the focus when a field is refused, in the order they're on the page.
     */
    private const array FIELDS = [
        'project' => 'issue-project',
        'title' => 'issue-title',
        'description' => 'issue-description',
        'status' => 'issue-status',
        'reporter' => 'issue-reporter',
        'initiative' => 'issue-initiative',
        'labels' => 'issue-labels',
        'parent' => 'set-parent',
    ];

    #[Locked]
    public string $creationKey = '';

    #[Locked]
    public ?int $projectId = null;

    #[Locked]
    public IssueStatus $status = IssueStatus::Triage;

    #[Locked]
    public IssuePriority $priority = IssuePriority::None;

    #[Locked]
    public ?int $reporterId = null;

    #[Locked]
    public ?int $initiativeId = null;

    /**
     * Why the initiative was taken off, until another is chosen.
     */
    #[Locked]
    public ?string $initiativeNote = null;

    /**
     * @var list<int>
     */
    #[Locked]
    public array $labelIds = [];

    #[Locked]
    public ?int $parentId = null;

    /**
     * Whether the box the parent is chosen in has been opened. One closed with Escape or Cancel counts.
     */
    #[Locked]
    public bool $choosingParent = false;

    #[Locked]
    public bool $previewing = false;

    /**
     * Whether it's done with what was typed, which x-markdown-editor then stops guarding.
     */
    #[Locked]
    public bool $closed = false;

    /**
     * The id, such as HUB-14, of the issue this page made. The form has then gone.
     */
    #[Locked]
    public ?string $created = null;

    /**
     * The id of the issue an earlier press made, when what's on the form now differs from it.
     */
    #[Locked]
    public ?string $alreadyMade = null;

    /**
     * Where Cancel goes: the page this one was opened from, going by the address.
     */
    #[Locked]
    public string $cancelUrl = '';

    /**
     * @var string
     */
    public $title = '';

    /**
     * The description being written. What isn't text is made null, which is never saved.
     *
     * @var string|null
     */
    public $text = '';

    /**
     * What to look for in the parent box.
     *
     * @var string
     */
    public $search = '';

    /**
     * The id of the issue chosen in the parent box.
     *
     * @var string
     */
    public $originalId = '';

    public function mount(): void
    {
        $key = Project::normaliseKey($this->fromAddress('project'));
        // Postgres refuses text that isn't UTF-8, so only what could be a key is looked for.
        $project = preg_match(Project::KEY_PATTERN, $key) === 1 ? $this->projects->firstWhere('key', $key) : null;
        $parent = Issue::findByIdentifier($this->fromAddress('parent'));

        $this->creationKey = (string) Str::uuid();
        $this->reporterId = auth()->user()->id;
        $this->parentId = $parent?->id;
        $this->projectId = $project->id
            ?? $parent->project_id
            ?? ($this->projects->count() === 1 ? $this->projects->first()->id : null);
        $this->cancelUrl = match (true) {
            $parent !== null => route('issues.show', $parent->identifier()),
            $project !== null => route('projects.show', $project),
            default => route('triage'),
        };
    }

    private function fromAddress(string $name): string
    {
        $value = request()->query($name);

        return is_string($value) ? $value : '';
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
            if (! is_string($this->{$property})) {
                $this->{$property} = $property === 'text' ? null : '';
            }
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

    public function write(): void
    {
        $this->previewing = false;
    }

    public function preview(): void
    {
        $this->previewing = true;
    }

    /**
     * Everything chosen is kept, except an initiative that's in another project.
     */
    public function setProject(mixed $projectId = null): void
    {
        $project = $this->projects->first(fn (Project $project): bool => $project->id === $projectId);

        if ($project === null || $project->id === $this->projectId) {
            return;
        }

        $old = $this->initiatives->firstWhere('id', $this->initiativeId);
        $from = $this->project;

        $this->projectId = $project->id;
        $this->initiativeId = null;
        $this->initiativeNote = $old === null ? $this->initiativeNote : __(':initiative is in :project, so it was taken off.', [
            'initiative' => $old->name,
            'project' => $from?->name,
        ]);
        $this->resetValidation(['project', 'initiative']);
        unset($this->project, $this->initiatives);
    }

    /**
     * Duplicate isn't offered, because it needs an original.
     */
    public function setStatus(mixed $status = null): void
    {
        $status = is_string($status) ? IssueStatus::tryFrom($status) : null;

        if ($status !== null && $status !== IssueStatus::Duplicate) {
            $this->status = $status;
            $this->resetValidation('status');
        }
    }

    public function setPriority(mixed $priority = null): void
    {
        $this->priority = (is_int($priority) ? IssuePriority::tryFrom($priority) : null) ?? $this->priority;
    }

    public function setReporter(mixed $userId = null): void
    {
        $reporter = $this->people->first(fn (User $person): bool => $person->id === $userId);

        if ($reporter !== null) {
            $this->reporterId = $reporter->id;
            $this->resetValidation('reporter');
        }
    }

    public function setInitiative(mixed $initiativeId = null): void
    {
        $initiative = $this->initiatives->first(fn (Initiative $initiative): bool => $initiative->id === $initiativeId);

        if ($initiative !== null) {
            $this->initiativeId = $initiative->id;
            $this->initiativeNote = null;
            $this->resetValidation('initiative');
        }
    }

    public function clearInitiative(): void
    {
        $this->reset('initiativeId', 'initiativeNote');
        $this->resetValidation('initiative');
    }

    /**
     * Add a label, taking off any other from the same pick-one group, as ChooseIssueLabel does for an issue there already.
     */
    public function addLabel(mixed $labelId = null): void
    {
        $label = $this->labelGroups->collapse()->first(fn (Label $label): bool => $label->id === $labelId);

        if ($label === null || in_array($label->id, $this->labelIds, true)) {
            return;
        }

        $kept = $this->chosenLabels()->reject(
            fn (Label $other): bool => $label->group?->isPickOne() === true && $other->label_group_id === $label->label_group_id,
        );

        $this->labelIds = array_values([...$kept->modelKeys(), $label->id]);
        $this->resetValidation('labels');
        unset($this->labelGroups);
    }

    public function removeLabel(mixed $labelId = null): void
    {
        $this->labelIds = array_values(array_filter($this->labelIds, fn (int $id): bool => $id !== $labelId));
        $this->resetValidation('labels');
        unset($this->labelGroups);
    }

    /**
     * Open the box with nothing in it. Its content arrives before it opens, so `autofocus` says where the focus starts.
     */
    public function openParent(): void
    {
        $this->emptyParentBox();
        $this->choosingParent = true;
        $this->modal('parent')->show();
    }

    /**
     * Use the parent chosen in the box. It's only one of the results on screen: a choice made while a search was on its way
     * can be hidden by its reply. The browser puts the focus back where it was before the box opened.
     */
    public function setParent(): void
    {
        if (! $this->choosingParent) {
            return;
        }

        $parent = $this->matches->firstWhere('id', (int) $this->originalId);

        if ($parent === null) {
            $this->originalId = '';
            $this->resetValidation('originalId');
            $this->addError('originalId', __('Say which issue is the parent.'));

            return;
        }

        $this->parentId = $parent->id;
        unset($this->parent);
        $this->resetValidation('parent');
        $this->modal('parent')->close();
        $this->emptyParentBox();
    }

    public function removeParent(): void
    {
        $this->parentId = null;
        unset($this->parent);
        $this->resetValidation('parent');
        $this->focus('set-parent'); // The button pressed goes with the parent.
    }

    private function emptyParentBox(): void
    {
        $this->reset('choosingParent', 'search', 'originalId');
        $this->resetValidation('originalId');
        unset($this->matches);
    }

    /**
     * Make the issue as the person signed in, then go to it. The second press of a double click finds the page done.
     */
    public function create(): void
    {
        if ($this->closed || $this->text === null) {
            return;
        }

        $this->resetValidation();
        $this->alreadyMade = null;

        $project = $this->project;
        $reporter = $this->people->firstWhere('id', $this->reporterId);

        if ($project === null || $reporter === null || ($this->parentId !== null && $this->parent === null)) {
            $this->refuse(array_filter([
                'project' => $project === null ? __('Choose a project.') : null,
                'reporter' => $reporter === null ? __('Choose a reporter.') : null,
                'parent' => $this->parentId !== null && $this->parent === null ? __("The parent issue doesn't exist.") : null,
            ]));

            return;
        }

        try {
            $issue = app(CreateIssue::class)->handle(
                actor: auth()->user(),
                project: $project,
                reporter: $reporter,
                title: $this->title,
                description: $this->text,
                status: $this->status,
                priority: $this->priority,
                initiative: $this->initiativeId === null ? null : Initiative::query()->find($this->initiativeId), // One moved to another project is refused.
                parent: $this->parent,
                labels: $this->chosenLabels(),
                creationKey: $this->creationKey,
            );
        } catch (ValidationException $e) {
            $this->refuse($e->errors());

            return;
        }

        if (! $issue->wasRecentlyCreated && ! $this->matchesForm($issue)) {
            $this->alreadyMade = $issue->identifier();
            $this->focus('already-made');

            return;
        }

        $this->finish($issue);
    }

    /**
     * Show the reasons by their fields, with the focus on the first. Everything on the form stays.
     *
     * @param  array<string, string|list<string>>  $errors
     */
    private function refuse(array $errors): void
    {
        $this->setErrorBag($errors);

        $first = array_key_first(array_intersect_key(self::FIELDS, $errors));

        if ($first === 'description') {
            $this->previewing = false;
        }

        if ($first !== null) {
            $this->focus(self::FIELDS[$first]);
        }
    }

    /**
     * Whether an issue made by an earlier press has everything that's on the form now.
     */
    private function matchesForm(Issue $issue): bool
    {
        $form = [
            'project_id' => $this->projectId,
            'title' => Issue::normaliseTitle($this->title),
            'description' => Issue::normaliseDescription($this->text),
            'status' => $this->status,
            'priority' => $this->priority,
            'reporter_id' => $this->reporterId,
            'initiative_id' => $this->initiativeId,
            'parent_id' => $this->parentId,
        ];

        return $issue->only(array_keys($form)) === $form
            && $issue->labels->pluck('id')->sort()->values()->all() === collect($this->labelIds)->sort()->values()->all();
    }

    /**
     * Put a message in the form's place, then go to the issue. The message is what Back shows, and what's left if the issue
     * can't be loaded.
     *
     * Livewire keeps an answer's scripts and events on the page and runs them again when Back brings it from its cache,
     * which would go straight to the issue again. So they're taken off first.
     */
    private function finish(Issue $issue): void
    {
        $this->created = $issue->identifier();
        $this->closed = true;

        Flux::toast(variant: 'success', text: __(':issue created.', ['issue' => $this->created]));
        $this->focus('issue-created');
        $this->js("(url) => { \$el.setAttribute('wire:effects', '{}'); Livewire.navigate(url) }", route('issues.show', $this->created));
    }

    /**
     * Put the focus on an element once the page has been updated.
     */
    private function focus(string $id): void
    {
        $this->js("document.getElementById('{$id}')?.focus()");
    }

    /**
     * @return Collection<int, Project>
     */
    #[Computed]
    public function projects(): Collection
    {
        return Project::query()->orderBy('name')->orderBy('id')->get();
    }

    #[Computed]
    public function project(): ?Project
    {
        return $this->projects->firstWhere('id', $this->projectId);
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
     * The initiatives in the project chosen.
     *
     * @return Collection<int, Initiative>
     */
    #[Computed]
    public function initiatives(): Collection
    {
        return $this->projectId === null
            ? new Collection
            : Initiative::query()->where('project_id', $this->projectId)->orderBy('name')->orderBy('id')->get();
    }

    /**
     * The labels to choose from, in their groups.
     *
     * @return BaseCollection<int, Collection<int, Label>>
     */
    #[Computed]
    public function labelGroups(): BaseCollection
    {
        return app(ListLabelsToChoose::class)->handle($this->labelIds);
    }

    /**
     * @return Collection<int, Label>
     */
    protected function chosenLabels(): Collection
    {
        return new Collection($this->labelGroups->collapse()->whereIn('id', $this->labelIds)->sortBy('name')->values()->all());
    }

    #[Computed]
    public function parent(): ?Issue
    {
        return $this->parentId === null ? null : Issue::query()->with('project')->find($this->parentId);
    }

    /**
     * The issues the search finds to pick the parent from.
     *
     * @return Collection<int, Issue>
     */
    #[Computed]
    public function matches(): Collection
    {
        return app(FindIssues::class)->handle($this->search);
    }

    /**
     * Whether the server has anything typed, for when Back brings the form again.
     */
    protected function hasText(): bool
    {
        return Issue::normaliseTitle($this->title) !== '' || Issue::normaliseDescription($this->text) !== null;
    }

    public function render(): View
    {
        return $this->view()->title(__('New issue'));
    }
};
?>

<div>
    @if ($created !== null)
        <div wire:key="created" class="space-y-4">
            <flux:heading id="issue-created" size="xl" level="1" tabindex="-1">{{ __(':issue was created.', ['issue' => $created]) }}</flux:heading>

            <div class="flex flex-wrap gap-2">
                <flux:button :href="route('issues.show', $created)" variant="primary" wire:navigate>{{ __('Open :issue', ['issue' => $created]) }}</flux:button>
                <flux:button :href="route('issues.create')" icon="plus" wire:navigate>{{ __('New issue') }}</flux:button>
            </div>
        </div>
    @else
        <div wire:key="form" class="grid gap-x-8 gap-y-10 xl:grid-cols-[minmax(0,48rem)_16rem]">
            <div class="min-w-0 space-y-6">
                <flux:heading size="xl" level="1">{{ __('New issue') }}</flux:heading>

                {{-- Always there, so that what's put in it is read aloud. --}}
                <div role="status">
                    @if ($alreadyMade !== null)
                        <div id="already-made" tabindex="-1" class="space-y-1 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-950 dark:border-amber-700 dark:bg-amber-950 dark:text-amber-100">
                            <p>{{ __(":issue was already created from this page. Your latest changes aren't in it.", ['issue' => $alreadyMade]) }}</p>
                            <p><a href="{{ route('issues.show', $alreadyMade) }}" target="_blank" class="font-medium underline">{{ __('Open :issue in a new tab', ['issue' => $alreadyMade]) }}</a></p>
                        </div>
                    @endif
                </div>

                <div class="max-w-xs space-y-1">
                    <flux:text>{{ __('Project') }}</flux:text>
                    <x-field-menu id="issue-project" :name="__('Project')" :value="$this->project->name ?? __('Choose a project')" :autofocus="$projectId === null">
                        @foreach ($this->projects as $option)
                            <x-menu-choice wire:key="project-{{ $option->id }}" wire:click="setProject({{ $option->id }})" :chosen="$option->id === $projectId">{{ $option->name }}</x-menu-choice>
                        @endforeach
                    </x-field-menu>
                    <flux:error name="project" />
                </div>

                <x-markdown-editor
                    id="issue-description"
                    :label="__('Description')"
                    :text="Issue::normaliseDescription($text)"
                    :changed="$this->hasText()"
                    :previewing="$previewing"
                    :also="['title']"
                    :free="[
                        'setProject', 'setStatus', 'setPriority', 'setReporter', 'setInitiative', 'clearInitiative',
                        'addLabel', 'removeLabel', 'openParent', 'setParent', 'removeParent',
                        '$commit', // The search in the parent box.
                    ]"
                    :closable="false"
                    :messages="[
                        'signedOut' => __('This wasn\'t saved, because you\'ve been signed out. What you\'ve typed is still here. Sign in in another tab, then press Create issue again.'),
                        'failed' => __('Something went wrong, so this may not have been saved. What you\'ve typed is still here. If you press Create issue again, it won\'t make a second one.'),
                    ]"
                >
                    {{-- Enter goes on to the description, so that it can't create the issue by accident. An input method also
                         uses it, to accept what it offers. --}}
                    <flux:input
                        wire:model="title"
                        id="issue-title"
                        :label="__('Title')"
                        autocomplete="off"
                        :autofocus="$projectId !== null"
                        x-bind:readonly="readOnly()"
                        x-on:keydown.enter="if (! $event.isComposing) { $event.preventDefault(); focusFirst($refs.box, $refs.write) }"
                    />
                </x-markdown-editor>

                <flux:error name="description" />
            </div>

            <aside
                class="min-w-0 space-y-5"
                aria-label="{{ __('Details') }}"
                wire:loading.class="opacity-60"
                wire:target="setProject, setStatus, setPriority, setReporter, setInitiative, clearInitiative, addLabel, removeLabel, setParent, removeParent, create"
            >
                <div class="space-y-1">
                    <flux:text>{{ __('Status') }}</flux:text>
                    <x-field-menu id="issue-status" :name="__('Status')" :value="$status->label()">
                        @foreach (IssueStatus::cases() as $option)
                            @if ($option !== IssueStatus::Duplicate)
                                <x-menu-choice wire:key="status-{{ $option->value }}" wire:click="setStatus('{{ $option->value }}')" :chosen="$option === $status">{{ $option->label() }}</x-menu-choice>
                            @endif
                        @endforeach
                    </x-field-menu>
                    <flux:error name="status" />
                </div>

                <div class="space-y-1">
                    <flux:text>{{ __('Priority') }}</flux:text>
                    <x-field-menu id="issue-priority" :name="__('Priority')" :value="$priority->label()">
                        @foreach (IssuePriority::cases() as $option)
                            <x-menu-choice wire:key="priority-{{ $option->value }}" wire:click="setPriority({{ $option->value }})" :chosen="$option === $priority">{{ $option->label() }}</x-menu-choice>
                        @endforeach
                    </x-field-menu>
                </div>

                <div class="space-y-1">
                    <flux:text>{{ __('Reporter') }}</flux:text>
                    <x-field-menu id="issue-reporter" :name="__('Reporter')" :value="$this->people->firstWhere('id', $reporterId)->name ?? __('Choose a reporter')">
                        @foreach ($this->people as $person)
                            <x-menu-choice wire:key="person-{{ $person->id }}" wire:click="setReporter({{ $person->id }})" :chosen="$person->id === $reporterId">{{ $person->name }}</x-menu-choice>
                        @endforeach
                    </x-field-menu>
                    <flux:error name="reporter" />
                </div>

                <div class="space-y-1">
                    @php($chosen = $this->initiatives->firstWhere('id', $initiativeId))

                    <flux:text>{{ __('Initiative') }}</flux:text>
                    <x-field-menu id="issue-initiative" :name="__('Initiative')" :value="$chosen->name ?? __('No initiative')">
                        <x-menu-choice wire:key="no-initiative" wire:click="clearInitiative" :chosen="$chosen === null">{{ __('No initiative') }}</x-menu-choice>

                        @foreach ($this->initiatives as $initiative)
                            <x-menu-choice wire:key="initiative-{{ $initiative->id }}" wire:click="setInitiative({{ $initiative->id }})" :chosen="$initiative->id === $initiativeId">{{ $initiative->name }}</x-menu-choice>
                        @endforeach
                    </x-field-menu>

                    {{-- Always there, so that what it says is read aloud when it changes. --}}
                    <flux:text id="initiative-note" aria-live="polite" class="wrap-anywhere">{{ $projectId === null ? __('Choose a project to see its initiatives.') : $initiativeNote }}</flux:text>
                    <flux:error name="initiative" />
                </div>

                <div>
                    <x-label-field id="issue-labels" :chosen="$this->chosenLabels()" :groups="$this->labelGroups" />
                    <flux:error name="labels" />
                </div>

                <div class="space-y-2">
                    <flux:text>{{ __('Parent') }}</flux:text>

                    @if ($this->parent !== null)
                        <p id="issue-parent" class="text-sm text-zinc-800 wrap-anywhere dark:text-white">
                            <span class="text-zinc-500 tabular-nums dark:text-zinc-400">{{ $this->parent->identifier() }}</span>
                            {{ $this->parent->title }}
                        </p>
                    @endif

                    <div class="flex flex-wrap gap-2">
                        <flux:button wire:click="openParent" id="set-parent" size="sm">{{ $this->parent === null ? __('Set parent') : __('Change parent') }}</flux:button>

                        @if ($this->parent !== null)
                            <flux:button wire:key="remove-parent" wire:click="removeParent" size="sm" variant="ghost">{{ __('Remove parent') }}</flux:button>
                        @endif
                    </div>
                    <flux:error name="parent" />
                </div>

                <div class="flex flex-wrap gap-2">
                    <flux:button wire:click="create" id="create-issue" variant="primary">{{ __('Create issue') }}</flux:button>
                    <flux:button :href="$cancelUrl" id="cancel-issue" variant="ghost" wire:navigate>{{ __('Cancel') }}</flux:button>
                </div>
            </aside>

            <flux:modal name="parent" class="w-full max-w-lg">
                <form wire:submit="setParent" class="space-y-6">
                    @if ($choosingParent)
                        <flux:heading size="lg">{{ $this->parent === null ? __('Set the parent') : __('Change the parent') }}</flux:heading>

                        <x-issue-picker :matches="$this->matches" :search="$search" :label="__('Parent issue')" autofocus />

                        {{-- Not a submit button, for the reason in x-duplicate-fields. --}}
                        <div class="flex justify-end gap-2">
                            <flux:modal.close>
                                <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                            </flux:modal.close>

                            <flux:button wire:click="setParent" variant="primary">{{ __('Set parent') }}</flux:button>
                        </div>
                    @endif
                </form>
            </flux:modal>
        </div>
    @endif
</div>
