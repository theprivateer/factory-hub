/**
 * A file's place in the text while it uploads: `[Uploading shot.png…](uploading:k3f9a2)`. These work on text and
 * positions only, so Node can test them (tests/js).
 *
 * An upload here has an `id` and a `name`; its `markdown` once it has finished; and `batch`, the uploads that went in
 * together, itself included. An edit replaces the text from `start` to `end` with `text`. What someone typed inside a
 * placeholder is kept, and an edit's `kept` says where it was and where it goes, so that a cursor in it can follow.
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

/**
 * The part of a label that isn't ours, when all of ours is still there round it. Null when it isn't.
 */
function typedInto(label, ours) {
    let before = 0;
    let after = 0;

    while (before < ours.length && label[before] === ours[before]) {
        before++;
    }

    while (after < ours.length - before && label[label.length - 1 - after] === ours[ours.length - 1 - after]) {
        after++;
    }

    if (label.length < ours.length || before + after < ours.length) {
        return null;
    }

    const typed = label.slice(before, label.length - after);

    // A bracket or a line far above could otherwise be taken for ours, and what's between them for text typed inside.
    return closesItsOwn(typed) && (before >= OPENING.length || !typed.includes('\n')) ? { from: before, length: typed.length } : null;
}

/**
 * The part of a label that isn't ours, when some of ours has been deleted or written over. If that could be anyone's,
 * it's kept.
 */
function writtenOver(label, ours) {
    if (!closesItsOwn(label) || label.includes('\n')) {
        return null;
    }

    let matched = 0;

    for (let at = 0; at < ours.length && matched < label.length; at++) {
        matched += ours[at] === label[matched] ? 1 : 0;
    }

    if (matched === label.length) {
        return { from: 0, length: 0 };
    }

    const from = label.startsWith(OPENING) ? OPENING.length : 0;

    return { from, length: label.length - from - (label.endsWith('…') ? 1 : 0) };
}

/**
 * Where an upload's placeholder is in the text, every copy of it. It's found by its id, wherever it has moved to and
 * whatever has been typed in its label. One whose brackets or address are broken is ordinary text.
 */
export function find(text, { id, name }) {
    const ours = labelFor(name);
    const tail = `${TAIL}${id})`;
    const places = [];

    for (let at = text.indexOf(tail); at !== -1; at = text.indexOf(tail, at + 1)) {
        const from = at === 0 ? 0 : text.lastIndexOf(TAIL, at - 1) + 1;
        const openings = [];

        for (let open = at - 1; open >= from; open--) {
            if (text[open] === '[') {
                openings.push(open);
            }
        }

        for (const read of [typedInto, writtenOver]) {
            const open = openings.find((opening) => read(text.slice(opening + 1, at), ours) !== null);

            if (open !== undefined) {
                const typed = read(text.slice(open + 1, at), ours);

                places.push({ start: open, end: at + tail.length, typed: { from: open + 1 + typed.from, length: typed.length } });
                break;
            }
        }
    }

    return places;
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
        : start + kept.at + Math.min(Math.max(position - kept.from, 0), kept.length);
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
        text: markdown + text.slice(typed.from, typed.from + typed.length),
        kept: { from: typed.from, at: markdown.length, length: typed.length },
    };
}

/**
 * Take a placeholder out, with one line break if it's one that was put between it and a file it went in with.
 */
function remove(text, place, upload) {
    const edit = replace(text, place, '');

    if (place.typed.length > 0) {
        return edit;
    }

    const others = (upload.batch ?? []).filter((other) => other !== upload);
    const startsAt = (at) => others.some((other) => (other.markdown && text.startsWith(other.markdown, at)) || find(text, other).some(({ start }) => start === at));
    const endsAt = (at) => others.some((other) => (other.markdown && text.endsWith(other.markdown, at)) || find(text, other).some(({ end }) => end === at));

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
 */
export function tidy(text, uploads) {
    return uploads
        .flatMap((upload) => find(text, upload).map((place) => ({ place, upload })))
        .sort((one, other) => other.place.start - one.place.start)
        .map(({ place, upload }) => {
            const edit = upload.markdown ? replace(text, place, upload.markdown) : remove(text, place, upload);

            text = apply(text, edit);

            return edit;
        });
}
