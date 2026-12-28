@props(['autofocus' => false])

{{-- An initiative's name and summary, for the slot of the x-markdown-editor its description is written in. The Livewire
     component has them in the properties `name` and `summary`, which the editor's `also` names.

     Enter goes on to the description, so that it can't save by accident. An input method also uses it, to accept what it
     offers. --}}
@php($enter = 'if (! $event.isComposing) { $event.preventDefault(); focusFirst($refs.box, $refs.write) }')

<flux:input
    wire:model="name"
    id="initiative-name"
    :label="__('Name')"
    autocomplete="off"
    :$autofocus
    x-bind:readonly="readOnly()"
    x-on:keydown.enter="{{ $enter }}"
/>

<flux:input
    wire:model="summary"
    id="initiative-summary"
    :label="__('Summary')"
    autocomplete="off"
    x-bind:readonly="readOnly()"
    x-on:keydown.enter="{{ $enter }}"
/>
