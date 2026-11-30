# Slice 44: color management

From the first walkthrough on production
([walkthrough-2026-11-23.md](walkthrough-2026-11-23.md)): pick from the
areas in the accepted estimate; one color for all or a number of colors per
area; manufacturer, sheen and product chosen from lists. "Go ahead"
(decision 240). Built 2026-11-30 (decision 242).

## As built

Adding a color on a job (**Colors**, **Add a color**):

- **Where this color goes** lists the rooms of the estimate option the
  customer signed, to tick. **The whole job** ticks them all: one color for
  everything. The color is added to each room ticked, one line each, as the
  Color Specification always kept them. For rooms that differ, add another
  color and tick those. A room not on the estimate is typed in beside them.
- **Surface** offers the work of the rooms ticked, in the customer's words
  ("Paint walls"), and still takes anything typed.
- **Manufacturer** is chosen from the manufacturers of the price book's
  paints; **Product** from that manufacturer's paints. Each list ends with
  **Another: type it in**.
- **Sheen** was a list already.

A job not sold from an estimate, or a price book with no manufacturers on
its paints, keeps the form as it was. Nothing about versions, approval or
the work order changes: the colors are kept as they always were.

## Not in this slice

- Color names and codes are still typed: there is no list of each
  manufacturer's colors.
- A paint's sheen is not kept in the price book, so the sheen does not
  follow from the product.

## Code

`App\Support\Projects\ColorChoices`,
`resources/views/pages/projects/⚡colors.blade.php`; tests in
`tests/Feature/Projects/ColorChoicesTest.php`.
