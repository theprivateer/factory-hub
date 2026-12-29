/**
 * A file's place in the text while it uploads: `[Uploading shot.png…](uploading:k3f9a2)`. These work on text and
 * positions only, so Node can test them (tests/js).
 *
 * An upload here has an `id` and a `name`; its `markdown` once it has finished; and `batch`, the uploads that went in
 * together, itself included. An edit replaces the text from `start` to `end` with `text`. What someone typed inside a
 * placeholder is kept, and an edit's `kept` says which pieces those were and where they go, so that a cursor can follow.
 */

const OPENING = 'Uploading ';
const TAIL = '](uploading:';

function labelFor(name) {
    return `${OPENING}${name.replace(/[[\]\\\p{Cc}\u2028\u2029]/gu, ' ')}…`;
}

export function placeholderFor({ id, name }) {
    return `[${labelFor(name)}${TAIL}${id})`;
}

/**
 * A pasted screenshot is nearly always called image.png, so it's named for when it was pasted.
 */
export function pastedName(name, now) {
    if (name !== 'image.png') {
        return name;
    }

    const two = (number) => String(number).padStart(2, '0');
    const date = [now.getFullYear(), two(now.getMonth() + 1), two(now.getDate())].join('-');
    const time = [now.getHours(), now.getMinutes(), now.getSeconds()].map(two).join('.');

    return `Pasted image ${date} ${time}.png`;
}

/**
 * Whether text on the clipboard is nothing, or only the names of the files beside it, which copying a file can add.
 */
export function isOnlyNames(text, names) {
    const known = names.map((name) => name.normalize());

    return text === '' || text.split(/\r\n?|\n/).filter((line) => line !== '').every((line) => known.includes(line.normalize()));
}

/**
 * Whether every `]` in the text closes a `[` that's also in it.
 */
function closesItsOwn(text) {
    let open = 0;

    for (const character of text) {
        open += character === '[' ? 1 : character === ']' ? -1 : 0;

        if (open < 0) {
            return false;
        }
    }

    return true;
}

const characters = Intl.Segmenter ? new Intl.Segmenter(undefined, { granularity: 'grapheme' }) : null;

/**
 * The start and end of the character a position is in, as someone sees characters: an emoji, or a letter with its accents.
 * Both are the position itself when it's between two. A browser without Intl.Segmenter keeps together only the two halves
 * of a surrogate pair.
 */
function characterAt(text, position) {
    if (characters === null) {
        const inside = text.codePointAt(position - 1) > 0xffff;

        return inside ? { start: position - 1, end: position + 1 } : { start: position, end: position };
    }

    const { index, segment } = characters.segment(text).containing(position) ?? { index: position, segment: '' };

    return index === position ? { start: position, end: position } : { start: index, end: index + segment.length };
}

/**
 * How much of a label is a start of ours, and how much is an end of ours. They can overlap.
 */
function sharedWith(label, ours) {
    let before = 0;
    let after = 0;

    while (before < ours.length && label[before] === ours[before]) {
        before++;
    }

    while (after < ours.length && label[label.length - 1 - after] === ours[ours.length - 1 - after]) {
        after++;
    }

    return { before, after };
}

/**
 * The part of a label that isn't ours, when all of ours is still there round it. Null when it isn't. `whole` is the label
 * with what's hidden still in it.
 */
function typedInto(label, ours, whole) {
    const { before, after } = sharedWith(label, ours);
    const length = label.length - ours.length;

    if (length < 0 || before + after < ours.length) {
        return null;
    }

    const typed = label.slice(before, before + length);

    // A bracket or a line far above could otherwise be taken for ours, and what's between them for text typed inside.
    if (!closesItsOwn(typed) || (before < OPENING.length && typed.includes('\n'))) {
        return null;
    }

    return length === 0 ? { from: before, length } : likeliest(label, ours, { first: ours.length - after, last: before, length, whole });
}

/**
 * Which part of a label was typed, when it could start anywhere from `first` to `last`. In `Uploading see shot.png…`,
 * `see `, ` see` and `ee s` all leave our label. The one taken, in this order, has no part of a character in it, wasn't
 * typed inside a word of ours, has nothing hidden in the middle, doesn't start with a space or a full stop, and starts
 * first.
 */
function likeliest(label, ours, { first, last, length, whole }) {
    const hidden = [...whole.matchAll(/\0+/g)];
    let before = 0;
    const gaps = hidden.map(({ 0: run, index }) => {
        before += run.length;

        return index + run.length - before;
    });
    let best = null;

    for (let at = first; at <= last; at++) {
        const from = characterAt(label, at).start;
        const to = characterAt(label, at + length).end;
        const costs = [
            to - from - length,
            /^[\p{L}\p{N}\p{M}]{2}$/u.test(ours.slice(Math.max(at - 1, 0), at + 1)) ? 1 : 0,
            gaps.some((gap) => gap > from && gap < to) ? 1 : 0,
            /[\s\p{Po}]/u.test(label[from]) ? 1 : 0,
        ];
        const difference = best === null ? -1 : costs.map((cost, index) => cost - best.costs[index]).find((cost) => cost !== 0);

        if (difference < 0) {
            best = { costs, from, length: to - from };
        }
    }

    // The same word can start in two places. Only from the first of them is a cursor after either still after it.
    return gaps.length === 0 && best.length === length
        ? { from: label.indexOf(label.slice(best.from, best.from + length), first), length }
        : { from: best.from, length: best.length };
}

/**
 * The part of a label that isn't ours, when some of ours has been deleted or written over. Only a start of ours and then an
 * end of ours, which is what one deletion leaves, is taken to be all ours. Anything else could be someone's, so it's kept.
 */
function writtenOver(label, ours) {
    if (label.includes('\n') || !closesItsOwn(label)) {
        return null;
    }

    const { before, after } = sharedWith(label, ours);
    const deleted = ours.length - label.length;
    const isBetween = (text, position) => characterAt(text, position).start === position;

    for (let at = Math.max(label.length - after, 0); deleted > 0 && at <= before; at++) {
        if (isBetween(label, at) && isBetween(ours, at) && isBetween(ours, at + deleted)) {
            return { from: 0, length: 0 };
        }
    }

    // Without our opening the `…` could be someone's too.
    return label.startsWith(OPENING)
        ? { from: OPENING.length, length: label.length - OPENING.length - (label.endsWith('…') ? 1 : 0) }
        : { from: 0, length: label.length };
}

/**
 * Where a label that ends at a position opens, and the pieces in it that aren't ours: what's typed there, and whatever is
 * hidden (see scan). Null when it has no opening bracket of its own.
 */
function opening(text, at, ours) {
    const shown = text.slice(0, at).replaceAll('\0', '');

    for (const read of [typedInto, writtenOver]) {
        let left = shown.length;

        for (let open = at - 1; open >= 0; open--) {
            left -= text[open] === '\0' ? 0 : 1;

            if (text[open] !== '[') {
                continue;
            }

            const label = text.slice(open + 1, at);
            const typed = read(shown.slice(left + 1), ours, label);

            if (typed !== null) {
                return { start: open, typed: piecesOf(label, typed, open + 1) };
            }
        }
    }

    return null;
}

/**
 * What's hidden in a label and what's typed in the rest of it, as pieces of the text the label starts at `offset` in.
 */
function piecesOf(label, { from, length }, offset) {
    const pieces = [];
    let shown = 0;

    for (let at = 0; at < label.length; at++) {
        const isHidden = label[at] === '\0';

        if (isHidden || (shown >= from && shown < from + length)) {
            const last = pieces.at(-1);

            if (last && last.from + last.length === offset + at) {
                last.length++;
            } else {
                pieces.push({ from: offset + at, length: 1 });
            }
        }

        shown += isHidden ? 0 : 1;
    }

    return pieces;
}

/**
 * Where the finished files' Markdown is in the text, and where the placeholders are.
 *
 * One can be inside another's label. An inner one ends first, so going from left to right it's read first. It's then
 * hidden, and the label outside it is read as if it weren't there. So is Markdown, since a name in it can look like a
 * placeholder. What's hidden keeps its length, so every position is one in the text.
 */
function scan(text, uploads) {
    const files = [];
    const places = [];
    let shown = text;

    // A null can't be in a label. The line break between two files that went in together is hidden with them.
    const hide = (start, end) => {
        shown = `${shown.slice(0, start)}${'\0'.repeat(end - start)}${shown.slice(end)}`.replace(/\0\n(?=\0)/g, '\0\0');
    };

    new Set(uploads.map(({ markdown }) => markdown).filter(Boolean)).forEach((markdown) => {
        for (let at = text.indexOf(markdown); at !== -1; at = text.indexOf(markdown, at + markdown.length)) {
            files.push({ start: at, end: at + markdown.length });
            hide(at, at + markdown.length);
        }
    });

    for (const { 0: tail, 1: id, index: at } of shown.matchAll(/\]\(uploading:([a-z0-9]+)\)/g)) {
        const upload = uploads.find((known) => known.id === id);
        const place = upload ? opening(shown, at, labelFor(upload.name)) : null;

        if (place !== null) {
            places.push({ ...place, upload, address: at, end: at + tail.length });
            hide(place.start, at + tail.length);
        }
    }

    return { files, places };
}

/**
 * Where these uploads' placeholders are in the text, every copy of each. They're found by id, wherever they have moved to
 * and whatever is in their labels, each other included. One whose brackets or address are broken is ordinary text.
 */
export function placesOf(text, uploads) {
    return scan(text, uploads).places;
}

/**
 * Where a file can go in for a cursor. Inside a file's Markdown or a placeholder's address it would break them, so it goes
 * after them.
 */
export function clearOf(text, position, uploads) {
    const { files, places } = scan(text, uploads);
    const whole = [...files, ...places.map(({ address, end }) => ({ start: address, end }))];

    return whole.find(({ start, end }) => position > start && position < end)?.end ?? position;
}

export function apply(text, { start, end, text: replacement }) {
    return text.slice(0, start) + replacement + text.slice(end);
}

/**
 * Where a cursor goes when an edit is made. One in what's replaced goes to the end of the Markdown, or stays where it was
 * in what was typed there.
 */
export function move(position, { start, end, text, kept = null }) {
    if (position <= start) {
        return position;
    }

    if (position >= end) {
        return position + text.length - (end - start);
    }

    return kept === null
        ? start + text.length
        : kept.pieces.reduce((to, { from, length }) => to + Math.min(Math.max(position - from, 0), length), start + kept.at);
}

/**
 * Put placeholders in at a position, each on a line of its own after the first.
 */
export function insert(position, uploads) {
    return { start: position, end: position, text: uploads.map(placeholderFor).join('\n') };
}

function replace(text, { start, end, typed }, markdown) {
    return {
        start,
        end,
        text: markdown + typed.map(({ from, length }) => text.slice(from, from + length)).join(''),
        kept: { at: markdown.length, pieces: typed },
    };
}

/**
 * Take a placeholder out, with one line break if it's one that was put between it and a file it went in with.
 */
function remove(text, place, places) {
    const edit = replace(text, place, '');

    if (place.typed.length > 0) {
        return edit;
    }

    const others = place.upload.batch.filter((other) => other !== place.upload);
    const beside = places.filter(({ upload }) => others.includes(upload));
    const startsAt = (at) => beside.some(({ start }) => start === at) || others.some(({ markdown }) => markdown && text.startsWith(markdown, at));
    const endsAt = (at) => beside.some(({ end }) => end === at) || others.some(({ markdown }) => markdown && text.endsWith(markdown, at));

    if (text[place.end] === '\n' && startsAt(place.end + 1)) {
        return { ...edit, end: place.end + 1 };
    }

    if (text[place.start - 1] === '\n' && endsAt(place.start - 1)) {
        return { ...edit, start: place.start - 1 };
    }

    return edit;
}

/**
 * The edits that leave none of these uploads' placeholders: a finished one becomes its Markdown, and any other is taken
 * out. They're in the order to make them, each for the text as the one before leaves it.
 *
 * `known` is every upload whose placeholder could be in the text. One of these can be inside theirs, or the reverse.
 */
export function tidy(text, uploads, known = uploads.flatMap(({ batch }) => batch)) {
    const edits = [];

    // Each edit takes a placeholder away, so there are never more edits than there were placeholders.
    for (let left = text.split(TAIL).length - 1; left > 0; left--) {
        const places = placesOf(text, known);
        const [place] = places.filter(({ upload }) => uploads.includes(upload)).sort((one, other) => other.start - one.start);

        if (place === undefined) {
            break;
        }

        const { markdown } = place.upload;
        const edit = markdown ? replace(text, place, markdown) : remove(text, place, places);

        edits.push(edit);
        text = apply(text, edit);
    }

    return edits;
}
