@props(['for', 'free' => [], 'previewing' => false])

{{-- Uploads files into a box for writing Markdown: with this button, or pasted or dropped on the box (`fileUploads` in
     uploads.js). A placeholder holds each file's place in the text until its Markdown can go there, and saving waits for it.

     It goes after the box, not round it, and finds it by the id in `for`. `free` names the actions of the Livewire component
     it's in that don't save the text, so they needn't wait. What's in the slot goes beside the button.

     The lines and messages are Alpine's, so updates leave them alone. --}}
<div
    x-data="fileUploads(@js([
        'target' => $for,
        'free' => $free,
        'urls' => [
            'start' => route('uploads.start', absolute: false),
            'finish' => route('uploads.finish', '__id__', absolute: false),
        ],
        'maxBytes' => \App\Models\Upload::MAX_BYTES,
        'messages' => [
            'waiting' => __('Waiting'),
            'started' => __('Uploading :name.'),
            'startedMany' => __('Uploading :count files.'),
            'finished' => __(':name was uploaded.'),
            'held' => __("Not saved yet: :name is still uploading. Press the button again when it's done."),
            'heldMany' => __("Not saved yet: :count files are still uploading. Press the button again when they're done."),
            'arrived' => __('Uploaded. You can save now.'),
            'ready' => __('You can save now.'),
            'insecure' => __("Files can't be uploaded from this address, because it isn't https."),
            'notUploaded' => __(":name wasn't uploaded."),
            'size' => __('A file has to be between 1 byte and :limit MB.', ['limit' => \App\Models\Upload::MAX_BYTES / 1024 / 1024]),
            'folder' => __("Folders can't be uploaded."),
            'unreadable' => __("It couldn't be read."),
            'serverLimit' => __("The server refused it because it's too large."),
            'linkRefused' => __('The upload link had expired or was refused. Try again.'),
            'connection' => __('The connection failed. Try again.'),
            'storageRefused' => __('The storage refused it (:status). Try again.'),
            'notWhole' => __("It didn't arrive whole. Try again."),
            'signedOut' => __("You've been signed out. Your text is still here. Sign in in another tab, then try again."),
            'expired' => __('This page is too old. Copy your text, then reload the page.'),
            'failed' => __('Something went wrong. Try again.'),
        ],
    ]))"
    {{ $attributes->class('space-y-2') }}
>
    <div class="{{ $previewing ? 'hidden' : 'flex flex-wrap items-center justify-between gap-2' }}">
        <flux:button x-on:click="choose()" icon="paper-clip" size="sm" variant="ghost">{{ __('Attach files') }}</flux:button>

        {{ $slot }}
    </div>

    <div wire:ignore class="space-y-2">
        <input
            type="file"
            x-ref="files"
            x-on:change="chosen()"
            multiple
            accept=".{{ implode(',.', array_keys(\App\Models\Upload::TYPES)) }}"
            aria-label="{{ __('Files to attach') }}"
            tabindex="-1"
            hidden
        >

        {{-- Both are on the page from the start, so that screen readers announce what's put in them. --}}
        <div role="alert" x-ref="notice" class="scroll-my-4">
            <p x-text="notice" class="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm wrap-anywhere text-amber-950 empty:hidden dark:border-amber-700 dark:bg-amber-950 dark:text-amber-100"></p>
        </div>

        <p role="status" x-text="status" class="sr-only"></p>

        <template x-for="line in lines" x-bind:key="line.id">
            <div x-bind:data-upload="line.id" class="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm">
                <p
                    x-text="line.failure || line.name"
                    x-bind:class="line.failure ? 'text-red-700 dark:text-red-300' : 'text-zinc-700 dark:text-zinc-200'"
                    class="min-w-0 wrap-anywhere"
                ></p>
                <p x-show="! line.failure" x-text="line.progress" class="text-zinc-500 tabular-nums dark:text-zinc-400"></p>

                <div class="flex gap-1">
                    <flux:button x-show="! line.failure" x-on:click="cancel(line)" x-bind:aria-label="`{{ __('Cancel') }} ${line.name}`" size="xs" variant="ghost">{{ __('Cancel') }}</flux:button>
                    <flux:button x-show="line.failure && line.again" x-on:click="again(line)" x-bind:aria-label="`{{ __('Try again') }}: ${line.name}`" size="xs">{{ __('Try again') }}</flux:button>
                    <flux:button x-show="line.failure" x-on:click="dismiss(line)" x-bind:aria-label="`{{ __('Dismiss') }} ${line.name}`" size="xs" variant="ghost">{{ __('Dismiss') }}</flux:button>
                </div>
            </div>
        </template>
    </div>
</div>
