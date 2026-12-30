<?php

use App\Actions\Initiatives\ChangeInitiativeStatus;
use App\Actions\Initiatives\ListInitiativeChanges;
use App\Actions\Issues\ListInitiativeIssues;
use App\Enums\InitiativeStatus;
use App\Models\DescriptionVersion;
use App\Models\Initiative;
use App\Models\InitiativeChange;
use App\Models\Issue;
use Flux\Flux;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * One initiative: its status, how much of it is done, who made it, its description, its issues and what has changed on it.
 * The status is changed in place; the rest is edited in a component of its own, and the description's history is another.
 *
 * What the browser sends is untrusted. The methods take anything, and use only a value that's one of those the page
 * offers.
 */
new class extends Component
{
    use WithPagination;

    #[Locked]
    public Initiative $initiative;

    #[Locked]
    public bool $editing = false;

    #[Locked]
    public bool $showingChanges = false;

    public function edit(): void
    {
        $this->editing = true;
        $this->focus('initiative-name');
    }

    /**
     * The editor has saved or given up, so it goes and the page shows the initiative as it is now.
     */
    #[On('initiative-closed')]
    public function closeEditor(): void
    {
        $this->editing = false;

        // The tab's title is outside what Livewire updates. It's passed as data, so it's never run as script or HTML.
        $this->js('(title) => { document.title = title }', $this->initiative->name.' - '.config('app.name', 'Hub'));
        $this->focus('edit-initiative');
    }

    public function setStatus(mixed $status = null): void
    {
        $status = is_string($status) ? InitiativeStatus::tryFrom($status) : null;

        if ($status === null || $status === $this->initiative->status) {
            return;
        }

        app(ChangeInitiativeStatus::class)->handle(auth()->user(), $this->initiative, $status);

        Flux::toast(variant: 'success', text: __('Status changed to :status.', ['status' => $status->label()]));
    }

    public function toggleChanges(): void
    {
        $this->showingChanges = ! $this->showingChanges;
    }

    /**
     * What happened in a change, after the name of whoever made it.
     */
    protected function describe(InitiativeChange|DescriptionVersion $change): string
    {
        if ($change instanceof DescriptionVersion) {
            return __('edited the description (version :version)', ['version' => $change->version]);
        }

        return __('changed the :field from “:old” to “:new”', [
            'field' => Str::lower($change->field->label()),
            'old' => $change->old_value ?? __('none'),
            'new' => $change->new_value ?? __('none'),
        ]);
    }

    /**
     * Put the focus on an element once the page has been updated.
     */
    private function focus(string $id): void
    {
        $this->js("document.getElementById('{$id}')?.focus()");
    }

    /**
     * The page of issues. A page past the last is the last one instead.
     *
     * @return LengthAwarePaginator<int, Issue>
     */
    #[Computed]
    public function issues(): LengthAwarePaginator
    {
        $list = app(ListInitiativeIssues::class);
        $issues = $list->handle($this->initiative);

        if ($issues->isEmpty() && $issues->currentPage() > 1) {
            $this->setPage($issues->lastPage());
            $issues = $list->handle($this->initiative);
        }

        return $issues;
    }

    public function render(): View
    {
        $this->initiative->load(['project', 'actor'])->loadCount(Initiative::progressCounts());

        return $this->view()->title($this->initiative->name);
    }
};
?>

<div class="max-w-3xl space-y-8">
    <div class="space-y-4">
        <div class="space-y-1">
            <flux:text class="wrap-anywhere">
                <flux:link :href="route('initiatives', ['project' => $initiative->project->key])" variant="subtle" wire:navigate>{{ $initiative->project->name }}</flux:link>
            </flux:text>

            @if ($editing)
                <flux:heading wire:key="editing-heading" size="xl" level="1">{{ __('Edit initiative') }}</flux:heading>
            @else
                <flux:heading wire:key="heading" size="xl" level="1" class="wrap-anywhere">{{ $initiative->name }}</flux:heading>

                @if ($initiative->summary !== null)
                    <flux:text wire:key="summary" size="lg" class="wrap-anywhere">{{ $initiative->summary }}</flux:text>
                @endif
            @endif
        </div>

        <div class="flex flex-wrap items-center gap-x-6 gap-y-3 text-sm">
            <div class="w-40" wire:loading.class="opacity-60" wire:target="setStatus">
                <x-field-menu id="initiative-status" :name="__('Status')" :value="$initiative->status->label()">
                    @foreach (InitiativeStatus::cases() as $status)
                        <x-menu-choice wire:key="status-{{ $status->value }}" wire:click="setStatus('{{ $status->value }}')" :chosen="$status === $initiative->status">{{ $status->label() }}</x-menu-choice>
                    @endforeach
                </x-field-menu>
            </div>

            {{-- The description can be very long, so this goes past it. --}}
            <a href="#initiative-issues" id="initiative-progress" class="underline underline-offset-2">
                <span class="text-zinc-500 dark:text-zinc-400">{{ __('Done:') }}</span>
                <x-initiative-progress :$initiative />
            </a>

            @if (! $editing)
                <flux:button wire:key="edit" wire:click="edit" id="edit-initiative" size="sm" variant="ghost" icon="pencil-square">{{ __('Edit') }}</flux:button>
            @endif
        </div>

        <div id="created-by" class="text-sm wrap-anywhere text-zinc-500 dark:text-zinc-400">
            @if ($initiative->actor === null)
                {{ __('Created') }} <x-time-ago :time="$initiative->created_at" />. {{ __("Who created it isn't known.") }}
            @else
                {{ __('Created by') }} <x-actor-name :actor="$initiative->actor" />
                <span aria-hidden="true">·</span>
                <x-time-ago :time="$initiative->created_at" />
            @endif
        </div>
    </div>

    @if ($editing)
        <livewire:initiative-editor :initiative="$initiative" key="initiative-editor" />
    @elseif ($initiative->description === null)
        <flux:text wire:key="no-description">{{ __('No description.') }}</flux:text>
    @else
        {{-- Left alone by updates, which would close a section someone has opened, until the text itself changes. --}}
        <div wire:ignore wire:key="description-{{ md5($initiative->description) }}">
            <x-markdown :content="$initiative->description" />
        </div>
    @endif

    <div wire:key="issues" id="initiative-issues" class="scroll-mt-4 space-y-4" wire:loading.class="opacity-60" wire:target="gotoPage, nextPage, previousPage">
        @if ($this->issues->total() === 0)
            <flux:heading level="2">{{ __('Issues') }}</flux:heading>
            <flux:text>{{ __('No issues.') }}</flux:text>
        @else
            <x-issue-list :heading="__('Issues')" :issues="$this->issues" />

            @if ($this->issues->hasPages())
                <flux:pagination :paginator="$this->issues" />
            @endif
        @endif
    </div>

    <livewire:description-history :described="$initiative" key="description-history" />

    @php(['changes' => $changes, 'hasMore' => $hasMore] = $showingChanges ? app(ListInitiativeChanges::class)->handle($initiative) : ['changes' => collect(), 'hasMore' => false])

    <x-change-list :open="$showingChanges" :changes="$changes" :has-more="$hasMore" :limit="ListInitiativeChanges::LIMIT" :describe="$this->describe(...)" />
</div>
