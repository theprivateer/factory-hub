<?php

use App\Actions\Issues\ChangeIssueDescription;
use App\Models\DescriptionVersion;
use App\Models\Issue;
use Flux\Flux;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The box an issue's description is edited in. The page shows it only while editing, and it's a component of its own so
 * that changing a field of the issue can't disturb what's being typed.
 *
 * It saves with the number of the version it opened, so an edit of an out-of-date description is refused. The newer
 * version is then shown, and can be saved over only by a press that names it.
 */
new class extends Component
{
    /**
     * How long after a newer version is shown a press to save over it is taken as the second of a double click.
     */
    public const int DOUBLE_CLICK_MS = 1000;

    #[Locked]
    public Issue $issue;

    /**
     * The version the text was opened at.
     */
    #[Locked]
    public int $version = 0;

    /**
     * A hash of the text as it was opened, to tell whether it has changed without sending it twice.
     */
    #[Locked]
    public string $openedHash = '';

    /**
     * The newer version shown, once a save has been refused.
     */
    #[Locked]
    public ?int $newer = null;

    /**
     * When that version was first shown, in milliseconds.
     */
    #[Locked]
    public ?int $newerShownAt = null;

    #[Locked]
    public bool $previewing = false;

    /**
     * Whether it's done with the text. The page then takes it away, in a request of its own.
     */
    #[Locked]
    public bool $closed = false;

    /**
     * The description being written. The browser can put anything here, so it has no type, and what isn't text is made
     * null, which is never saved.
     *
     * @var string|null
     */
    public $text = '';

    /**
     * Take the text and its number from one row, read afresh: the page may have been open for a while.
     */
    public function mount(): void
    {
        $latest = $this->issue->latestDescriptionVersion()->first();

        $this->version = $latest->version ?? 0;
        $this->text = ($latest === null ? $this->issue->refresh()->description : $latest->body) ?? '';
        $this->openedHash = $this->textHash();
    }

    /**
     * The text's hash, the same for texts that would be saved as the same version.
     */
    private function textHash(): string
    {
        return md5(Issue::normaliseDescription($this->text) ?? '');
    }

    /**
     * Livewire fails on a key below a string, so one is given an array to land in, which is then cleaned away.
     */
    public function updatingText(mixed $value, ?string $key = null): void
    {
        if ($key !== null) {
            $this->text = [];
        }
    }

    public function updatedText(): void
    {
        $this->text = is_string($this->text) ? $this->text : null;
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
     * It does nothing once a newer version is shown, so the second press of a double click can't save over it.
     */
    public function save(): void
    {
        if ($this->newer === null) {
            $this->saveOnto($this->version);
        }
    }

    /**
     * Save over the newer version shown, given by its number. If there's a newer one still, that's shown instead.
     *
     * The button then names that one, so the second press of a double click could save over a version nobody has read.
     * A press that soon after it's shown is ignored.
     */
    public function saveOver(mixed $version = null): void
    {
        if ($this->newer === null || $version !== $this->newer) {
            return;
        }

        if (now()->getTimestampMs() - $this->newerShownAt >= self::DOUBLE_CLICK_MS) {
            $this->saveOnto($version);
        }
    }

    /**
     * It works again once closed: Back can bring back an editor the page hadn't yet taken away.
     */
    public function discard(): void
    {
        $this->close();
    }

    private function saveOnto(int $version): void
    {
        if ($this->closed || $this->text === null) {
            return;
        }

        try {
            app(ChangeIssueDescription::class)->handle(auth()->user(), $this->issue, $version, $this->text);
        } catch (ValidationException $e) {
            if (! isset($e->errors()['version'])) {
                throw $e;
            }

            $this->showNewer();

            return;
        }

        // Text that hasn't changed adds no version.
        if ($this->issue->currentDescriptionVersion() > $version) {
            Flux::toast(variant: 'success', text: __('Description saved.'));
        }

        $this->close();
    }

    /**
     * Show the newest version beside the text, unless there's nothing to choose between.
     */
    private function showNewer(): void
    {
        $latest = $this->issue->latestDescriptionVersion()->firstOrFail();
        $text = Issue::normaliseDescription($this->text);

        if ($text === $latest->body || $text === $this->issue->descriptionAt($this->version)) {
            Flux::toast(text: __('The description had changed. This is the newest version.'));
            $this->close();

            return;
        }

        $this->newer = $latest->version;
        $this->newerShownAt = now()->getTimestampMs();
        $this->js("document.getElementById('description-changed')?.focus()");
    }

    /**
     * The page then shows the newest version, so the history is told whenever that isn't the one opened, whoever saved it.
     */
    private function close(): void
    {
        $this->closed = true;
        $this->dispatch('description-closed');

        if ($this->issue->currentDescriptionVersion() > $this->version) {
            $this->dispatch('description-saved');
        }
    }

    /**
     * What's shown when a save was refused: the newer version, and the text of the one that was opened.
     *
     * @return array{newer: DescriptionVersion, opened: string|null}|null
     */
    protected function clash(): ?array
    {
        if ($this->newer === null || $this->closed) {
            return null;
        }

        return [
            'newer' => $this->issue->descriptionVersions()->with('actor')->where('version', $this->newer)->firstOrFail(),
            'opened' => $this->issue->descriptionAt($this->version),
        ];
    }
};
?>

<div>
    @php($clash = $this->clash())

    <x-markdown-editor id="description-text" :label="__('Description')" :text="Issue::normaliseDescription($text)" :changed="$this->textHash() !== $openedHash" :previewing="$previewing">
        @if ($clash !== null)
            @php(['newer' => $newest, 'opened' => $opened] = $clash)

            <section wire:key="clash" aria-labelledby="description-changed" class="space-y-3 rounded-lg border border-amber-300 p-4 dark:border-amber-700">
                <flux:heading id="description-changed" level="2" size="lg" tabindex="-1">{{ __('The description changed while you were editing') }}</flux:heading>

                <p class="text-sm text-zinc-700 dark:text-zinc-200">
                    <x-actor-name :actor="$newest->actor" />
                    {{ __('saved version :version, :ago.', ['version' => $newest->version, 'ago' => $newest->created_at?->diffForHumans()]) }}
                    {{ __("Your text hasn't been saved. It's still in the box below.") }}
                </p>

                <flux:heading level="3">{{ __('What they changed') }}</flux:heading>

                {{-- Left alone by updates, which would close a section someone has opened. Versions never change. --}}
                <div wire:ignore wire:key="clash-{{ $version }}-{{ $newest->version }}">
                    <x-text-comparison :old="$opened" :new="$newest->body" />
                </div>

                {{-- The second click of a double click goes no further, however late the server would see it. --}}
                <div x-on:click.capture="if ($event.detail > 1) $event.stopPropagation()" class="flex flex-wrap gap-2">
                    <flux:button wire:click="saveOver({{ $newest->version }})" size="sm" variant="primary">{{ __('Save mine over version :version', ['version' => $newest->version]) }}</flux:button>
                    <flux:button x-on:click="cancel()" size="sm">{{ __('Discard mine') }}</flux:button>
                </div>
            </section>
        @endif

        <x-slot:actions>
            @if ($clash === null)
                <flux:button wire:click="save" size="sm" variant="primary">{{ __('Save') }}</flux:button>
                <flux:button x-on:click="cancel()" size="sm" variant="ghost">{{ __('Cancel') }}</flux:button>
            @endif
        </x-slot:actions>
    </x-markdown-editor>
</div>
