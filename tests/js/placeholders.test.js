import assert from 'node:assert/strict';
import test from 'node:test';
import { apply, clearOf, insert, isOnlyNames, move, pastedName, placeholderFor, placesOf, tidy } from '../../resources/js/placeholders.js';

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

/**
 * What's kept of a label, with `kept|` where the cursor goes. What's outside the placeholder has to stay as it was.
 */
function keptOf(name, label, cursor = label.length) {
    const [upload] = batchOf(name);
    const marked = tidied(`it's [${label.slice(0, cursor)}|${label.slice(cursor)}](uploading:a1) here`, [finish(upload, '![s](/u)')]);

    assert.ok(marked.startsWith("it's ![s](/u)") && marked.endsWith(' here'), marked);

    return marked.slice("it's ![s](/u)".length, -' here'.length);
}

test('a word typed in a label is kept in order, though its letters match the ones beside it', () => {
    for (const [name, before, typed, after, kept = `${typed}|`] of [
        ['shot.txt', 'Uploading ', 'see ', 'shot.txt…'],
        ['shot.txt', 'Uploading ', 'so', 'shot.txt…'],
        ['shot.txt', '', 'Update ', 'Uploading shot.txt…'],
        ['shot.txt', 'Uploading ', 'shot big ', 'shot.txt…'],
        ['shot.txt', 'Uploading shot', 'st', '.txt…'],
        ['😀.txt', 'Uploading ', '😁 ', '😀.txt…'],
        ['e\u0301.txt', 'Uploading ', 'e\u0300 ', 'e\u0301.txt…'],
        // The space could be on either side.
        ['shot.txt', 'Uploading', ' wing', ' shot.txt…', 'wing| '],
        // An accent takes the letter it was typed on with it.
        ['shot.txt', 'Uploading shot', '\u0301', '.txt…', 't\u0301|'],
        // Typed inside a word, but it could as well have been `st` after it.
        ['shot.txt', 'Uploading sho', 'ts', 't.txt…', 's|t'],
        // A full stop is like a space.
        ['shot.txt', 'Uploading shot.', 'txt.', 'txt…'],
        ['shot.txt', 'Uploading shot', '.txt', '.txt…', 'txt|.'],
        ['shot.txt', 'Uploading ', 'see [ this ', 'shot.txt…'],
    ]) {
        assert.equal(keptOf(name, before + typed + after, before.length + typed.length), kept);
    }
});

test('a word typed over a label is kept, unless what is there is what a deletion leaves', () => {
    for (const [label, kept] of [
        ['plan', 'plan'],
        ['load', 'load'],
        ['in', 'in'],
        ['wait…', 'wait…'],
        ['Uploading hot…', 'hot'],
        ['Uploading shoe…', 'shoe'],
        ['Upplaning shot.txt…', 'Upplaning shot.txt…'],
        // Parts of the label deleted, one at a time.
        ['Upl.txt…', ''],
        ['shot.txt…', ''],
        ['Uploading …', ''],
        ['Uplng sxt…', 'Uplng sxt…'],
        // Exactly what a deletion leaves.
        ['Uploading', ''],
        ['…', ''],
        ['Uploading hot.txt…', ''],
        // Our own letters typed again at an edge.
        ['Uploading shot!.txt…', '!'],
        ['Uploading wait…', 'wait'],
    ]) {
        assert.equal(keptOf('shot.txt', label), `${kept}|`);
    }

    // Each is half of one emoji and half of another, so it isn't what's left of ours.
    assert.equal(keptOf('😀🤁.txt', 'Uploading 😁.txt…'), '😁.txt|');

    // A bracket that's never closed is taken for ours, so the file goes in there. The words round it stay.
    const [shot] = batchOf('shot.txt');

    assert.equal(tidied('[see [ this](uploading:a1)|', [finish(shot, '![s](/u)')]), '[see ![s](/u) this|');
});

test('many words, typed at every place in a label and over every part of it, are kept whole', () => {
    const words = [
        'see ', ' see', 'so', 's', 'st', 'hot', 'shot', 'shot ', 'shoe', 'Update ', 'Up', 'U', 'plan', 'load', 'in', ' wing', 'ing ',
        'Uploading ', 'SHOT', 'a photo of ', 'txt', 'x.t', 'wait…', '…', ' ', '😀', '😁 ', '🤁', '👩‍💻', '👩 ', '🇦🇺', 'é', 'e\u0301', 'e\u0300 ',
        '[ok]', '[s](/t) ',
    ];
    const isWord = (character) => /[\p{L}\p{N}\p{M}]/u.test(character ?? '');
    const edges = (text) => [...new Intl.Segmenter().segment(text)].map(({ index }) => index).concat(text.length);
    const tally = { spaces: 0, turned: 0, deleted: 0, around: 0, trimmed: 0 };

    for (const name of ['shot.txt', 'see 😀.txt', 'e\u0301👩‍💻🇦🇹']) {
        const ours = placeholderFor({ id: 'a1', name }).slice(1, -'](uploading:a1)'.length);
        const places = edges(ours);

        for (const word of words) {
            for (const from of places) {
                for (const to of places.filter((place) => place >= from)) {
                    const label = ours.slice(0, from) + word + ours.slice(to);
                    const marked = keptOf(name, label, from + word.length);
                    const kept = marked.replace('|', '');
                    const about = JSON.stringify({ label, word, kept });

                    assert.ok(kept.isWellFormed(), about);

                    // Every way to read the label as all of ours with something typed in it, as whole characters.
                    const between = edges(label);
                    const readings = [];

                    for (let at = 0; at <= ours.length && label.length >= ours.length; at++) {
                        const end = label.length - (ours.length - at);

                        if (label.startsWith(ours.slice(0, at)) && label.endsWith(ours.slice(at))) {
                            readings.push(at === end ? '' : label.slice(between.findLast((edge) => edge <= at), between.find((edge) => edge >= end)));
                        }
                    }

                    if (kept.includes(word)) {
                        assert.ok(from !== to || kept === word, about);
                        assert.ok(from !== to || marked.trimEnd().endsWith('|') || marked === `${word}|`, about);
                    } else if (from === to && kept.trim() === word.trim()) {
                        tally.spaces++;
                    } else if (from === to) {
                        // Typed inside a word of ours, where it reads as well as another word beside it.
                        assert.ok(isWord(ours[from - 1]) && isWord(ours[from]) && readings.includes(kept) && readings.includes(word), about);
                        tally.turned++;
                    } else if (readings.length > 0) {
                        // It started or ended with the letters it was typed over, so all of ours is still there.
                        assert.ok(readings.includes(kept), about);
                        tally.around++;
                    } else if (kept === '') {
                        // It's exactly what a deletion would have left.
                        assert.ok(between.some((at) => ours.startsWith(label.slice(0, at)) && ours.endsWith(label.slice(at))), about);
                        tally.deleted++;
                    } else {
                        // It started with our opening, or ended with our ellipsis.
                        assert.equal(kept, label.slice('Uploading '.length).replace(/…$/, ''), about);
                        assert.ok(from < 'Uploading '.length || word.endsWith('…'), about);
                        tally.trimmed++;
                    }
                }
            }
        }
    }

    // Of more than 20,000. A change here means more or fewer words are kept exactly.
    assert.deepEqual(tally, { spaces: 8, turned: 22, deleted: 551, around: 291, trimmed: 53 });
});

test('a word typed beside one that is inside a label stays on its side', () => {
    const [outer, inner] = alone('shot.txt', 'b.txt');
    const place = placeholderFor(inner);

    finish(outer, '[s](/s)');

    for (const [label, kept] of [
        [`Uploading ${place}see shot.txt…`, `${place}see `],
        [`Uploading see ${place}shot.txt…`, `see ${place}`],
        [`Uploading sh${place}hehot.txt…`, `${place}heh`],
        [`Uploading s${place}ee shot.txt…`, `s${place}ee `],
        [`Upl${place}oading see shot.txt…`, `${place}see `],
        [`pl${place}an`, `pl${place}an`],
        [`Upl${place}.txt…`, place],
    ]) {
        const [edit] = tidy(`[${label}](uploading:a1)`, [outer], [outer, inner]);

        assert.equal(edit.text, `[s](/s)${kept}`);
    }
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
    assert.equal(placesOf(placeholderFor(running), [running]).length, 1);
    assert.equal(placesOf(unknown, [running]).length, 0);
});

/**
 * Uploads that went in one at a time.
 */
const alone = (...names) => names.map((name, at) => {
    const upload = { id: `a${at + 1}`, name, markdown: null };

    return Object.assign(upload, { batch: [upload] });
});

/** What Hub makes of a name. */
const escaped = (name) => name.replace(/[`*_[\]<>&~|]/g, '\\$&');

const ordersOf = (items) => (items.length < 2
    ? [items]
    : items.flatMap((item) => ordersOf(items.filter((other) => other !== item)).map((order) => [item, ...order])));

test('one inside another swaps whichever ends first, and the one still going is still found', () => {
    const [outer, inner] = alone('b.txt', 'a.txt');
    const text = `x [Uploading b${placeholderFor(inner)}|.txt…](uploading:a1) y`;

    assert.deepEqual(placesOf(text.replace('|', ''), [outer, inner]).map(({ upload }) => upload), [inner, outer]);

    finish(outer, '[b](/b)');
    const swap = (marked, ended) => {
        let { text: now, start } = read(marked);

        tidy(now, ended, [outer, inner]).forEach((edit) => {
            now = apply(now, edit);
            start = move(start, edit);
        });

        return `${now.slice(0, start)}|${now.slice(start)}`;
    };

    assert.equal(swap(text, [outer]), `x [b](/b)${placeholderFor(inner)}| y`);

    finish(inner, '[a](/a)');
    assert.equal(swap(text, [inner]), 'x [Uploading b[a](/a)|.txt…](uploading:a1) y');
    assert.equal(swap(text, [outer, inner]), 'x [b](/b)[a](/a)| y');
});

test('three deep, no order of ending and undoing leaves one behind, loses one still going, or changes the text', () => {
    // The last two look like placeholders, and would be Markdown that does.
    for (const names of [['b.txt', 'a.txt', 'c.txt'], ['b].txt', '[Uploading b…](uploading:a1).txt', '](uploading:a2).txt']]) {
        const outcomes = [[1, 1, 1], [0, 0, 0], [1, 0, 1], [0, 1, 0]];
        const length = placeholderFor(alone(names[0])[0]).length;

        for (let first = 0; first <= length; first++) {
            for (let second = 0; second <= length * 2; second += 5) {
                for (const outcome of outcomes) {
                    for (const order of ordersOf([0, 1, 2])) {
                        const uploads = alone(...names);
                        let text = 'my  words';

                        [3, 3 + first, 3 + second].forEach((position, at) => {
                            text = apply(text, insert(clearOf(text, Math.min(position, text.length - 6), uploads.slice(0, at)), [uploads[at]]));
                        });

                        const seen = [text];
                        const ended = [];

                        order.forEach((at) => {
                            const upload = uploads[at];

                            if (outcome[at]) {
                                finish(upload, `[${escaped(upload.name)}](/uploads/${upload.id})`);
                            }

                            ended.push(upload);
                            tidy(text, [upload], uploads).forEach((edit) => {
                                text = apply(text, edit);
                            });
                            seen.push(text);

                            const going = uploads.filter((other) => !ended.includes(other));
                            const found = placesOf(text, uploads).map((place) => place.upload);

                            assert.deepEqual(new Set(found), new Set(going), text);
                        });

                        // Undone any number of times, and then saved.
                        seen.forEach((undone) => {
                            tidy(undone, uploads, uploads).forEach((edit) => {
                                undone = apply(undone, edit);
                            });

                            const files = uploads.filter(({ markdown }) => markdown).map(({ markdown }) => markdown);
                            const words = files.reduce((rest, markdown) => rest.replace(markdown, () => ''), undone);

                            assert.ok(files.every((markdown) => undone.split(markdown).length === 2), undone);
                            assert.equal(words, 'my  words');
                        });
                    }
                }
            }
        }
    }
});

test('two in different places in one label are both kept, and so is a cursor in either', () => {
    const [outer, one, two] = alone('b.txt', '1.txt', '2.txt');
    const [first, second] = [placeholderFor(one), placeholderFor(two)];
    const text = `[Upl${first}oading b${second}.txt…](uploading:a1)`;

    finish(outer, '[b](/b)');

    const [edit, ...more] = tidy(text, [outer], [outer, one, two]);

    assert.equal(more.length, 0);
    assert.equal(apply(text, edit), `[b](/b)${first}${second}`);
    assert.equal(move(4 + 3, edit), 7 + 3);
    assert.equal(move(text.indexOf(second) + 3, edit), 7 + first.length + 3);
});

test('several that went in together inside a label, wherever in it, are found with it', () => {
    const [outer] = alone('b.txt');
    const place = placeholderFor(outer);

    for (let at = 1; at <= place.indexOf(']'); at++) {
        const inside = batchOf('1.txt', '2.txt').map((upload, index) => Object.assign(upload, { id: `c${index}` }));
        const known = [outer, ...inside];
        let text = apply(place, insert(at, inside));

        assert.equal(placesOf(text, known).length, 3);

        finish(inside[0]);
        finish(inside[1]);
        tidy(text, inside, known).forEach((edit) => {
            text = apply(text, edit);
        });
        assert.deepEqual(placesOf(text, known).map(({ upload }) => upload), [outer]);
    }
});

test('Markdown that names each other as placeholders is left as it is', () => {
    const [one, two] = alone('1.txt', '2.txt');

    finish(one, '[\\[Uploading 2.txt…\\](uploading:a2)](/uploads/1)');
    finish(two, '[\\[Uploading 1.txt…\\](uploading:a1)](/uploads/2)');

    const both = `${one.markdown} ${two.markdown}`;

    assert.equal(tidied(`${placeholderFor(one)} ${placeholderFor(two)}|`, [one, two]), `${both}|`);
    assert.deepEqual(tidy(both, [one, two], [one, two]), []);
});

test("a file doesn't go into another's Markdown or a placeholder's address, but after it", () => {
    const [done, going] = alone('1.txt', '2.txt');
    const place = placeholderFor(going);

    finish(done, '[1](/u)');

    const text = `a [1](/u) ${place} b`;
    const address = text.indexOf('](uploading:');

    assert.equal(clearOf(text, 2, [done, going]), 2);
    assert.equal(clearOf(text, 5, [done, going]), 9);
    assert.equal(clearOf(text, 9, [done, going]), 9);
    assert.equal(clearOf(text, address, [done, going]), address);
    assert.equal(clearOf(text, address + 1, [done, going]), text.length - 2);
    assert.equal(clearOf(text, text.length - 1, [done, going]), text.length - 1);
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
