import { apply, clearOf, insert, isOnlyNames, move, pastedName, placesOf, tidy } from './placeholders.js';

/**
 * How many files are sent at once, on the whole page. Each is held in memory while it's hashed.
 */
const AT_ONCE = 3;

/**
 * Every upload started since the page was loaded, by the id in its placeholder, and the boxes on the page now. A
 * placeholder can be copied to another box, and Back can bring one back after its box has gone, so uploads are kept.
 *
 * An upload is waiting, sending, finished, failed or cancelled, and never changes again after the last three.
 */
const shared = (window.fileUploads ??= { uploads: new Map(), boxes: new Set() });

const allUploads = () => [...shared.uploads.values()];
const isUnderway = ({ state }) => state === 'waiting' || state === 'sending';

/**
 * End an upload, and have every box on the page swap its placeholder. Gives false if it had already ended.
 */
function settle(upload, state, markdown = null) {
    if (!isUnderway(upload)) {
        return false;
    }

    upload.state = state;
    upload.markdown = markdown;
    tellBoxes([upload]);

    return true;
}

function tellBoxes(uploads) {
    [...shared.boxes].forEach((box) => box.settled(uploads));
}

/**
 * Put values in a message. A function gives them, since a name can hold `$&`, which replace() would read as a pattern.
 */
function fill(message, values) {
    return message.replace(/:(name|count|status)\b/g, (placeholder, key) => String(values[key] ?? placeholder));
}

/**
 * Why a file wasn't uploaded. A final one would be refused again, so it can't be tried again.
 */
class Refusal extends Error {
    constructor(reason, final = false) {
        super(reason);
        this.final = final;
    }
}

/**
 * Ask Hub something, and give its answer. `refused` makes the refusal when it says the request is wrong.
 */
async function ask(url, body, { messages, signal, refused }) {
    // Read each time, because signing in again in another tab changes it.
    const token = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/)?.[1] ?? '';
    let response;

    try {
        response = await fetch(url, {
            method: 'POST',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(token) },
            body: JSON.stringify(body),
            signal,
        });
    } catch {
        throw new Refusal(messages.connection);
    }

    const answer = await response.json().catch(() => null);

    if (response.status === 401) {
        throw new Refusal(messages.signedOut);
    }

    if (response.status === 419) {
        throw new Refusal(messages.expired);
    }

    if (response.status === 422) {
        throw refused(answer);
    }

    if (!response.ok || answer === null) {
        throw new Refusal(messages.failed);
    }

    return answer;
}

async function hash(file, messages) {
    let bytes;

    try {
        bytes = await file.arrayBuffer();
    } catch {
        throw new Refusal(messages.unreadable);
    }

    // It has changed since it was chosen.
    if (bytes.byteLength !== file.size) {
        throw new Refusal(messages.unreadable);
    }

    const digest = await window.crypto.subtle.digest('SHA-256', bytes);

    return [...new Uint8Array(digest)].map((byte) => byte.toString(16).padStart(2, '0')).join('');
}

/**
 * Send the file to its storage. XMLHttpRequest, because fetch() can't say how much has gone.
 */
function put(file, { url, headers }, { messages, signal, progressed }) {
    return new Promise((resolve, reject) => {
        const request = new XMLHttpRequest();

        request.open('PUT', url);
        Object.entries(headers).forEach(([name, value]) => request.setRequestHeader(name, value));
        request.upload.addEventListener('progress', ({ lengthComputable, loaded, total }) => {
            if (lengthComputable) {
                progressed(Math.floor((loaded / total) * 100));
            }
        });
        request.addEventListener('load', () => {
            if (request.status >= 200 && request.status < 300) {
                resolve();
            } else if (request.status === 413) {
                reject(new Refusal(messages.serverLimit, true));
            } else if (request.status === 403 || request.status === 404) {
                reject(new Refusal(messages.linkRefused));
            } else {
                reject(new Refusal(fill(messages.storageRefused, { status: request.status })));
            }
        });
        ['error', 'abort', 'timeout'].forEach((name) => request.addEventListener(name, () => reject(new Refusal(messages.connection))));
        signal.addEventListener('abort', () => request.abort(), { once: true });

        // A slice has no type, so the browser adds no Content-Type of its own: one of JSON would have Laravel read a file
        // sent to a local disk into memory.
        request.send(file.slice());
    });
}

/**
 * Start, PUT and finish an upload, and give the Markdown Hub makes for it.
 */
async function send(file, name, { urls, messages, signal, progressed }) {
    const sha256 = await hash(file, messages);

    signal.throwIfAborted();

    const started = await ask(urls.start, { name, size: file.size, sha256 }, {
        messages,
        signal,
        refused: (answer) => new Refusal(Object.values(answer?.errors ?? {})[0]?.[0] ?? messages.failed, true),
    });

    signal.throwIfAborted();

    let { markdown } = started;

    // One uploaded before has nothing to send.
    if (typeof started.url === 'string') {
        await put(file, started, { messages, signal, progressed });
        signal.throwIfAborted();

        ({ markdown } = await ask(urls.finish.replace('__id__', () => encodeURIComponent(started.id)), {}, {
            messages,
            signal,
            refused: () => new Refusal(messages.notWhole),
        }));
    }

    if (typeof markdown !== 'string' || markdown === '') {
        throw new Refusal(messages.failed);
    }

    return markdown;
}

/**
 * Files as add() takes them.
 */
const asGiven = (files) => [...files].map((file) => ({ file, name: file.name, folder: false }));

/**
 * The files a paste or a drop holds. Read at once, because the browser empties it when the event is over.
 */
function filesIn(data) {
    const files = [...(data.items ?? [])].filter(({ kind }) => kind === 'file').map((item) => {
        const entry = item.webkitGetAsEntry?.();
        const file = item.getAsFile();

        return { file, name: file?.name ?? entry?.name ?? '', folder: entry?.isDirectory === true };
    }).filter(({ file, folder }) => file !== null || folder);

    return files.length > 0 ? files : asGiven(data.files);
}

const holdsFiles = ({ dataTransfer }) => dataTransfer?.types.includes('Files') === true;

/**
 * <x-file-uploads>. Files chosen, pasted or dropped are sent from here, and their Markdown goes into the box. A
 * placeholder holds each one's place meanwhile, and saving waits for it. What's typed is never moved or lost.
 */
export function fileUploads({ target, free, urls, maxBytes, messages }) {
    const work = new Map(); // The file of each line here, and what stops it being sent, by the line's id.
    const late = new Set(); // Uploads that ended while an input method was composing in the box.
    const said = [];
    let box = null;
    let used = false; // Whether the cursor in the box is where someone put it.
    let composing = false;
    let changing = false; // Whether the box is being changed from here, not typed in.
    let swaps = 0; // How many times ended uploads have changed the text.
    let telling = '';
    let gone = false;

    return {
        lines: [],
        notice: '',
        status: '',
        held: false,
        stops: [],

        init() {
            box = document.getElementById(target);
            used = document.activeElement === box;

            const onPage = { settled: (uploads) => this.settled(uploads) };

            shared.boxes.add(onPage);
            this.stops.push(() => shared.boxes.delete(onPage));

            this.watchBox();
            this.watchDrops();
            this.watchSaves();

            // Back can bring the box with a placeholder in it, of an upload that ended when the page was left. One this page
            // didn't make is left alone, since it could be someone's own text.
            this.$nextTick(() => gone || this.tidy());
        },

        destroy() {
            gone = true;
            this.stops.forEach((stop) => stop());
            box.removeAttribute('data-dropping');

            const left = this.lines.map(({ id }) => shared.uploads.get(id)).filter((upload) => upload && isUnderway(upload));

            left.forEach((upload) => {
                upload.state = 'cancelled';
                work.get(upload.id).controller.abort();
            });

            // Once the whole page has gone, if it's going, so that only a box that stays is changed.
            setTimeout(() => tellBoxes(left));
        },

        listen(element, name, listener, capture = false) {
            element.addEventListener(name, listener, { capture });
            this.stops.push(() => element.removeEventListener(name, listener, { capture }));
        },

        watchBox() {
            const composed = () => {
                if (composing) {
                    composing = false;
                    // The browser may not have put the text in yet.
                    setTimeout(() => gone || this.settled([]));
                }
            };

            this.listen(box, 'focus', () => {
                used = true;
            });
            this.listen(box, 'input', () => changing || this.release());
            this.listen(box, 'compositionstart', () => {
                composing = true;
            });
            this.listen(box, 'compositionend', composed);
            this.listen(box, 'blur', composed);
            this.listen(box, 'paste', (event) => this.paste(event));
        },

        watchDrops() {
            this.listen(box, 'dragover', (event) => {
                if (holdsFiles(event) && !this.isLocked()) {
                    event.preventDefault();
                    event.dataTransfer.dropEffect = 'copy';
                    box.setAttribute('data-dropping', '');
                }
            });
            this.listen(box, 'dragleave', () => box.removeAttribute('data-dropping'));
            this.listen(box, 'drop', (event) => {
                box.removeAttribute('data-dropping');

                if (holdsFiles(event) && !this.isLocked()) {
                    event.preventDefault();
                    this.add(filesIn(event.dataTransfer));
                }
            });

            // Anywhere else, the browser would open the file in place of the page, and the text would go with it.
            this.listen(window, 'dragover', (event) => {
                if (holdsFiles(event) && !event.defaultPrevented) {
                    event.preventDefault();
                    event.dataTransfer.dropEffect = 'none';
                }
            });
            this.listen(window, 'drop', (event) => {
                if (holdsFiles(event)) {
                    event.preventDefault();
                }
            });
        },

        watchSaves() {
            this.stops.push(this.$wire.intercept(({ action, onFinish }) => {
                if (action.isCancelled()) {
                    return;
                }

                this.tidy();

                if (free.includes(action.name)) {
                    const before = swaps;

                    // An upload that ended while a preview was on its way isn't in it.
                    onFinish(() => gone || swaps === before || this.redraw());
                } else if (this.hold()) {
                    action.cancel();
                    // Livewire puts an action off while another runs, and then sends it even if it has been cancelled.
                    action.fire = () => {};
                }
            }));

            // Livewire makes a form read-only when it's submitted, until an answer comes. So it's stopped before that.
            this.listen(document, 'submit', (event) => {
                if (event.target !== box.form) {
                    return;
                }

                this.tidy();

                if (this.hold()) {
                    event.preventDefault();
                    event.stopImmediatePropagation();
                }
            }, true);
        },

        // While the text is being sent, and once the server is done with it.
        isLocked() {
            return box.readOnly || box.disabled || this.$wire.closed === true;
        },

        choose() {
            if (!this.isLocked() && this.isSecure()) {
                this.$refs.files.click();
            }
        },

        chosen() {
            const files = asGiven(this.$refs.files.files);

            // So that the same file can be chosen again.
            this.$refs.files.value = '';
            this.add(files);
        },

        paste(event) {
            const files = event.clipboardData ? filesIn(event.clipboardData) : [];

            // Text wins: a copied table can come with a picture of itself.
            if (files.length === 0 || this.isLocked() || !isOnlyNames(event.clipboardData.getData('text/plain'), files.map(({ name }) => name))) {
                return;
            }

            event.preventDefault();
            this.add(files.map((file) => ({ ...file, name: pastedName(file.name, new Date()) })));
        },

        /**
         * Browsers hash only on https and local addresses.
         */
        isSecure() {
            if (window.crypto?.subtle) {
                return true;
            }

            this.tell(messages.insecure);

            return false;
        },

        add(files) {
            if (files.length === 0 || this.isLocked() || !this.isSecure()) {
                return;
            }

            const at = clearOf(box.value, used ? box.selectionEnd : box.value.length, allUploads());
            const batch = [];

            files.forEach(({ file, name, folder }) => {
                const id = this.newId();
                const line = { id, name, progress: messages.waiting, failure: '', again: false };

                if (folder || file.size < 1 || file.size > maxBytes) {
                    line.failure = this.failure(name, folder ? messages.folder : messages.size);
                    this.announce(line.failure);
                } else {
                    const upload = { id, name, state: 'waiting', markdown: null, batch };

                    batch.push(upload);
                    shared.uploads.set(id, upload);
                    work.set(id, { file, controller: new AbortController() });
                }

                this.lines.push(line);
            });

            if (batch.length === 0) {
                return;
            }

            const edit = insert(at, batch);

            this.focusBox();
            this.change(edit, at + edit.text.length);
            this.announce(fill(batch.length === 1 ? messages.started : messages.startedMany, { name: batch[0].name, count: batch.length }));
            this.redraw();
            this.next();
        },

        newId() {
            let id;

            do {
                id = Math.random().toString(36).slice(2, 8).padEnd(6, '0');
            } while (shared.uploads.has(id) || work.has(id) || box.value.includes(id));

            return id;
        },

        next() {
            this.lines.forEach((line) => {
                const upload = shared.uploads.get(line.id);

                if (upload?.state === 'waiting' && allUploads().filter(({ state }) => state === 'sending').length < AT_ONCE) {
                    this.send(line, upload);
                }
            });
        },

        async send(line, upload) {
            const { file, controller } = work.get(line.id);
            let markdown;

            upload.state = 'sending';
            line.progress = '0%';

            try {
                markdown = await send(file, line.name, {
                    urls,
                    messages,
                    signal: controller.signal,
                    progressed: (percent) => {
                        line.progress = `${percent}%`;
                    },
                });
            } catch (error) {
                // Cancelled, or left behind with its page. Everything about it is done with.
                if (!isUnderway(upload)) {
                    return;
                }

                this.keepFocus(line);
                line.failure = this.failure(line.name, error instanceof Refusal ? error.message : messages.failed);
                line.again = !error.final;
                this.announce(line.failure);
                settle(upload, 'failed');

                return;
            }

            if (isUnderway(upload)) {
                this.keepFocus(line);
                this.drop(line);
                this.announce(fill(messages.finished, { name: line.name }));
                settle(upload, 'finished', markdown);
            }
        },

        cancel(line) {
            work.get(line.id)?.controller.abort();
            this.focusBox();
            this.drop(line);
            settle(shared.uploads.get(line.id), 'cancelled');
        },

        // A new upload, at the cursor: the old place in the text may have changed since.
        again(line) {
            if (this.isLocked()) {
                return;
            }

            const { file } = work.get(line.id);

            this.drop(line);
            this.add([{ file, name: line.name, folder: false }]);
        },

        dismiss(line) {
            this.focusBox();
            this.drop(line);
        },

        drop(line) {
            this.lines = this.lines.filter(({ id }) => id !== line.id);
            work.delete(line.id);
        },

        failure(name, reason) {
            return `${fill(messages.notUploaded, { name })} ${reason}`;
        },

        /**
         * Some uploads have ended, here or in another box.
         */
        settled(uploads) {
            uploads.forEach((upload) => late.add(upload));

            // Changing the text now would break what's being composed.
            if (!(composing && document.activeElement === box)) {
                const ended = [...late];

                late.clear();

                if (this.tidy(ended)) {
                    swaps++;
                    this.redraw();
                }

                this.release(ended.some(({ state }) => state === 'finished'));
            }

            this.next();
        },

        /**
         * Swap the placeholders of uploads that have ended. Gives whether there were any.
         */
        tidy(uploads = allUploads()) {
            const edits = tidy(box.value, uploads.filter((upload) => !isUnderway(upload)), allUploads());

            edits.forEach((edit) => this.change(edit));

            return edits.length > 0;
        },

        /**
         * Change the text, with the cursor and the scrolling left as they were for whoever is typing, or with the cursor
         * put somewhere.
         *
         * With the focus in the box it's done as typing, which Undo can take back. Otherwise the text is set, since moving
         * the focus here would interrupt what's being done elsewhere.
         */
        change(edit, cursor = null) {
            const before = box.value;
            const after = apply(before, edit);
            const start = cursor ?? move(box.selectionStart, edit);
            const end = cursor ?? move(box.selectionEnd, edit);
            const direction = box.selectionDirection;
            const { scrollTop, scrollLeft } = box;
            const { scrollX, scrollY } = window;

            changing = true;

            if (document.activeElement === box && !box.readOnly) {
                box.setSelectionRange(edit.start, edit.end);
                document.execCommand(edit.text === '' ? 'delete' : 'insertText', false, edit.text);
            }

            if (box.value !== after) {
                if (box.value === before) {
                    box.setRangeText(edit.text, edit.start, edit.end, 'preserve');
                } else {
                    box.value = after;
                }

                // For wire:model.
                box.dispatchEvent(new Event('input', { bubbles: true }));
            }

            changing = false;

            // Only when it's needed, because in some browsers this takes the focus.
            if (box.selectionStart !== start || box.selectionEnd !== end) {
                box.setSelectionRange(start, end, direction);
            }

            if (cursor === null) {
                box.scrollTo(scrollLeft, scrollTop);
                window.scrollTo(scrollX, scrollY);
            } else {
                used = true;
            }
        },

        /**
         * The uploads the text is still waiting for.
         */
        awaited() {
            return [...new Set(placesOf(box.value, allUploads()).map(({ upload }) => upload))].filter(isUnderway);
        },

        /**
         * Whether a save has to wait, saying why if so.
         */
        hold() {
            const uploads = this.awaited();

            this.held = uploads.length > 0;
            this.tell(this.held
                ? fill(uploads.length === 1 ? messages.held : messages.heldMany, { name: uploads[0].name, count: uploads.length })
                : '');

            return this.held;
        },

        /**
         * Say so once a save that had to wait no longer does. It isn't made by itself, since more may have been typed.
         */
        release(arrived = false) {
            if (this.held && this.awaited().length === 0) {
                this.held = false;
                this.tell(arrived ? messages.arrived : messages.ready);
            }
        },

        /**
         * The preview is of the text the server has. This sends it the text as it is now, and leaves Write or Preview as
         * it was pressed.
         */
        redraw() {
            if (this.$wire.previewing === true && this.$wire.closed !== true) {
                this.$wire.$refresh();
            }
        },

        // The button for Write is in the editor, and is there when the box is hidden.
        focusBox() {
            (box.getClientRects().length > 0 ? box : this.$refs.write)?.focus();
        },

        // An upload that ends by itself takes its Cancel button away, and the focus with it.
        keepFocus(line) {
            if (document.activeElement?.closest('[data-upload]')?.getAttribute('data-upload') === line.id) {
                this.focusBox();
            }
        },

        // Emptied first, so that the same message is read aloud again. The button pressed can be a screen away.
        tell(message) {
            telling = message;
            this.notice = '';

            if (message !== '') {
                this.$nextTick(() => {
                    this.notice = telling;
                    this.$nextTick(() => this.$refs.notice?.scrollIntoView({ block: 'nearest' }));
                });
            }
        },

        // Together, when several come at once, so that none is lost.
        announce(message) {
            said.push(message);
            this.status = '';
            this.$nextTick(() => {
                if (said.length > 0) {
                    this.status = said.splice(0).join(' ');
                }
            });
        },
    };
}
