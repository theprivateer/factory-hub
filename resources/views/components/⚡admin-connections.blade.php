<?php

use App\Actions\Connections\Connection;
use App\Actions\Connections\ListConnections;
use App\Actions\Connections\RevokeConnection;
use App\Models\User;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * What people have connected to Hub, such as Claude, for an admin to revoke.
 *
 * What the browser sends is untrusted. The methods take anything, and use only a connection that's listed.
 */
new class extends Component
{
    /**
     * Before anything else, on the first render and on every request after it, so an admin who's been made a member can do
     * nothing more on a page they still have open.
     */
    public function boot(): void
    {
        Gate::authorize('admin');
    }

    /**
     * Someone was renamed or removed. Coming here is enough to list the connections again.
     */
    #[On('people-changed')]
    public function peopleChanged(): void {}

    /**
     * End a connection. One that has already ended needs no message: its row goes.
     */
    public function revoke(mixed $personId = null, mixed $clientId = null): void
    {
        $connection = $this->connections->first(
            fn (Connection $connection): bool => $connection->personId === $personId && $connection->clientId === $clientId,
        );
        $person = $connection === null ? null : User::query()->find($connection->personId);

        if ($connection !== null && $person !== null) {
            app(RevokeConnection::class)->handle($person, $connection->clientId);

            Flux::toast(variant: 'success', text: __(":person's connection to :client revoked.", [
                'person' => $connection->personName,
                'client' => $connection->clientName,
            ]));
        }

        // The button pressed goes with its row, and there may be no others.
        $this->js("document.getElementById('connections')?.focus()");

        unset($this->connections);
    }

    /**
     * @return Collection<int, Connection>
     */
    #[Computed]
    public function connections(): Collection
    {
        return app(ListConnections::class)->handle();
    }
};
?>

<section class="space-y-4" aria-labelledby="connections">
    <flux:heading id="connections" level="2" size="lg" tabindex="-1">{{ __('Connections') }}</flux:heading>

    @if ($this->connections->isEmpty())
        <flux:text>{{ __('Nobody has connected an MCP client yet.') }}</flux:text>
    @else
        <div wire:loading.class="opacity-60" wire:target="revoke">
            <flux:table>
                <flux:table.columns>
                    <flux:table.column>{{ __('Person') }}</flux:table.column>
                    <flux:table.column>{{ __('Client') }}</flux:table.column>
                    <flux:table.column>{{ __('First connected') }}</flux:table.column>
                    <flux:table.column>{{ __('Last used') }}</flux:table.column>
                    {{-- Relative, or this text is placed outside the table's own scrolling and widens the page. --}}
                    <flux:table.column class="relative"><span class="sr-only">{{ __('Actions') }}</span></flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($this->connections as $connection)
                        <flux:table.row :key="'connection-'.$connection->personId.'-'.$connection->clientId">
                            <flux:table.cell variant="strong" class="min-w-40 whitespace-normal! wrap-anywhere">{{ $connection->personName }}</flux:table.cell>
                            <flux:table.cell class="min-w-40 whitespace-normal! wrap-anywhere">{{ $connection->clientName }}</flux:table.cell>
                            <flux:table.cell><x-time-ago :time="$connection->connectedAt" /></flux:table.cell>
                            <flux:table.cell>
                                @if ($connection->lastUsedAt === null)
                                    {{ __('Never') }}
                                @else
                                    <x-time-ago :time="$connection->lastUsedAt" />
                                @endif
                            </flux:table.cell>
                            <flux:table.cell>
                                <div class="flex justify-end">
                                    <flux:button
                                        wire:click="revoke({{ $connection->personId }}, '{{ $connection->clientId }}')"
                                        wire:confirm="{{ __('Revoke :person\'s connection to :client? It will stop working at once, and they will have to approve it to connect again.', ['person' => $connection->personName, 'client' => $connection->clientName]) }}"
                                        size="sm"
                                        variant="ghost"
                                        aria-label="{{ __('Revoke :person\'s connection to :client', ['person' => $connection->personName, 'client' => $connection->clientName]) }}"
                                    >{{ __('Revoke') }}</flux:button>
                                </div>
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        </div>
    @endif
</section>
