@props(['chosen', 'groups', 'id' => null])

{{-- An issue's labels, and the menu they're chosen from. `chosen` is the ones it has, and `groups` is what
     ListLabelsToChoose gives. The page has the methods addLabel and removeLabel, which take a label's id. `id` goes to the
     menu's button. --}}
<div {{ $attributes->class('space-y-2') }}>
    <flux:text>{{ __('Labels') }}</flux:text>

    @if ($chosen->isNotEmpty())
        <div class="flex flex-wrap gap-1">
            @foreach ($chosen as $label)
                <x-issue-label :label="$label" wire:key="label-{{ $label->id }}" class="whitespace-normal! wrap-anywhere" />
            @endforeach
        </div>
    @endif

    <x-field-menu
        :$id
        :name="__('Labels')"
        :value="$chosen->isEmpty() ? __('No labels') : trans_choice(':count label|:count labels', $chosen->count())"
        keep-open
    >
        @foreach ($groups as $labels)
            <flux:menu.group wire:key="label-group-{{ $labels->first()->label_group_id ?? 'none' }}" :heading="$labels->first()->group->name ?? __('Other')">
                @foreach ($labels as $label)
                    <x-menu-choice
                        wire:key="choose-label-{{ $label->id }}"
                        wire:click="{{ $chosen->contains($label) ? 'removeLabel' : 'addLabel' }}({{ $label->id }})"
                        :chosen="$chosen->contains($label)"
                    >{{ $label->isRetired() ? __(':label (retired)', ['label' => $label->name]) : $label->name }}</x-menu-choice>
                @endforeach
            </flux:menu.group>
        @endforeach
    </x-field-menu>
</div>
