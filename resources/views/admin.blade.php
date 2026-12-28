<x-layouts::app :title="__('Admin')">
    {{-- Each section is a component of its own, and checks for itself that it's an admin's. --}}
    <div class="space-y-12">
        <flux:heading size="xl" level="1">{{ __('Admin') }}</flux:heading>

        <livewire:admin-people />
        <livewire:admin-programs />
        <livewire:admin-connections />
    </div>
</x-layouts::app>
