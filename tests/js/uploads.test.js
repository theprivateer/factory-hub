import assert from 'node:assert/strict';
import test, { afterEach, beforeEach } from 'node:test';
import { setTimeout as wait } from 'node:timers/promises';

/**
 * fileUploads with a made-up page round it. What a browser does by itself (undo, a paste, the focus) isn't tested here,
 * and nothing goes over the network.
 */

class Box extends EventTarget {
    constructor(value = '') {
        super();
        Object.assign(this, { value, selectionStart: 0, selectionEnd: 0, selectionDirection: 'none', scrollTop: 0, scrollLeft: 0, readOnly: false, disabled: false, form: null });
    }

    focus() {
        document.activeElement = this;
        this.dispatchEvent(new Event('focus'));
    }

    blur() {
        document.activeElement = null;
        this.dispatchEvent(new Event('blur'));
    }

    setSelectionRange(start, end) {
        Object.assign(this, { selectionStart: start, selectionEnd: end });
    }

    setRangeText(text, start, end) {
        this.value = this.value.slice(0, start) + text + this.value.slice(end);
    }

    /** As typing does it: at the cursor, and then the cursor is after it. */
    type(text) {
        const at = this.selectionStart;

        this.setRangeText(text, at, this.selectionEnd);
        this.setSelectionRange(at + text.length, at + text.length);
        this.dispatchEvent(new Event('input'));
    }

    getClientRects() {
        return [{}];
    }

    setAttribute() {}

    removeAttribute() {}

    scrollTo() {}
}

class Request extends EventTarget {
    static sent = [];

    upload = new EventTarget();

    open(method, url) {
        Object.assign(this, { method, url });
    }

    setRequestHeader() {}

    send() {
        Request.sent.push(this);
    }

    abort() {
        this.aborted = true;
        this.dispatchEvent(new Event('abort'));
    }

    answer(status) {
        this.status = status;
        this.dispatchEvent(new Event('load'));
    }
}

globalThis.document = Object.assign(new EventTarget(), {
    activeElement: null,
    cookie: '',
    boxes: {},
    getElementById: (id) => document.boxes[id],
    execCommand(command, _, text = '') {
        document.activeElement.type(text);

        return true;
    },
});
globalThis.window = Object.assign(new EventTarget(), { crypto: globalThis.crypto, scrollX: 0, scrollY: 0, scrollTo() {} });
globalThis.XMLHttpRequest = Request;

const { fileUploads } = await import('../../resources/js/uploads.js');
const messages = Object.fromEntries([
    'waiting', 'started', 'startedMany', 'finished', 'held', 'heldMany', 'arrived', 'ready', 'insecure', 'notUploaded', 'size', 'folder',
    'unreadable', 'serverLimit', 'linkRefused', 'connection', 'storageRefused', 'notWhole', 'signedOut', 'expired', 'failed',
].map((name) => [name, name]));

let open = [];

/**
 * <x-file-uploads> on a box, with a Livewire component whose actions are recorded.
 */
function uploader(value = '', { id = 'box', form = null } = {}) {
    const box = Object.assign(new Box(value), { form });
    const interceptors = new Set();
    const sent = [];
    const component = Object.assign(fileUploads({
        target: id,
        free: ['preview', '$refresh'],
        urls: { start: '/uploads', finish: '/uploads/__id__/finish' },
        maxBytes: 100,
        messages: { ...messages, held: 'held :name', heldMany: 'held :count' },
    }), {
        $refs: {},
        $nextTick: (callback) => queueMicrotask(callback),
        $wire: {
            $refresh: () => component.press('$refresh'),
            intercept(callback) {
                interceptors.add(callback);

                return () => interceptors.delete(callback);
            },
        },
        box,
        sent,
        /** As Livewire does it: `busy` puts the action off until something else has finished. */
        press(name, busy = false) {
            const finished = [];
            const action = {
                name,
                cancelled: false,
                cancel() {
                    this.cancelled = true;
                },
                isCancelled() {
                    return this.cancelled;
                },
                fire() {
                    sent.push({ name, text: box.value });
                    finished.forEach((callback) => callback());
                },
            };

            interceptors.forEach((callback) => callback({ action, onFinish: (listener) => finished.push(listener) }));

            if (!busy && !action.cancelled) {
                action.fire();
            }

            return action;
        },
        attach(...names) {
            component.add(names.map((name) => ({ file: new File([name], name), name, folder: false })));
        },
    });

    document.boxes[id] = box;
    component.init();
    open.push(component);

    return component;
}

async function until(isSo) {
    for (let tries = 0; !isSo(); tries++) {
        assert.ok(tries < 200, 'It never happened.');
        await wait(2);
    }
}

const requests = (count) => until(() => Request.sent.length >= count);
const tick = () => wait(2);

beforeEach(() => {
    Request.sent = [];
    document.activeElement = null;
    globalThis.fetch = async (url, { body }) => {
        const given = JSON.parse(body);

        return url === '/uploads'
            ? Response.json({ id: given.name, url: `https://files.example.com/${given.name}`, headers: {}, markdown: null })
            : Response.json({ markdown: `![](${url.replace('/finish', '')})` });
    };
});

afterEach(async () => {
    open.forEach((component) => component.destroy());
    open = [];
    await tick();
});

test('text typed while a file uploads stays in place, and so does the cursor', async () => {
    const page = uploader('before after');
    const { box } = page;

    box.focus();
    box.setSelectionRange(7, 7);
    page.attach('a.png');
    box.type(' typed');
    box.setSelectionRange(0, 0);
    box.type('start ');
    await requests(1);

    assert.match(box.value, /^start before \[Uploading a\.png…]\(uploading:\w{6}\) typedafter$/);

    Request.sent[0].answer(204);
    await until(() => !box.value.includes('uploading:'));

    assert.equal(box.value, 'start before ![](/uploads/a.png) typedafter');
    assert.equal(box.selectionStart, 6);
    assert.equal(page.lines.length, 0);
});

test('a file goes at the end of a box nobody has used', () => {
    const page = uploader('text');

    page.attach('a.png');

    assert.match(page.box.value, /^text\[Uploading/);
});

test('saving waits, even when Livewire put it off, and has to be pressed again', async () => {
    const page = uploader('');

    page.attach('a.png');
    await requests(1);

    page.press('save');
    page.press('save', true).fire();
    page.press('preview');
    await tick();

    assert.deepEqual(page.sent.map(({ name }) => name), ['preview']);
    assert.equal(page.notice, 'held a.png');

    Request.sent[0].answer(200);
    await until(() => page.notice === 'arrived');
    assert.equal(page.sent.length, 1);

    page.press('save');
    assert.deepEqual(page.sent[1], { name: 'save', text: '![](/uploads/a.png)' });
});

test('a swap that was undone is made again before saving', async () => {
    const page = uploader('');

    page.attach('a.png');

    const before = page.box.value;

    await requests(1);
    Request.sent[0].answer(200);
    await until(() => page.box.value !== before);
    page.box.value = before;
    page.press('save');

    assert.equal(page.sent[0].text, '![](/uploads/a.png)');
});

test('deleting a placeholder lets the text be saved, and nothing is put in when the file arrives', async () => {
    const page = uploader('');

    page.attach('a.png');
    await requests(1);
    page.press('save');
    page.box.value = 'mine';
    page.box.dispatchEvent(new Event('input'));
    await until(() => page.notice === 'ready');

    Request.sent[0].answer(200);
    await until(() => page.lines.length === 0);
    page.press('save');

    assert.deepEqual(page.sent, [{ name: 'save', text: 'mine' }]);
});

test("a comment's form isn't submitted while a file uploads", async () => {
    const form = {};
    const page = uploader('', { form });
    const submit = () => {
        const event = new Event('submit', { cancelable: true });

        Object.defineProperty(event, 'target', { value: form });
        document.dispatchEvent(event);

        return event.defaultPrevented;
    };

    page.attach('a.png');
    await requests(1);
    assert.equal(submit(), true);

    Request.sent[0].answer(200);
    await until(() => page.lines.length === 0);
    assert.equal(submit(), false);
});

test('a failure says why and leaves the text clean, and trying again is a new upload', async () => {
    const page = uploader('mine');

    page.attach('a.png');
    await requests(1);
    Request.sent[0].answer(413);
    await until(() => page.lines[0].failure !== '');

    assert.equal(page.lines[0].failure, 'notUploaded serverLimit');
    assert.equal(page.box.value, 'mine');

    page.again(page.lines[0]);
    await requests(2);
    Request.sent[1].answer(204);
    await until(() => page.lines.length === 0);

    assert.equal(page.box.value, 'mine![](/uploads/a.png)');
});

test('each answer gives its own reason', async () => {
    const page = uploader('');
    const reasonFor = async (status, body = {}) => {
        globalThis.fetch = async () => Response.json(body, { status });
        page.attach('a.png');
        await until(() => page.lines[0].failure !== '');

        const [{ failure, again }] = page.lines;

        page.dismiss(page.lines[0]);
        assert.equal(page.box.value, '');

        return [failure, again];
    };

    assert.deepEqual(await reasonFor(401), ['notUploaded signedOut', true]);
    assert.deepEqual(await reasonFor(419), ['notUploaded expired', true]);
    assert.deepEqual(await reasonFor(500), ['notUploaded failed', true]);
    assert.deepEqual(await reasonFor(422, { errors: { name: ['Not that kind.'] } }), ['notUploaded Not that kind.', false]);

    globalThis.fetch = async () => {
        throw new TypeError('Failed to fetch');
    };
    page.attach('a.png');
    await until(() => page.lines[0].failure !== '');
    assert.equal(page.lines[0].failure, 'notUploaded connection');
});

test('a folder, an empty file and one too large never touch the text', () => {
    const page = uploader('mine');

    page.add([
        { file: null, name: 'photos', folder: true },
        { file: new File([], 'a.png'), name: 'a.png', folder: false },
        { file: new File(['x'.repeat(101)], 'b.png'), name: 'b.png', folder: false },
    ]);

    assert.deepEqual(page.lines.map(({ failure }) => failure), ['notUploaded folder', 'notUploaded size', 'notUploaded size']);
    assert.equal(page.box.value, 'mine');
});

test('three files are sent at once, and cancelling one lets the next go', async () => {
    const page = uploader('');

    page.attach('1.png', '2.png', '3.png', '4.png');
    await requests(3);
    await tick();
    assert.equal(Request.sent.length, 3);
    assert.equal(page.lines[3].progress, 'waiting');

    page.cancel(page.lines[0]);
    await requests(4);

    assert.equal(Request.sent.filter(({ aborted }) => aborted).length, 1);
    assert.match(page.box.value, /^\[Uploading 2/);
});

test('a file that arrives while an input method is composing waits for it', async () => {
    const page = uploader('');

    page.box.focus();
    page.attach('a.png');
    await requests(1);
    page.box.dispatchEvent(new Event('compositionstart'));
    Request.sent[0].answer(200);
    await until(() => page.lines.length === 0);
    assert.match(page.box.value, /uploading:/);

    page.box.dispatchEvent(new Event('compositionend'));
    await until(() => page.box.value === '![](/uploads/a.png)');
});

test('leaving stops the upload, and nothing it does later changes a page', async () => {
    const page = uploader('');

    page.attach('a.png');
    await requests(1);

    const left = page.box.value;
    const other = uploader(`copied ${left}`, { id: 'other' });

    page.destroy();
    assert.equal(Request.sent[0].aborted, true);
    Request.sent[0].answer(200);
    await until(() => other.box.value === 'copied ');
    assert.equal(page.box.value, left);

    // Back brings the box again, with the text the server last had.
    const back = uploader(`mine ${left}`);

    await tick();
    assert.equal(back.box.value, 'mine ');
});

test("a placeholder this page didn't make is someone's own text", async () => {
    const page = uploader('[Uploading shot.png…](uploading:k3f9a2)');

    await tick();
    page.press('save');

    assert.equal(page.sent[0].text, '[Uploading shot.png…](uploading:k3f9a2)');
});

test('nothing can be attached while the text is being sent', () => {
    const page = uploader('mine');

    page.box.readOnly = true;
    page.attach('a.png');

    assert.equal(page.box.value, 'mine');
    assert.equal(page.lines.length, 0);
});
