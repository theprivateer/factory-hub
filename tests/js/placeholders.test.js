import assert from 'node:assert/strict';
import test from 'node:test';
import { apply, find, insert, isOnlyNames, move, pastedName, placeholderFor, tidy } from '../../resources/js/placeholders.js';

/**
 * Uploads that went in together, with the ids a1, a2 and so on.
 */
function batchOf(...names) {
    const batch = [];

    names.forEach((name, at) => batch.push({ id: `a${at + 1}`, name, markdown: null, batch }));

    return batch;
}

function finish(upload, markdown = `![${upload.name}](/uploads/${upload.id})`) {
    upload.markdown = markdown;

    return upload;
}

/**
 * A text with a cursor (`|`) or a selection (`<` and `>`) marked in it.
 */
function read(marked) {
    const start = marked.search(/[|<]/);
    const text = marked.replace(/[|<>]/g, '');

    return { text, start, end: marked.includes('>') ? marked.indexOf('>') - 1 : start };
}

/**
 * Tidy a marked text, and mark where the cursor or the selection goes.
 */
function tidied(marked, uploads) {
    let { text, start, end } = read(marked);

    tidy(text, uploads).forEach((edit) => {
        text = apply(text, edit);
        start = move(start, edit);
        end = move(end, edit);
    });

    return start === end
        ? `${text.slice(0, start)}|${text.slice(start)}`
        : `${text.slice(0, start)}<${text.slice(start, end)}>${text.slice(end)}`;
}

test('a placeholder has the name without what would break it', () => {
    assert.equal(placeholderFor({ id: 'k3f9a2', name: 'shot.png' }), '[Uploading shot.png…](uploading:k3f9a2)');
    assert.equal(placeholderFor({ id: 'a1', name: 'a[b]c\\d\ne\u2028f.png' }), '[Uploading a b c d e f.png…](uploading:a1)');
});

test('files go in at a position, each on its own line, and nothing round them changes', () => {
    const [one, two, three] = batchOf('1.png', '2.png', '3.png');
    const [p1, p2, p3] = [one, two, three].map(placeholderFor);

    assert.equal(apply('', insert(0, [one])), p1);
    assert.equal(apply('abcd', insert(0, [one])), `${p1}abcd`);
    assert.equal(apply('abcd', insert(2, [one])), `ab${p1}cd`);
    assert.equal(apply('abcd', insert(4, [one])), `abcd${p1}`);
    assert.equal(apply('abcd', insert(2, [one, two, three])), `ab${p1}\n${p2}\n${p3}cd`);
});

test('a swap leaves the cursor and the selection where the person had them', () => {
    const [shot] = batchOf('shot.png');
    const place = placeholderFor(shot);

    // Longer than the placeholder, then shorter.
    for (const markdown of ['![shot.png](/uploads/0198c0de-0000-7000-8000-000000000000)', '[s](/u)']) {
        finish(shot, markdown);

        assert.equal(tidied(`be|fore ${place} after`, [shot]), `be|fore ${markdown} after`);
        assert.equal(tidied(`before |${place} after`, [shot]), `before |${markdown} after`);
        assert.equal(tidied(`before ${place.slice(0, 9)}|${place.slice(9)} after`, [shot]), `before ${markdown}| after`);
        assert.equal(tidied(`before ${place}| after`, [shot]), `before ${markdown}| after`);
        assert.equal(tidied(`before ${place} af|ter`, [shot]), `before ${markdown} af|ter`);
        assert.equal(tidied(`be<fore ${place} af>ter`, [shot]), `be<fore ${markdown} af>ter`);
        assert.equal(tidied(`be<fore ${place.slice(0, 9)}>${place.slice(9)} after`, [shot]), `be<fore ${markdown}> after`);
    }
});

test('a name or Markdown with a replacement pattern in it goes in as it is', () => {
    const [shot] = batchOf('$& $1 $$.png');

    finish(shot, "![$& $1 $$ $' $`.png](/uploads/a1)");

    assert.equal(tidied(`$&| ${placeholderFor(shot)} $1`, [shot]), `$&| ${shot.markdown} $1`);
});

test('several swap in any order, with typing between', () => {
    const uploads = batchOf('1.png', '2.png', '3.png');
    const [one, two, three] = uploads;
    let marked = `a${uploads.map(placeholderFor).join('\n')}b|`;

    marked = tidied(marked, [finish(three)]).replace('|', 'typed|');
    marked = tidied(marked, [finish(one)]).replace('a!', 'at the start !');
    marked = tidied(marked, [finish(two)]);

    assert.equal(marked, `at the start ${one.markdown}\n${two.markdown}\n${three.markdown}btyped|`);
});

test('all of them swap at once', () => {
    const uploads = batchOf('1.png', '2.png').map((upload) => finish(upload));

    assert.equal(tidied(`a ${uploads.map(placeholderFor).join('\n')} b|`, uploads), `a ${uploads[0].markdown}\n${uploads[1].markdown} b|`);
});

test('two files with one name are told apart', () => {
    const [one, two] = batchOf('image.png', 'image.png');

    assert.equal(tidied(`|${placeholderFor(one)} ${placeholderFor(two)}`, [finish(two)]), `|${placeholderFor(one)} ${two.markdown}`);
});

test('every copy swaps, wherever it has moved to', () => {
    const [shot] = batchOf('shot.png');
    const place = placeholderFor(shot);

    finish(shot);

    assert.equal(tidied(`|# ${place}\n\n- one\n- ${place}${place}`, [shot]), `|# ${shot.markdown}\n\n- one\n- ${shot.markdown}${shot.markdown}`);
});

test('one that has been deleted changes nothing', () => {
    const [shot] = batchOf('shot.png');

    assert.equal(tidied('nothing| here', [finish(shot)]), 'nothing| here');
});

test('what is typed inside a placeholder is kept, straight after the file', () => {
    const [shot] = batchOf('shot.png');
    const swapped = (marked) => tidied(marked, [shot]);

    finish(shot, '![s](/u)');

    assert.equal(swapped('a [Uploading shmine|ot.png…](uploading:a1) b'), 'a ![s](/u)mine| b');
    assert.equal(swapped('a [Uploading shmi|neot.png…](uploading:a1) b'), 'a ![s](/u)mi|ne b');
    assert.equal(swapped('a [mine|Uploading shot.png…](uploading:a1) b'), 'a ![s](/u)mine| b');
    assert.equal(swapped('a [Uploading shot.png…mine|](uploading:a1) b'), 'a ![s](/u)mine| b');
    assert.equal(swapped('a [Uploading sh[1] and [|ot.png…](uploading:a1) b'), 'a ![s](/u)[1] and [| b');
    assert.equal(swapped('a [Uploading sh\n\nmine|ot.png…](uploading:a1) b'), 'a ![s](/u)\n\nmine| b');
});

test('a label that has been written over is kept, but not what is left of ours', () => {
    const [shot] = batchOf('shot.png');
    const swapped = (marked) => tidied(marked, [shot]);

    finish(shot, '![s](/u)');

    assert.equal(swapped('[Unit plan](uploading:a1)|'), '![s](/u)Unit plan|');
    assert.equal(swapped('[Uploading the plan…](uploading:a1)|'), '![s](/u)the plan|');
    assert.equal(swapped('[Uploading sh](uploading:a1)|'), '![s](/u)|');
    assert.equal(swapped('[](uploading:a1)|'), '![s](/u)|');
});

test('one with a broken address or bracket is ordinary text, and so is what is before it', () => {
    const [shot] = batchOf('shot.png');

    finish(shot);

    for (const text of [
        '[Uploading shot.png…](uploading:a)',
        '[Uploading shot.png…](uploading:a12)',
        '[Uploading shot.png…] (uploading:a1)',
        'Uploading shot.png…](uploading:a1)',
        '- [ ] a task Uploading shot.png…](uploading:a1)',
        '[Update] Uploading shot.png…](uploading:a1)',
        '[Uploading guide](/guide) Uploading shot.png…](uploading:a1)',
        '[Uploading b.png…](uploading:b1)\nUploading shot.png…](uploading:a1)',
        'an open [ bracket\n\nand a paragraph. Uploading shot.png…](uploading:a1)',
    ]) {
        assert.equal(tidied(`${text}|`, [shot]), `${text}|`);
    }
});

test('one that failed or was cancelled is taken out, with only the line break put in after it', () => {
    const [one, two, three] = batchOf('1.png', '2.png', '3.png');
    const [p1, p2, p3] = [one, two, three].map(placeholderFor);

    assert.equal(tidied(`a${p1}\n${p2}\n${p3}b|`, [one]), `a${p2}\n${p3}b|`);
    assert.equal(tidied(`a${p1}\n${p2}\n${p3}b|`, [two]), `a${p1}\n${p3}b|`);
    assert.equal(tidied(`a${p1}\n${p2}\n${p3}b|`, [three]), `a${p1}\n${p2}b|`);
    assert.equal(tidied(`a${p1}\n${p2}\n${p3}b|`, [one, two, three]), 'ab|');
    assert.equal(tidied(`a${p1}\n${finish(two).markdown}b|`, [one]), `a${two.markdown}b|`);
});

test("one that failed leaves the person's own line breaks and text", () => {
    const [one, two] = batchOf('1.png', '2.png');
    const [p1, p2] = [one, two].map(placeholderFor);

    assert.equal(tidied(`above\n${p1}|\nbelow`, [one]), 'above\n|\nbelow');
    assert.equal(tidied(`above ${p1}\n\n${p2}|`, [one]), `above \n\n${p2}|`);
    assert.equal(tidied(`${p1} typed\n${p2}|`, [one]), ` typed\n${p2}|`);
    assert.equal(tidied(`a [Uploading 1mine|.png…](uploading:a1)\n${p2}`, [one]), `a mine|\n${p2}`);
});

test('only the uploads given are tidied, and text with an id nobody knows is left alone', () => {
    const [done, failed, running] = batchOf('1.png', '2.png', '3.png');
    const unknown = '[Uploading shot.png…](uploading:zz)';

    finish(done);

    assert.equal(
        tidied(`${placeholderFor(done)} ${placeholderFor(failed)} ${placeholderFor(running)} ${unknown}|`, [done, failed]),
        `${done.markdown}  ${placeholderFor(running)} ${unknown}|`,
    );
    assert.equal(find(placeholderFor(running), running).length, 1);
    assert.equal(find(unknown, running).length, 0);
});

test('a pasted image.png is named for when it was pasted, and nothing else is', () => {
    const now = new Date(2026, 11, 9, 4, 5, 12);

    assert.equal(pastedName('image.png', now), 'Pasted image 2026-12-09 04.05.12.png');
    assert.equal(pastedName('Image.png', now), 'Image.png');
    assert.equal(pastedName('shot.png', now), 'shot.png');
});

test("a paste is only files when its text is nothing, or the files' own names", () => {
    assert.equal(isOnlyNames('', ['a.png']), true);
    assert.equal(isOnlyNames('a.png', ['a.png']), true);
    assert.equal(isOnlyNames('a.png\rcafe\u0301.png\n', ['a.png', 'caf\u00e9.png']), true);
    assert.equal(isOnlyNames('a.png and more', ['a.png']), false);
    assert.equal(isOnlyNames('Name\tPrice', ['image.png']), false);
    assert.equal(isOnlyNames(' ', ['image.png']), false);
});
