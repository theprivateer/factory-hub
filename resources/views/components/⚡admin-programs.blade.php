<?php

use App\Actions\Programs\CreateProgram;
use App\Actions\Programs\CreateProgramToken;
use App\Actions\Programs\RevokeProgramToken;
use App\Models\Program;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The programs that connect to Hub, and the tokens each can sign in with now, for an admin to add to and revoke.
 *
 * A new token is shown once. createToken() gives it only in its answer, for `programToken` in app.js to put on the page. It
 * must never go in a property, the view, the session, a toast or a log, which would all keep it.
 *
 * What the browser sends is untrusted. The methods take anything, and use only a value that's one of those the page
 * offers.
 */
new class extends Component
{
    /**
     * The properties the browser sets. They have no types and are cleaned before they're used.
     */
    private const array TEXTS = ['name', 'tokenName'];

    /**
     * The box that's open: program or token. One closed with Escape or Cancel counts until another is opened.
     */
    #[Locked]
    public ?string $box = null;

    /**
     * How many times a box has been opened, so that each time it's a new one to the browser.
     */
    #[Locked]
    public int $opened = 0;

    /**
     * The program a token is being made for.
     */
    #[Locked]
    public ?int $programId = null;

    /**
     * Whether the token box has made its token.
     */
    #[Locked]
    public bool $tokenMade = false;

    /**
     * The new program's name.
     *
     * @var string
     */
    public $name = '';

    /**
     * The new token's name.
     *
     * @var string
     */
    public $tokenName = '';

    /**
     * Before anything else, on the first render and on every request after it, so an admin who's been made a member can do
     * nothing more on a page they still have open.
     */
    public function boot(): void
    {
        Gate::authorize('admin');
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

    public function openProgram(): void
    {
        $this->openBox('program');
    }

    public function openToken(mixed $programId = null): void
    {
        $program = $this->listed($programId);

        if ($program !== null) {
            $this->openBox('token');
            $this->programId = $program->id;
        }
    }

    /**
     * Open a box with nothing in it. Its content arrives before it opens, so `autofocus` says where the focus starts. The
     * browser puts the focus back on the button that opened it when it closes.
     */
    private function openBox(string $box): void
    {
        $this->emptyBox();
        $this->box = $box;
        $this->opened++;
        $this->modal($box)->show();
    }

    private function emptyBox(): void
    {
        $this->reset('box', 'programId', 'tokenMade', 'name', 'tokenName');
        $this->resetValidation();
    }

    /**
     * Add the program in the box. The second press of a double click finds the box closed.
     */
    public function addProgram(): void
    {
        if ($this->box !== 'program') {
            return;
        }

        $this->resetValidation();

        try {
            $program = app(CreateProgram::class)->handle($this->name);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());
            $this->focus('program-name');

            return;
        }

        Flux::toast(variant: 'success', text: __(':program added.', ['program' => $program->name]));

        $this->modal('program')->close();
        $this->emptyBox();
        unset($this->programs);
    }

    /**
     * Make the token named in the box, and answer with it. A refusal is left to show in the box, and answers with null.
     * The second press of a double click finds it made.
     *
     * With a token there's nothing rendered, because Livewire would write the answer into the page's HTML along with it.
     * The browser asks for the list again itself, once it has the token.
     */
    public function createToken(): ?string
    {
        $program = $this->listed($this->programId);

        if ($this->box !== 'token' || $this->tokenMade || $program === null) {
            return null;
        }

        $this->resetValidation();

        try {
            $token = app(CreateProgramToken::class)->handle($program, $this->tokenName);
        } catch (ValidationException $e) {
            $this->setErrorBag(['tokenName' => $e->errors()['name']]);
            $this->focus('token-name');

            return null;
        }

        $this->tokenMade = true;
        $this->tokenName = '';
        $this->skipRender();

        return $token;
    }

    /**
     * Revoke a token by its id. Its name could have been given to a newer one since the page was drawn.
     */
    public function revokeToken(mixed $programId = null, mixed $tokenId = null): void
    {
        $program = $this->listed($programId);

        if ($program === null || ! is_string($tokenId)) {
            return;
        }

        // The button pressed goes with its row, so the focus moves to one that's always there.
        $this->focus("add-token-{$program->id}");

        try {
            $token = app(RevokeProgramToken::class)->byId($program, $tokenId);

            Flux::toast(variant: 'success', text: __('Token :token revoked.', ['token' => $token->name]));
        } catch (ValidationException $e) {
            Flux::toast(variant: 'warning', text: $e->errors()['token'][0]);
        }

        unset($this->programs);
    }

    private function listed(mixed $programId): ?Program
    {
        return $this->programs->first(fn (Program $program): bool => $program->id === $programId);
    }

    /**
     * Put the focus on an element once the page has been updated.
     */
    private function focus(string $id): void
    {
        $this->js("document.getElementById('{$id}')?.focus()");
    }

    /**
     * The programs, each with its live tokens.
     *
     * @return Collection<int, Program>
     */
    #[Computed]
    public function programs(): Collection
    {
        return Program::query()
            ->with(['tokens' => fn ($tokens) => app(RevokeProgramToken::class)->onlyLive($tokens)])
            ->orderBy('name')
            ->orderBy('id')
            ->get();
    }
};
?>

<section class="space-y-6" aria-labelledby="programs">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <flux:heading id="programs" level="2" size="lg">{{ __('Programs') }}</flux:heading>
        <flux:button wire:click="openProgram" id="add-program" size="sm" icon="plus">{{ __('Add program') }}</flux:button>
    </div>

    @if ($this->programs->isEmpty())
        <flux:text>{{ __('No programs yet.') }}</flux:text>
    @endif

    @foreach ($this->programs as $program)
        <div wire:key="program-{{ $program->id }}" id="program-{{ $program->id }}" class="space-y-2" wire:loading.class="opacity-60" wire:target="revokeToken">
            <div class="flex flex-wrap items-center justify-between gap-4">
                <flux:heading level="3" class="min-w-0 wrap-anywhere">{{ $program->name }}</flux:heading>
                <flux:button wire:click="openToken({{ $program->id }})" id="add-token-{{ $program->id }}" size="sm" variant="ghost" aria-label="{{ __('Create a token for :program', ['program' => $program->name]) }}">{{ __('Create token') }}</flux:button>
            </div>

            @if ($program->tokens->isEmpty())
                <flux:text>{{ __('No tokens, so it can\'t connect.') }}</flux:text>
            @else
                <flux:table>
                    <flux:table.columns>
                        <flux:table.column>{{ __('Token') }}</flux:table.column>
                        <flux:table.column>{{ __('Last used') }}</flux:table.column>
                        <flux:table.column>{{ __('Runs out') }}</flux:table.column>
                        {{-- Relative, or this text is placed outside the table's own scrolling and widens the page. --}}
                        <flux:table.column class="relative"><span class="sr-only">{{ __('Actions') }}</span></flux:table.column>
                    </flux:table.columns>

                    <flux:table.rows>
                        @foreach ($program->tokens as $token)
                            <flux:table.row :key="'token-'.$token->id">
                                <flux:table.cell variant="strong" class="min-w-40 whitespace-normal! wrap-anywhere">{{ $token->name }}</flux:table.cell>
                                <flux:table.cell>
                                    @if ($token->last_used_at === null)
                                        {{ __('Never') }}
                                    @else
                                        <x-time-ago :time="$token->last_used_at" />
                                    @endif
                                </flux:table.cell>
                                <flux:table.cell><x-time-ago :time="$token->expires_at" /></flux:table.cell>
                                <flux:table.cell>
                                    <div class="flex justify-end">
                                        <flux:button
                                            wire:click="revokeToken({{ $program->id }}, '{{ $token->id }}')"
                                            wire:confirm="{{ __('Revoke :program\'s token :token? Anything using it will stop working at once.', ['program' => $program->name, 'token' => $token->name]) }}"
                                            size="sm"
                                            variant="ghost"
                                            aria-label="{{ __('Revoke :program\'s token :token', ['program' => $program->name, 'token' => $token->name]) }}"
                                        >{{ __('Revoke') }}</flux:button>
                                    </div>
                                </flux:table.cell>
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>
            @endif
        </div>
    @endforeach

    <flux:modal name="program" class="w-full max-w-lg">
        <form wire:submit="addProgram" class="space-y-6">
            @if ($box === 'program')
                <flux:heading size="lg">{{ __('Add a program') }}</flux:heading>

                <flux:input wire:model="name" id="program-name" :label="__('Name')" :description="__('What it does in Hub is shown under this name, and it can\'t be changed here.')" autocomplete="off" autofocus />

                {{-- Not a submit button, for the reason in x-duplicate-fields. --}}
                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button wire:click="addProgram" variant="primary">{{ __('Add program') }}</flux:button>
                </div>
            @endif
        </form>
    </flux:modal>

    {{-- A click outside doesn't close it, since the token can't be shown again. --}}
    <flux:modal name="token" class="w-full max-w-lg" :dismissible="false">
        @if ($box === 'token')
            <div
                wire:key="token-box-{{ $opened }}"
                x-data="programToken(@js(__('Something went wrong, so there\'s no token to show. Reload the page: if one with this name is listed, revoke it, then make another.')))"
            >
                <div x-show="! shown">
                    @if ($tokenMade)
                        {{-- Behind the token, and what's left if the box is ever open once it's gone. --}}
                        <div wire:key="token-made" class="space-y-6">
                            <flux:heading size="lg">{{ __('The token has been made') }}</flux:heading>
                            <flux:text>{{ __('It was shown once, and can\'t be shown again. If you don\'t have it, revoke it and make another.') }}</flux:text>

                            <div class="flex justify-end">
                                <flux:modal.close>
                                    <flux:button>{{ __('Close') }}</flux:button>
                                </flux:modal.close>
                            </div>
                        </div>
                    @else
                        <form wire:key="token-form" x-on:submit.prevent="make()" x-bind:class="running && 'opacity-60'" class="space-y-6">
                            <flux:heading size="lg" class="wrap-anywhere">{{ __('Create a token for :program', ['program' => $this->programs->firstWhere('id', $programId)?->name]) }}</flux:heading>

                            <flux:input wire:model="tokenName" id="token-name" :label="__('Name')" :description="__('What will use it, such as “Mac mini runner”.')" autocomplete="off" autofocus />

                            {{-- Always there, so that what's put in it is read aloud. --}}
                            <p role="status" x-text="failure" class="text-sm text-red-600 dark:text-red-400"></p>

                            {{-- Not a submit button, for the reason in x-duplicate-fields. --}}
                            <div class="flex justify-end gap-2">
                                <flux:modal.close>
                                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                                </flux:modal.close>

                                <flux:button x-on:click="make()" id="create-token" variant="primary">{{ __('Create token') }}</flux:button>
                            </div>
                        </form>
                    @endif
                </div>

                {{-- Left alone by updates, which would take the token away. The server never has it here. It's shown with
                     `hidden`, because x-show waits a moment, and the focus can't go to what isn't shown yet. --}}
                <div wire:ignore data-token hidden class="space-y-6">
                    <div class="space-y-2">
                        <flux:heading id="token-heading" size="lg" tabindex="-1">{{ __('Copy the token now') }}</flux:heading>
                        <flux:text>{{ __("It won't be shown again. It lasts a year.") }}</flux:text>
                    </div>

                    <x-copy-button text="" :label="__('Copy token')" :failed="__('Couldn\'t copy. The token is selected, so press Cmd+C or Ctrl+C.')" />

                    <div class="flex justify-end">
                        <flux:modal.close>
                            <flux:button id="token-done" variant="primary">{{ __('Done') }}</flux:button>
                        </flux:modal.close>
                    </div>
                </div>
            </div>
        @endif
    </flux:modal>
</section>
