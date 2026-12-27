# Heading 1

A paragraph with **bold**, *italic*, ~~struck through~~ and `inline code`, and a [link](https://example.com). A bare address such as https://example.com/page is a link too.

## Heading 2

### Heading 3

#### Heading 4

## Lists

- Apples
- Pears
  - Green ones
  - Brown ones
- Plums

1. Boil the water
2. Warm the pot
3. Add the tea

## Tasks

- [x] Buy the paint
- [ ] Paint the shed
- [ ] Wash the brushes

## Table

| Item | Colour | Price |
|:-----|:------:|------:|
| Paint | Green | $42.50 |
| Brush | Natural | $8.00 |
| Tray | Black | $12.25 |

## Code

```php
// Markers and HTML in code stay as code.
>>> Not a section
>>>
+++ Not a section
+++
echo '<strong>Hello</strong>';
```

## Quote

> The shed needs a second coat.
>
> > Only if it rains.

---

## Images

Hub's own image shows: ![Hub's icon](/apple-touch-icon.png)

Another site's image is a link: ![A picture of the shed](https://example.com/shed.png)

One with no description: ![](https://example.com/unnamed.png)

## Collapsible sections

>>> Agent notes

This one is written with `>>>`.

- It can hold a list
- [x] and a task

| And | A table |
|-----|--------:|
| Yes | 1 |

>>>

+++ Agent notes (from a capture)

This one is written with `+++`, and has another inside it.

>>> Inner section

```
+++ Still code
+++
```

>>>

The end of the outer section.

+++

Text after the sections.

## Raw HTML

Shown as text, and nothing runs: <strong>not bold</strong> <img src="x" onerror="alert('Ran')">

<script>alert('Ran')</script>

<details open ontoggle="alert('Ran')"><summary>Not a section</summary>Text</details>

A link that would run something has no address: [Run](javascript:alert('Ran'))

## An unclosed marker

>>> This has no closing marker, so it's a nested quote.

The text after it still shows.
