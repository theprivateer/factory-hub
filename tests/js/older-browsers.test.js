import assert from 'node:assert/strict';
import test from 'node:test';

/**
 * A browser without Intl.Segmenter. Node runs each test file in its own process, so it stays gone without touching the
 * other files. Hub's code has to be imported with `await import()`, since a plain `import` would run before this.
 */
delete Intl.Segmenter;
assert.equal(Intl.Segmenter, undefined);

// Every upload test again, on that file's made-up page, so their names show twice in the output.
await import('./uploads.test.js');
await import('../../resources/js/app.js');

const { apply, placeholderFor, tidy } = await import('../../resources/js/placeholders.js');

/**
 * What Alpine would be given when it starts.
 */
function registered() {
    const components = new Map();

    window.Alpine = { data: (name, factory) => components.set(name, factory) };
    document.dispatchEvent(new Event('alpine:init'));

    return components;
}

/**
 * What's left once a file has arrived, when this was in its placeholder's label.
 */
function swapped(name, label) {
    const upload = { id: 'a1', name, markdown: '![f](/u)' };
    upload.batch = [upload];

    let text = `[${label}](uploading:a1)`;

    tidy(text, [upload]).forEach((edit) => {
        text = apply(text, edit);
    });

    return text;
}

const labelOf = (name) => placeholderFor({ id: 'a1', name }).slice(1, -'](uploading:a1)'.length);

test('all of app.js loads and registers its components', () => {
    assert.deepEqual([...registered().keys()], ['markdownEditor', 'fileUploads', 'programToken', 'copyButton']);
});

test('leaving unsaved text still asks', () => {
    Object.assign(window, { location: { href: 'https://hub.example.com/issues/1' }, history: { state: null } });

    const editor = Object.assign(registered().get('markdownEditor')({ model: 'description', messages: {} }), {
        $root: { dataset: {} },
        $wire: { description: 'mine', intercept: () => () => {}, interceptRequest: () => () => {} },
    });
    const leave = () => {
        const event = new Event('beforeunload', { cancelable: true });

        // A browser lets this be set, and Node's has only a getter.
        Object.defineProperty(event, 'returnValue', { value: true, writable: true });
        window.dispatchEvent(event);

        return event.defaultPrevented;
    };

    editor.init();
    assert.equal(leave(), false);

    editor.$wire.description = 'mine, changed';
    assert.equal(leave(), true);

    editor.destroy();
});

test('a word typed in a label is kept', () => {
    const shot = labelOf('shot.txt');

    assert.equal(swapped('shot.txt', `see ${shot}`), '![f](/u)see ');
    assert.equal(swapped('shot.txt', shot.replace('shot', 'shmineot')), '![f](/u)mine');
});

// U+1F200 ends in the same half as U+1F600, so it could be read as starting in the middle of it.
test('an emoji typed after one that ends the same way is kept whole', () => {
    assert.equal(swapped('\u{1F600}.txt', labelOf('\u{1F600}\u{1F200}.txt')), '![f](/u)\u{1F200}');
});

// U+1F601 is the first half of U+1F600 and the second of U+1F201, which looks like what a deletion leaves.
test('an emoji made of halves of two in the name is not taken for a deletion', () => {
    assert.equal(swapped('\u{1F600}\u{1F201}.txt', labelOf('\u{1F601}.txt')), '![f](/u)\u{1F601}.txt');
});
