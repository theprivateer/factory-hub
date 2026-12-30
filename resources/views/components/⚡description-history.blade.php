<?php

use App\Models\DescriptionVersion;
use App\Models\Initiative;
use App\Models\Issue;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * The versions of the description of an issue or an initiative, newest first, and above them either a comparison of two or
 * one of them as it was. Nothing is read until it's opened, and only the texts shown are ever loaded.
 *
 * What the browser sends is untrusted: the methods take anything, and use only the number of one of its versions.
 */
new class extends Component
{
    public const int PER_PAGE = 50;

    /**
     * What the description is of. It isn't named after either, so the page's address never fills it in.
     */
    #[Locked]
    public Issue|Initiative $described;

    #[Locked]
    public bool $open = false;

    /**
     * The two versions compared, in whichever order they were chosen. Null when there aren't two.
     */
    #[Locked]
    public ?int $from = null;

    #[Locked]
    public ?int $to = null;

    /**
     * The version shown by itself, in place of the comparison.
     */
    #[Locked]
    public ?int $viewing = null;

    #[Locked]
    public int $limit = self::PER_PAGE;

    public function toggle(): void
    {
        $this->open = ! $this->open;
        $this->reset('limit');
        $this->compareNewest();
    }

    /**
     * Once the page shows a newer version, saved here or by someone else, list it and show what it changed.
     */
    #[On('description-saved')]
    public function compareNewest(): void
    {
        $this->reset('from', 'to', 'viewing');

        if (! $this->open) {
            return;
        }

        unset($this->versions);
        $newest = $this->versions->take(2)->pluck('version');

        if ($newest->count() === 2) {
            [$this->to, $this->from] = $newest->all();
        }
    }

    public function chooseFrom(mixed $version = null): void
    {
        if ($this->isVersion($version)) {
            $this->from = $version;
            $this->to ??= $version;
            $this->viewing = null;
        }
    }

    public function chooseTo(mixed $version = null): void
    {
        if ($this->isVersion($version)) {
            $this->to = $version;
            $this->from ??= $version;
            $this->viewing = null;
        }
    }

    public function compareWithPrevious(mixed $version = null): void
    {
        if ($this->isVersion($version) && $this->isVersion($version - 1)) {
            $this->from = $version - 1;
            $this->to = $version;
            $this->viewing = null;
            $this->focus('description-history-shown');
        }
    }

    public function viewVersion(mixed $version = null): void
    {
        if ($this->isVersion($version)) {
            $this->viewing = $version;
            $this->focus('description-history-shown');
        }
    }

    /**
     * The button may go, so the focus moves to the first of the versions it added.
     */
    public function showOlder(): void
    {
        $oldest = $this->versions->last()?->version;

        if (! $this->open || ! $this->hasOlder()) {
            return;
        }

        $this->limit += self::PER_PAGE;
        unset($this->versions);
        $this->focus('view-version-'.($oldest - 1));
    }

    /**
     * Whether it's the number of one of the description's versions. One past what the column holds would be an error in
     * Postgres.
     *
     * @phpstan-assert-if-true int $version
     */
    private function isVersion(mixed $version): bool
    {
        return $this->open
            && is_int($version)
            && $version > 0
            && $version <= Issue::NUMBER_MAX
            && $this->described->descriptionVersions()->where('version', $version)->exists();
    }

    /**
     * Put the focus on an element once the page has been updated.
     */
    private function focus(string $id): void
    {
        $this->js("document.getElementById('{$id}')?.focus()");
    }

    /**
     * The versions listed, newest first, without their texts.
     *
     * @return Collection<int, DescriptionVersion>
     */
    #[Computed]
    public function versions(): Collection
    {
        return $this->described->descriptionVersions()->withoutText()->with('actor')->reorder('version', 'desc')->limit($this->limit)->get();
    }

    /**
     * Versions are numbered from 1 with none missing.
     */
    protected function hasOlder(): bool
    {
        return ($this->versions->last()->version ?? 1) > 1;
    }
};
?>

<section class="space-y-4">
    <flux:heading level="2" size="lg">
        <flux:button
            wire:click="toggle"
            id="toggle-description-history"
            size="sm"
            variant="ghost"
            inset="left"
            :icon="$open ? 'chevron-down' : 'chevron-right'"
            aria-expanded="{{ $open ? 'true' : 'false' }}"
        >{{ __('Description history') }}</flux:button>
    </flux:heading>

    @if ($open)
        @if ($this->versions->isEmpty())
            <flux:text>{{ __('No versions yet.') }}</flux:text>
        @endif

        @if ($from !== null && $to !== null)
            <div wire:key="choose" class="flex flex-wrap gap-3">
                @foreach (['chooseFrom' => [__('From'), $from], 'chooseTo' => [__('To'), $to]] as $choose => [$name, $chosen])
                    <div wire:key="{{ $choose }}" class="w-36 space-y-1">
                        <flux:text>{{ $name }}</flux:text>
                        <x-field-menu :name="$name" :value="__('Version :version', ['version' => $chosen])">
                            @foreach ($this->versions as $version)
                                <x-menu-choice
                                    wire:key="{{ $choose }}-{{ $version->version }}"
                                    wire:click="{{ $choose }}({{ $version->version }})"
                                    :chosen="$version->version === $chosen"
                                >{{ __('Version :version', ['version' => $version->version]) }}</x-menu-choice>
                            @endforeach
                        </x-field-menu>
                    </div>
                @endforeach
            </div>
        @endif

        @if ($viewing !== null)
            <div wire:key="viewing" class="space-y-3">
                <flux:heading id="description-history-shown" level="3" tabindex="-1">{{ __('Version :version', ['version' => $viewing]) }}</flux:heading>

                {{-- Left alone by updates, which would close a section someone has opened. A version never changes. --}}
                <div wire:ignore wire:key="version-{{ $viewing }}" class="rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
                    @if (($body = $described->descriptionAt($viewing)) === null)
                        <flux:text>{{ __('No description.') }}</flux:text>
                    @else
                        <x-markdown :content="$body" />
                    @endif
                </div>
            </div>
        @elseif ($from !== null && $to !== null)
            <div wire:key="comparing" class="space-y-3">
                <flux:heading id="description-history-shown" level="3" tabindex="-1">
                    {{ __('Version :old to version :new', ['old' => min($from, $to), 'new' => max($from, $to)]) }}
                </flux:heading>

                <div wire:ignore wire:key="compare-{{ min($from, $to) }}-{{ max($from, $to) }}">
                    <x-text-comparison :old="$described->descriptionAt(min($from, $to))" :new="$described->descriptionAt(max($from, $to))" />
                </div>
            </div>
        @endif

        <ol class="divide-y divide-zinc-200 text-sm dark:divide-zinc-700">
            @foreach ($this->versions as $version)
                <li wire:key="listed-{{ $version->version }}" class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 py-2">
                    <div class="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1">
                        <span class="font-medium text-zinc-800 tabular-nums dark:text-white">{{ __('Version :version', ['version' => $version->version]) }}</span>

                        @if ($loop->first)
                            <flux:badge size="sm" color="zinc">{{ __('Current') }}</flux:badge>
                        @endif

                        <x-actor-name :actor="$version->actor" :unknown="__('Author not known')" />
                        <x-time-ago :time="$version->created_at" class="text-zinc-500 dark:text-zinc-400" />
                    </div>

                    <div class="flex flex-wrap gap-1">
                        <flux:button
                            wire:click="viewVersion({{ $version->version }})"
                            id="view-version-{{ $version->version }}"
                            size="xs"
                            variant="ghost"
                            aria-label="{{ __('View version :version', ['version' => $version->version]) }}"
                        >{{ __('View') }}</flux:button>

                        @if ($version->version > 1)
                            <flux:button
                                wire:click="compareWithPrevious({{ $version->version }})"
                                size="xs"
                                variant="ghost"
                                aria-label="{{ __('Compare with previous, version :version', ['version' => $version->version]) }}"
                            >{{ __('Compare with previous') }}</flux:button>
                        @endif
                    </div>
                </li>
            @endforeach
        </ol>

        @if ($this->hasOlder())
            <flux:button wire:key="show-older" wire:click="showOlder" size="sm">{{ __('Show older versions') }}</flux:button>
        @endif
    @endif
</section>
