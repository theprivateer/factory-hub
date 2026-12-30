<?php

use App\Actions\Initiatives\CreateInitiative;
use App\Enums\InitiativeStatus;
use App\Models\Initiative;
use App\Models\Issue;
use App\Models\Project;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The form an initiative is made with by hand. Nothing is saved until "Create initiative" is pressed, and then only by
 * CreateInitiative.
 *
 * It needs no creation key, as an issue's does: a name is unique in its project, so pressing again after an answer was
 * lost is refused instead of making another.
 *
 * What the browser sends is untrusted. The address can fill in only the project. The methods take anything, and use only a
 * value that's one of those the page offers.
 */
new class extends Component
{
    /**
     * The properties the browser sets. They have no types, and what isn't text is made null, which is never saved.
     */
    private const array TEXTS = ['name', 'summary', 'text'];

    /**
     * The element that takes the focus when a field is refused, in the order they're on the page.
     */
    private const array FIELDS = [
        'project' => 'initiative-project',
        'name' => 'initiative-name',
        'summary' => 'initiative-summary',
        'description' => 'initiative-description',
    ];

    #[Locked]
    public ?int $projectId = null;

    #[Locked]
    public InitiativeStatus $status = InitiativeStatus::Backlog;

    #[Locked]
    public bool $previewing = false;

    /**
     * Whether it's done with what was typed, which x-markdown-editor then stops guarding.
     */
    #[Locked]
    public bool $closed = false;

    /**
     * The initiative this page made. The form has then gone.
     */
    #[Locked]
    public ?Initiative $created = null;

    /**
     * Where Cancel goes: the list, filtered to the project in the address.
     */
    #[Locked]
    public string $cancelUrl = '';

    /**
     * @var string|null
     */
    public $name = '';

    /**
     * @var string|null
     */
    public $summary = '';

    /**
     * The description being written.
     *
     * @var string|null
     */
    public $text = '';

    public function mount(): void
    {
        $key = request()->query('project');
        $project = is_string($key) ? $this->projects->firstWhere('key', Project::normaliseKey($key)) : null;

        $this->projectId = $project->id ?? ($this->projects->count() === 1 ? $this->projects->first()->id : null);
        $this->cancelUrl = route('initiatives', array_filter(['project' => $project?->key]));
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
            $this->{$property} = is_string($this->{$property}) ? $this->{$property} : null;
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
     * A name taken in the old project may be free in this one, so that reason goes too.
     */
    public function setProject(mixed $projectId = null): void
    {
        $project = $this->projects->first(fn (Project $project): bool => $project->id === $projectId);

        if ($project !== null) {
            $this->projectId = $project->id;
            $this->resetValidation(['project', 'name']);
        }
    }

    public function setStatus(mixed $status = null): void
    {
        $this->status = (is_string($status) ? InitiativeStatus::tryFrom($status) : null) ?? $this->status;
    }

    /**
     * Make the initiative, then go to it. The second press of a double click finds the page done.
     */
    public function create(): void
    {
        if ($this->closed || $this->name === null || $this->summary === null || $this->text === null) {
            return;
        }

        $this->resetValidation();

        $project = $this->projects->firstWhere('id', $this->projectId);

        if ($project === null) {
            $this->refuse(['project' => __('Choose a project.')]);

            return;
        }

        try {
            $initiative = app(CreateInitiative::class)->handle(auth()->user(), $project, $this->name, $this->summary, $this->status, $this->text);
        } catch (ValidationException $e) {
            $this->refuse($e->errors());

            return;
        }

        $this->finish($initiative);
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
     * Put a message in the form's place, then go to the initiative. The message is what Back shows, and what's left if the
     * initiative can't be loaded.
     *
     * Livewire keeps an answer's scripts and events on the page and runs them again when Back brings it from its cache,
     * which would go straight to the initiative again. So they're taken off first.
     */
    private function finish(Initiative $initiative): void
    {
        $this->created = $initiative;
        $this->closed = true;

        Flux::toast(variant: 'success', text: __(':initiative created.', ['initiative' => $initiative->name]));
        $this->focus('initiative-created');
        $this->js("(url) => { \$el.setAttribute('wire:effects', '{}'); Livewire.navigate(url) }", route('initiatives.show', $initiative));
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

    /**
     * Whether the server has anything typed, for when Back brings the form again.
     */
    protected function hasText(): bool
    {
        return Initiative::fingerprintOf($this->name ?? '', $this->summary, $this->text) !== Initiative::fingerprintOf('', null, null);
    }

    public function render(): View
    {
        return $this->view()->title(__('New initiative'));
    }
};
?>

<div class="max-w-3xl">
    @if ($created !== null)
        <div wire:key="created" class="space-y-4">
            <flux:heading id="initiative-created" size="xl" level="1" tabindex="-1" class="wrap-anywhere">{{ __(':initiative was created.', ['initiative' => $created->name]) }}</flux:heading>

            <div class="flex flex-wrap gap-2">
                <flux:button :href="route('initiatives.show', $created)" variant="primary" wire:navigate>{{ __('Open initiative') }}</flux:button>
                <flux:button :href="route('initiatives.create')" icon="plus" wire:navigate>{{ __('New initiative') }}</flux:button>
            </div>
        </div>
    @else
        <div wire:key="form" class="space-y-6">
            <flux:heading size="xl" level="1">{{ __('New initiative') }}</flux:heading>

            <div class="max-w-xs space-y-1">
                <flux:text>{{ __('Project') }}</flux:text>
                <x-field-menu id="initiative-project" :name="__('Project')" :value="$this->projects->firstWhere('id', $projectId)->name ?? __('Choose a project')" :autofocus="$projectId === null">
                    @foreach ($this->projects as $option)
                        <x-menu-choice wire:key="project-{{ $option->id }}" wire:click="setProject({{ $option->id }})" :chosen="$option->id === $projectId">{{ $option->name }}</x-menu-choice>
                    @endforeach
                </x-field-menu>
                <flux:error name="project" />
            </div>

            <x-markdown-editor
                id="initiative-description"
                :label="__('Description')"
                :text="Issue::normaliseDescription($text)"
                :changed="$this->hasText()"
                :previewing="$previewing"
                :also="['name', 'summary']"
                :free="['setProject', 'setStatus']"
                :closable="false"
                :messages="[
                    'signedOut' => __('This wasn\'t saved, because you\'ve been signed out. What you\'ve typed is still here. Sign in in another tab, then press Create initiative again.'),
                    'failed' => __('Something went wrong, so this may not have been saved. What you\'ve typed is still here. If you press Create initiative again and the name is taken, it was saved.'),
                ]"
            >
                <x-initiative-fields :autofocus="$projectId !== null" />

                <div class="max-w-xs space-y-1">
                    <flux:text>{{ __('Status') }}</flux:text>
                    <x-field-menu id="initiative-status" :name="__('Status')" :value="$status->label()">
                        @foreach (InitiativeStatus::cases() as $option)
                            <x-menu-choice wire:key="status-{{ $option->value }}" wire:click="setStatus('{{ $option->value }}')" :chosen="$option === $status">{{ $option->label() }}</x-menu-choice>
                        @endforeach
                    </x-field-menu>
                </div>

                <x-slot:actions>
                    <flux:button wire:click="create" id="create-initiative" variant="primary">{{ __('Create initiative') }}</flux:button>
                    <flux:button :href="$cancelUrl" id="cancel-initiative" variant="ghost" wire:navigate>{{ __('Cancel') }}</flux:button>
                </x-slot:actions>
            </x-markdown-editor>

            <flux:error name="description" />
        </div>
    @endif
</div>
