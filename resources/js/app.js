import { sendOnce } from './send-once.js';
import { fileUploads } from './uploads.js';

/**
 * Copy text without the clipboard API, by selecting it in a hidden field. Gives whether it worked. With a box open, the
 * field goes in it, because nothing outside an open box can be selected.
 */
function copyWithField(text) {
    const field = document.createElement('textarea');

    field.value = text;
    field.readOnly = true;
    field.setAttribute('aria-hidden', 'true');
    field.style.cssText = 'position: fixed; top: 0; left: 0; opacity: 0;';
    (document.querySelector('dialog:modal') ?? document.body).append(field);
    field.select();

    try {
        return document.execCommand('copy');
    } catch {
        return false;
    } finally {
        field.remove();
    }
}

/**
 * Browsers offer the clipboard API only on https and localhost, and it can refuse.
 */
async function copyText(text) {
    try {
        await navigator.clipboard.writeText(text);

        return true;
    } catch {
        return copyWithField(text);
    }
}

/**
 * Text as Issue::normaliseDescription() compares it: `\n` line endings, no null bytes, and the ends trimmed of what
 * PHP's trim() takes off. JavaScript's own trim() takes off more.
 */
function normaliseText(text) {
    const tidied = String(text ?? '').replace(/\r\n?/g, '\n').replaceAll('\0', '');
    const isSpace = (at) => ' \t\n\v'.includes(tidied[at]);
    let start = 0;
    let end = tidied.length;

    while (start < end && isSpace(start)) {
        start++;
    }

    while (end > start && isSpace(end - 1)) {
        end--;
    }

    return tidied.slice(start, end);
}

/**
 * Asks before Back or Forward leaves text that isn't saved, for whichever editors are open. With none open it does
 * nothing.
 *
 * It has to hear `popstate` before Livewire does. Livewire swaps the page at once, and even when it's told to stay, it
 * marks the other page as the current one in its cache. Listeners on `window` can run in the order they were added,
 * whatever `capture` says, so this one is added as this file runs. This file is a module, so it runs once the page is
 * parsed and before DOMContentLoaded, which is when Livewire starts and adds its own. wire:navigate keeps both.
 */
function watchBackAndForward() {
    const editors = new Set();
    let place = null; // The address and history state of the page the editors are on.

    window.addEventListener('popstate', (event) => {
        if (editors.size === 0) {
            return;
        }

        const unsaved = [...editors].find((editor) => editor.unsaved());

        // The browser has changed the address by now. This is the same page, such as from a link to a heading on it, so
        // nothing is left and there's nothing to ask. But Livewire can load the page again here, after a reload for one,
        // which would lose the text. A link to a heading makes an entry with no state, and Livewire's stays as it was.
        if (window.location.href.split('#')[0] === place.url.split('#')[0]) {
            place = { url: window.location.href, state: window.history.state ?? place.state };

            if (unsaved) {
                event.stopImmediatePropagation();
            }

            return;
        }

        // Livewire leaves the page as it is without a snapshotIdx.
        if (!unsaved || !event.state?.alpine?.snapshotIdx || window.confirm(unsaved.question)) {
            return;
        }

        event.stopImmediatePropagation();

        // Without a snapshotIdx, Livewire would ignore this entry when someone comes back to it. One that isn't in its
        // cache makes it load the page.
        const state = place.state?.alpine?.snapshotIdx
            ? place.state
            : { alpine: { snapshotIdx: `${place.url}-${Math.random()}`, url: place.url } };

        window.history.pushState(state, '', place.url);
        place = { url: place.url, state };
        unsaved.focus();
    });

    return {
        /** Give the function to call when the editor goes. */
        open(editor) {
            place = { url: window.location.href, state: window.history.state };
            editors.add(editor);

            return () => editors.delete(editor);
        },
    };
}

// wire:navigate runs this file again when a new build has renamed it. The first listener is the one ahead of Livewire's.
window.backAndForward ??= watchBackAndForward();

sendOnce();

document.addEventListener('alpine:init', () => {
    // <x-markdown-editor>. It keeps what's typed from being lost: by closing the box, by leaving the page, or by a save
    // that can't be made.
    window.Alpine.data('markdownEditor', ({ model, also = [], free = ['write', 'preview'], closable = true, signInUrl, messages }) => ({
        original: {}, // Each text as it was opened, or null when that isn't known, so that any text counts as unsaved.
        failure: '',
        asking: false,
        running: 0,
        askedFrom: null,
        stops: [],

        init() {
            // This runs again when Back brings the page from Livewire's cache, with the text the server last had, which
            // may already have been changed.
            const changed = this.$root.dataset.changed === 'true';

            [model, ...also].forEach((name) => {
                this.original[name] = changed ? null : normaliseText(this.$wire[name]);
            });
            this.guardLeaving();
            this.watchRequests();

            // The page was left before it could take the box away, so ask it to again.
            if (closable && this.$wire.closed === true) {
                this.$wire.discard();
            }
        },

        destroy() {
            this.stops.forEach((stop) => stop());
        },

        unsaved() {
            return this.$wire.closed !== true && [model, ...also].some((name) => normaliseText(this.$wire[name]) !== this.original[name]);
        },

        // While the text is being sent, and once the server is done with it, typing would be lost.
        readOnly() {
            return this.running > 0 || this.$wire.closed === true;
        },

        guardLeaving() {
            const listen = (target, name, listener) => {
                target.addEventListener(name, listener);
                this.stops.push(() => target.removeEventListener(name, listener));
            };

            listen(window, 'beforeunload', (event) => {
                if (this.unsaved()) {
                    event.preventDefault();
                    event.returnValue = '';
                }
            });

            // Links. Back and Forward send this too, but only after watchBackAndForward() has asked.
            listen(document, 'livewire:navigate', (event) => {
                if (!event.detail.history && this.unsaved() && !window.confirm(messages.leave)) {
                    event.preventDefault();
                }
            });

            this.stops.push(window.backAndForward.open({
                question: messages.leave,
                unsaved: () => this.unsaved(),
                focus: () => this.focusFirst(this.$refs.box, this.$refs.write),
            }));
        },

        watchRequests() {
            this.stops.push(
                this.$wire.intercept(({ action, onFinish }) => {
                    // Cancelled already, such as for a file still uploading, it won't finish.
                    if (action.isCancelled() || free.includes(action.name)) {
                        return;
                    }

                    this.running++;
                    onFinish(() => this.running--);
                }),
                this.$wire.interceptRequest(({ request, onSend, onError, onFailure, onRedirect }) => {
                    onSend(() => {
                        this.failure = '';
                    });

                    onError(({ response, preventDefault }) => {
                        preventDefault();
                        this.fail(response.status === 419 ? messages.expired : messages.failed);
                    });

                    onFailure(() => {
                        this.fail(messages.failed);
                    });

                    onRedirect(({ url, preventDefault }) => {
                        if (new URL(url).pathname !== new URL(signInUrl).pathname) {
                            return;
                        }

                        preventDefault();
                        // Livewire would otherwise wait for this request for good, and never send another.
                        request.cancel();
                        this.fail(messages.signedOut);
                    });
                }),
            );
        },

        fail(message) {
            this.failure = message;

            // The button pressed is somewhere else on the page, and can be a screen away. The message has its text by the
            // next tick, and that alone shows it.
            this.$nextTick(() => this.$refs.failure.scrollIntoView({ block: 'nearest' }));
        },

        escape(event) {
            // Escape also closes the list of characters an input method offers.
            if (event.isComposing) {
                return;
            }

            event.preventDefault();

            if (this.asking) {
                this.keep();
            } else {
                this.cancel();
            }
        },

        cancel() {
            if (this.readOnly()) {
                return;
            }

            if (!this.unsaved()) {
                this.$wire.discard();

                return;
            }

            this.askedFrom = document.activeElement;
            this.asking = true;
            this.$nextTick(() => this.$refs.keep.focus());
        },

        keep() {
            this.asking = false;
            this.$nextTick(() => this.focusFirst(this.askedFrom, this.$refs.box, this.$refs.write));
        },

        // The second click of a double click on Cancel can land here once the question has moved the page.
        discard(clicks) {
            if (clicks > 1 || this.readOnly()) {
                return;
            }

            this.$wire.discard();
        },

        focusFirst(...elements) {
            elements.find((element) => element && this.$root.contains(element) && element.getClientRects().length > 0)?.focus();
        },
    }));

    // <x-file-uploads>
    window.Alpine.data('fileUploads', fileUploads);

    // The box in Admin that a program's token is made and shown in, once. The token goes straight from the server's answer
    // onto the page. It isn't kept in this data, or in a property of Livewire's, which both outlive the box.
    window.Alpine.data('programToken', (failed) => {
        let dialog = null;
        let pane = null;
        let code = null;

        return {
            shown: false,
            running: false,
            failure: '',
            stops: [],

            init() {
                dialog = this.$root.closest('dialog');
                pane = this.$root.querySelector('[data-token]');
                code = pane.querySelector('code');

                const listen = (target, name, listener) => {
                    target.addEventListener(name, listener);
                    this.stops.push(() => target.removeEventListener(name, listener));
                };

                listen(dialog, 'close', () => this.empty());
                listen(window, 'pagehide', () => {
                    this.empty();
                    dialog.close();
                });

                // Livewire copies the page for Back straight after this, before Alpine would have changed it. The box is
                // only marked, to be closed when the page comes back: Flux unlocks the page's scrolling a moment after a
                // box closes, so one closed here would be copied with the page still locked.
                listen(document, 'livewire:navigating', () => {
                    this.empty();
                    this.$root.toggleAttribute('data-left', true);
                });

                // Back and Forward between places on this page copy it too, with only this event first.
                listen(document, 'livewire:navigate', (event) => {
                    if (event.detail.history) {
                        this.empty();
                    }
                });

                // Open, it would have nothing to show, and the focus outside it.
                if (this.$root.hasAttribute('data-left')) {
                    this.$root.removeAttribute('data-left');
                    dialog.close();
                }
            },

            destroy() {
                this.empty();
                this.stops.forEach((stop) => stop());
            },

            async make() {
                if (this.running || this.shown) {
                    return;
                }

                let token = null;

                this.running = true;
                this.failure = '';

                try {
                    token = await this.$wire.createToken();
                } catch {
                    this.failure = failed;
                } finally {
                    this.running = false;
                }

                // It was refused, and the reason is by the field.
                if (typeof token !== 'string') {
                    return;
                }

                // A box closed meanwhile, or opened again since, has nowhere to show it.
                if (code.isConnected && dialog.open) {
                    code.textContent = token;
                    pane.hidden = false;

                    // Before the form is hidden, so the focus is never on something that goes.
                    pane.querySelector('[tabindex="-1"]').focus();
                    this.shown = true;
                }

                // List it. This also replaces the answer with the token in it, which Livewire keeps until the next one.
                this.$wire.$refresh();
            },

            empty() {
                code.textContent = '';
                pane.hidden = true;
                this.shown = false;
            },
        };
    });

    // <x-copy-button>
    window.Alpine.data('copyButton', (messages) => ({
        copied: false,
        failed: false,
        message: '',
        timer: null,

        async copy(button) {
            clearTimeout(this.timer);
            this.message = '';

            const copied = await copyText(this.$refs.text.textContent.trim());

            // The hidden field takes the focus.
            button.focus({ preventScroll: true });

            this.copied = copied;
            this.failed = !copied;
            this.message = copied ? messages.copied : messages.failed;

            if (copied) {
                this.timer = setTimeout(() => {
                    this.copied = false;
                    this.message = '';
                }, 2000);
            } else {
                window.getSelection().selectAllChildren(this.$refs.text);
            }
        },

        destroy() {
            clearTimeout(this.timer);
        },
    }));
});
