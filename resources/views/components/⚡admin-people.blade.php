<?php

use App\Actions\People\AddPerson;
use App\Actions\People\RemovePerson;
use App\Actions\People\UpdatePerson;
use App\Enums\Role;
use App\Models\User;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The people in Hub, for an admin to add, change and remove. One box does for adding and changing.
 *
 * What the browser sends is untrusted. The methods take anything, and use only a value that's one of those the page
 * offers.
 */
new class extends Component
{
    /**
     * The properties the browser sets. They have no types and are cleaned before they're used.
     */
    private const array TEXTS = ['name', 'email'];

    /**
     * The element that takes the focus when a field is refused, in the order they're in the box.
     */
    private const array FIELDS = [
        'name' => 'person-name',
        'email' => 'person-email',
        'role' => 'person-role',
    ];

    /**
     * Whether the box has been opened. One closed with Escape or Cancel counts until it's opened again.
     */
    #[Locked]
    public bool $boxOpen = false;

    /**
     * The person being changed, or null when one is being added.
     */
    #[Locked]
    public ?int $personId = null;

    #[Locked]
    public Role $role = Role::Member;

    /**
     * @var string
     */
    public $name = '';

    /**
     * @var string
     */
    public $email = '';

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

    public function openAdd(): void
    {
        $this->emptyBox();
        $this->openBox();
    }

    public function openEdit(mixed $personId = null): void
    {
        $person = $this->listed($personId);

        if ($person === null) {
            return;
        }

        $this->emptyBox();
        $this->personId = $person->id;
        $this->name = $person->name;
        $this->email = $person->email;
        $this->role = $person->role;
        $this->openBox();
    }

    /**
     * Its content arrives before it opens, so `autofocus` says where the focus starts. The browser puts the focus back on
     * the button that opened it when it closes.
     */
    private function openBox(): void
    {
        $this->boxOpen = true;
        $this->modal('person')->show();
    }

    private function closeBox(): void
    {
        $this->modal('person')->close();
        $this->emptyBox();
    }

    private function emptyBox(): void
    {
        $this->reset('boxOpen', 'personId', 'name', 'email', 'role');
        $this->resetValidation();
    }

    public function chooseRole(mixed $role = null): void
    {
        $role = is_string($role) ? Role::tryFrom($role) : null;

        if ($role !== null && $this->boxOpen) {
            $this->role = $role;
            $this->resetValidation('role');
        }
    }

    /**
     * Add or change the person in the box. What's refused is left to show there. The second press of a double click finds
     * the box closed.
     */
    public function save(): void
    {
        if (! $this->boxOpen) {
            return;
        }

        $this->resetValidation();

        $person = $this->listed($this->personId);

        if ($this->personId !== null && $person === null) {
            $this->closeForMissing(__("That person isn't in Hub any more."));

            return;
        }

        try {
            $saved = $person === null
                ? app(AddPerson::class)->handle($this->name, $this->email, $this->role)
                : app(UpdatePerson::class)->handle(auth()->user(), $person, $this->name, $this->email, $this->role);
        } catch (ValidationException $e) {
            if (isset($e->errors()['person'])) {
                $this->closeForMissing($e->errors()['person'][0]);
            } else {
                $this->refuse($e->errors());
            }

            return;
        }

        Flux::toast(variant: 'success', text: $person === null
            ? __(':person added.', ['person' => $saved->name])
            : __(':person saved.', ['person' => $saved->name]));

        $this->closeBox();
        $this->refreshLists();
    }

    /**
     * The row whose button opened the box has gone too, so the focus goes to Add. That waits for the box to close, because
     * nothing outside an open one can take it.
     */
    private function closeForMissing(string $message): void
    {
        Flux::toast(variant: 'warning', text: $message);
        $this->closeBox();
        $this->refreshLists();
        $this->js("setTimeout(() => document.getElementById('add-person')?.focus())");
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

        if ($first !== null) {
            $this->focus(self::FIELDS[$first]);
        }
    }

    /**
     * Remove a person. One who has already gone needs no message: their row goes. A refusal says why, and the row stays
     * with the focus on its button.
     */
    public function remove(mixed $personId = null): void
    {
        $person = $this->listed($personId);

        if ($person !== null) {
            try {
                app(RemovePerson::class)->handle(auth()->user(), $person);
            } catch (ValidationException $e) {
                Flux::toast(variant: 'warning', text: $e->errors()['person'][0]);

                return;
            }

            Flux::toast(variant: 'success', text: __(':person removed.', ['person' => $person->name]));
        }

        // The button pressed goes with its row, so the focus moves to one that's always there.
        $this->focus('add-person');
        $this->refreshLists();
    }

    /**
     * The connections are listed with their people's names, in a component of their own.
     */
    private function refreshLists(): void
    {
        unset($this->people);
        $this->dispatch('people-changed');
    }

    private function listed(mixed $personId): ?User
    {
        return $this->people->first(fn (User $person): bool => $person->id === $personId);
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
};
?>

<section class="space-y-4" aria-labelledby="people">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <flux:heading id="people" level="2" size="lg">{{ __('People') }}</flux:heading>
        <flux:button wire:click="openAdd" id="add-person" size="sm" icon="plus">{{ __('Add person') }}</flux:button>
    </div>

    <div wire:loading.class="opacity-60" wire:target="save, remove">
        <flux:table>
            <flux:table.columns>
                <flux:table.column>{{ __('Name') }}</flux:table.column>
                <flux:table.column>{{ __('Email') }}</flux:table.column>
                <flux:table.column>{{ __('Role') }}</flux:table.column>
                <flux:table.column>{{ __('Last signed in') }}</flux:table.column>
                {{-- Relative, or this text is placed outside the table's own scrolling and widens the page. --}}
                <flux:table.column class="relative"><span class="sr-only">{{ __('Actions') }}</span></flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @foreach ($this->people as $person)
                    <flux:table.row :key="'person-'.$person->id">
                        <flux:table.cell variant="strong" class="min-w-40 whitespace-normal! wrap-anywhere">
                            {{ $person->name }}

                            @if ($person->is(auth()->user()))
                                <span class="font-normal text-zinc-500 dark:text-zinc-400">{{ __('(you)') }}</span>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell class="min-w-48 whitespace-normal! wrap-anywhere">{{ $person->email }}</flux:table.cell>
                        <flux:table.cell>{{ $person->role->label() }}</flux:table.cell>
                        <flux:table.cell>
                            @if ($person->last_signed_in_at === null)
                                {{ __('Never') }}
                            @else
                                <x-time-ago :time="$person->last_signed_in_at" />
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>
                            <div class="flex justify-end gap-2">
                                <flux:button wire:click="openEdit({{ $person->id }})" id="edit-person-{{ $person->id }}" size="sm" variant="ghost" aria-label="{{ __('Edit :person', ['person' => $person->name]) }}">{{ __('Edit') }}</flux:button>
                                <flux:button
                                    wire:click="remove({{ $person->id }})"
                                    wire:confirm="{{ __('Remove :person from Hub? They will be signed out, and anything they have connected will stop working.', ['person' => $person->name]) }}"
                                    id="remove-person-{{ $person->id }}"
                                    size="sm"
                                    variant="ghost"
                                    aria-label="{{ __('Remove :person', ['person' => $person->name]) }}"
                                >{{ __('Remove') }}</flux:button>
                            </div>
                        </flux:table.cell>
                    </flux:table.row>
                @endforeach
            </flux:table.rows>
        </flux:table>
    </div>

    <flux:modal name="person" class="w-full max-w-lg">
        <form wire:submit="save" class="space-y-6">
            @if ($boxOpen)
                <flux:heading size="lg">{{ $personId === null ? __('Add a person') : __('Edit person') }}</flux:heading>

                {{-- A browser only submits a form from Enter by itself when it has a submit button or a single field. An input
                     method also uses Enter, to accept what it offers. --}}
                @php($enter = 'if (! $event.isComposing) { $event.preventDefault(); $wire.save() }')

                <flux:input wire:model="name" id="person-name" :label="__('Name')" autocomplete="off" autofocus x-on:keydown.enter="{{ $enter }}" />

                <flux:input wire:model="email" id="person-email" type="email" :label="__('Email')" :description="__('They sign in with links sent to this address.')" autocomplete="off" x-on:keydown.enter="{{ $enter }}" />

                <div class="space-y-2">
                    <flux:label>{{ __('Role') }}</flux:label>

                    @if ($personId === auth()->user()->id)
                        <flux:text id="person-role" tabindex="-1">{{ __(":role. You can't change your own role: another admin has to.", ['role' => $role->label()]) }}</flux:text>
                    @else
                        <x-field-menu id="person-role" :name="__('Role')" :value="$role->label()">
                            @foreach (Role::cases() as $option)
                                <x-menu-choice wire:key="role-{{ $option->value }}" wire:click="chooseRole('{{ $option->value }}')" :chosen="$option === $role">{{ $option->label() }}</x-menu-choice>
                            @endforeach
                        </x-field-menu>
                        <flux:text>{{ __("Only an admin can open this page, or add people through an app they've connected. Everything else is the same for both.") }}</flux:text>
                    @endif

                    <flux:error name="role" />
                </div>

                {{-- Not a submit button, for the reason in x-duplicate-fields. --}}
                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button wire:click="save" variant="primary">{{ $personId === null ? __('Add person') : __('Save') }}</flux:button>
                </div>
            @endif
        </form>
    </flux:modal>
</section>
