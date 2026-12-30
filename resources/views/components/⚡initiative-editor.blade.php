<?php

use App\Actions\Initiatives\UpdateInitiative;
use App\Models\Initiative;
use App\Models\Issue;
use Flux\Flux;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The form an initiative's name, summary and description are edited in. The page shows it only while editing, and it's a
 * component of its own so that changing the status can't disturb what's being typed.
 *
 * It saves with the fingerprint of the texts it opened, so an edit of out-of-date ones is refused. Those saved since are
 * then shown, and can be saved over only by a press that names them.
 */
new class extends Component
{
    /**
     * How long after newer texts are shown a press to save over them is taken as the second of a double click.
     */
    public const int DOUBLE_CLICK_MS = 1000;

    /**
     * The properties the browser sets. They have no types, and what isn't text is made null, which is never saved.
     */
    private const array TEXTS = ['name', 'summary', 'text'];

    /**
     * The element that takes the focus when a field is refused, in the order they're on the page.
     */
    private const array FIELDS = [
        'name' => 'initiative-name',
        'summary' => 'initiative-summary',
        'description' => 'initiative-description',
    ];

    #[Locked]
    public Initiative $initiative;

    /**
     * The fingerprint of the texts as they were opened.
     */
    #[Locked]
    public string $opened = '';

    /**
     * The version of the description they were opened at, to tell whether the page's history is out of date on closing.
     * It isn't used to save.
     */
    #[Locked]
    public int $version = 0;

    /**
     * The texts saved by someone else, once a save has been refused. They're kept here because only the description has
     * versions, so what's shown stays what "Save mine over it" names.
     *
     * @var array{name: string, summary: string|null, description: string|null}|null
     */
    #[Locked]
    public ?array $newer = null;

    /**
     * When those were first shown, in milliseconds.
     */
    #[Locked]
    public ?int $newerShownAt = null;

    #[Locked]
    public bool $previewing = false;

    /**
     * Whether it's done with the texts. The page then takes it away, in a request of its own.
     */
    #[Locked]
    public bool $closed = false;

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

    /**
     * Take the texts and their fingerprint from one row, read afresh: the page may have been open for a while. The version
     * is read first, so an edit saved in between is taken as new and the history is told of it.
     */
    public function mount(): void
    {
        $this->version = $this->initiative->currentDescriptionVersion();
        $this->initiative = $this->latest();
        $this->name = $this->initiative->name;
        $this->summary = $this->initiative->summary ?? '';
        $this->text = $this->initiative->description ?? '';
        $this->opened = $this->initiative->textFingerprint();
    }

    private function latest(): Initiative
    {
        return Initiative::query()->findOrFail($this->initiative->id);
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
     * It does nothing once newer texts are shown, so the second press of a double click can't save over them.
     */
    public function save(): void
    {
        if ($this->newer !== null) {
            return;
        }

        if ($this->hasChanged()) {
            $this->saveOnto($this->opened);
        } else {
            $this->close();
        }
    }

    /**
     * Save over the newer texts shown, given by their fingerprint. If they've changed again, those are shown instead.
     *
     * The button then names those, so the second press of a double click could save over what nobody has read. A press
     * that soon after they're shown is ignored.
     */
    public function saveOver(mixed $shown = null): void
    {
        if ($this->newer === null || $shown !== Initiative::fingerprintOf(...$this->newer)) {
            return;
        }

        if (now()->getTimestampMs() - $this->newerShownAt >= self::DOUBLE_CLICK_MS) {
            $this->saveOnto($shown);
        }
    }

    /**
     * It works again once closed: Back can bring back an editor the page hadn't yet taken away.
     */
    public function discard(): void
    {
        $this->close();
    }

    private function saveOnto(string $fingerprint): void
    {
        if ($this->closed || $this->name === null || $this->summary === null || $this->text === null) {
            return;
        }

        $this->resetValidation();

        try {
            app(UpdateInitiative::class)->handle(auth()->user(), $this->initiative, $fingerprint, $this->name, $this->summary, $this->text);
        } catch (ValidationException $e) {
            if (isset($e->errors()['initiative'])) {
                $this->showNewer();
            } else {
                $this->refuse($e->errors());
            }

            return;
        }

        Flux::toast(variant: 'success', text: __('Initiative saved.'));
        $this->close();
    }

    /**
     * Show what's saved now beside what's typed.
     */
    private function showNewer(): void
    {
        $this->newer = $this->latest()->only(['name', 'summary', 'description']);
        $this->newerShownAt = now()->getTimestampMs();
        $this->focus('initiative-changed');
    }

    /**
     * Show the reasons by their fields, with the focus on the first. Everything typed stays.
     *
     * @param  array<string, list<string>>  $errors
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
     * The page then shows the newest description, so the history is told whenever that isn't the version opened, whoever
     * saved it.
     */
    private function close(): void
    {
        $this->closed = true;
        $this->dispatch('initiative-closed');

        if ($this->initiative->currentDescriptionVersion() > $this->version) {
            $this->dispatch('description-saved');
        }
    }

    /**
     * Put the focus on an element once the page has been updated.
     */
    private function focus(string $id): void
    {
        $this->js("document.getElementById('{$id}')?.focus()");
    }

    /**
     * Whether what's typed differs from what was opened, for saving and for when Back brings the form again.
     */
    protected function hasChanged(): bool
    {
        return Initiative::fingerprintOf($this->name ?? '', $this->summary, $this->text) !== $this->opened;
    }
};
?>

<div>
    <x-markdown-editor
        id="initiative-description"
        :label="__('Description')"
        :text="Issue::normaliseDescription($text)"
        :changed="$this->hasChanged()"
        :previewing="$previewing"
        :also="['name', 'summary']"
    >
        @if ($newer !== null && ! $closed)
            @php($mine = Initiative::normaliseTexts($name ?? '', $summary, $text))

            <section wire:key="clash" aria-labelledby="initiative-changed" class="space-y-3 rounded-lg border border-amber-300 p-4 dark:border-amber-700">
                <flux:heading id="initiative-changed" level="2" size="lg" tabindex="-1">{{ __('This initiative changed while you were editing.') }}</flux:heading>

                <p class="text-sm text-zinc-700 dark:text-zinc-200">{{ __("Yours hasn't been saved. It's still below.") }}</p>

                @if ($newer['name'] !== $mine['name'] || $newer['summary'] !== $mine['summary'])
                    <dl class="space-y-2 text-sm wrap-anywhere text-zinc-800 dark:text-white">
                        @if ($newer['name'] !== $mine['name'])
                            <div>
                                <dt class="text-zinc-500 dark:text-zinc-400">{{ __('The saved name') }}</dt>
                                <dd id="saved-name">{{ $newer['name'] }}</dd>
                            </div>
                        @endif

                        @if ($newer['summary'] !== $mine['summary'])
                            <div>
                                <dt class="text-zinc-500 dark:text-zinc-400">{{ __('The saved summary') }}</dt>
                                <dd id="saved-summary">{{ $newer['summary'] ?? __('No summary') }}</dd>
                            </div>
                        @endif
                    </dl>
                @endif

                <flux:heading level="3">{{ __('What saving yours would change in the description') }}</flux:heading>

                {{-- Left alone by updates, which would close a section someone has opened, until either text changes. --}}
                <div wire:ignore wire:key="clash-{{ md5(serialize([$newer['description'], $mine['description']])) }}">
                    <x-text-comparison :old="$newer['description']" :new="$mine['description']" />
                </div>

                {{-- The second click of a double click goes no further, however late the server would see it. --}}
                <div x-on:click.capture="if ($event.detail > 1) $event.stopPropagation()" class="flex flex-wrap gap-2">
                    <flux:button wire:click="saveOver('{{ Initiative::fingerprintOf(...$newer) }}')" size="sm" variant="primary">{{ __('Save mine over it') }}</flux:button>
                    <flux:button x-on:click="cancel()" size="sm">{{ __('Discard mine') }}</flux:button>
                </div>
            </section>
        @endif

        <x-initiative-fields />

        <x-slot:actions>
            @if ($newer === null)
                <flux:button wire:click="save" size="sm" variant="primary">{{ __('Save') }}</flux:button>
                <flux:button x-on:click="cancel()" size="sm" variant="ghost">{{ __('Cancel') }}</flux:button>
            @endif
        </x-slot:actions>
    </x-markdown-editor>

    <flux:error name="description" />
</div>
