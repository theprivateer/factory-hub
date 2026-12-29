import assert from 'node:assert/strict';
import test, { beforeEach } from 'node:test';

import { sendOnce } from '../../resources/js/send-once.js';

/**
 * sendOnce() with a made-up page round it. This shows which submits it stops, and when it asks for the page again. It
 * can't show that a browser sends the first form, keeps the focus, or restores a page: that was looked at in Chromium.
 */

let page;
let reloads;

beforeEach(() => {
    page = {};
    reloads = 0;
    globalThis.document = Object.assign(new EventTarget(), {
        querySelector: (selector) => (selector === '[data-send-once]' ? page : null),
    });
    globalThis.window = Object.assign(new EventTarget(), { location: { reload: () => reloads++ } });
    sendOnce();
});

/** Whether the browser would send it. */
function submit(group) {
    const event = new Event('submit', { cancelable: true });

    Object.defineProperty(event, 'target', { value: { closest: (selector) => (selector === '[data-send-once]' ? group : null) } });
    document.dispatchEvent(event);

    return !event.defaultPrevented;
}

function show(persisted) {
    window.dispatchEvent(Object.assign(new Event('pageshow'), { persisted }));
}

test('only the first of the forms is sent, once', () => {
    assert.deepEqual([submit(page), submit(page), submit(page)], [true, false, false]);
});

test('other forms are sent every time', () => {
    submit(page);

    assert.deepEqual([submit(null), submit(null), submit({})], [true, true, true]);
});

test('a page that finishes loading after the press still ignores the next one', () => {
    submit(page);
    show(false);

    assert.equal(submit(page), false);
    assert.equal(reloads, 0);
});

test('a page brought back as it was left is asked for again, and any other page is left alone', () => {
    show(true);
    assert.equal(reloads, 1);

    page = null;
    show(true);
    assert.equal(reloads, 1);
});
