# Design System — Application Decisions

The visual authority is
`docs/reference/brand/Banana-Backoffice-Application-Design-System.pdf`. This
document records how that guide is applied in code. If the two disagree, the PDF
wins and this document is corrected.

## Principles (from the guide)

- 90% calm professional application, 10% unmistakable Banana personality.
- CRM screenshots define layout and density. Banana defines visual identity.
- When in doubt: clarity, speed and consistency over decoration.
- The test: without the logo the interface should still feel intentional, and no
  employee should have to fight the brand to do their job.

## Staff and homeowner references

Follow the [approved design direction](decisions.md#staff-and-homeowner-design-direction-2026-12-28).
Use Jobber as the layout reference for staff work, including the estimator's
workspace. Use PaintScout as the presentation reference when the estimator
turns the tablet toward the homeowner or the homeowner opens the estimate
link. Keep Banana branding on both sides. On the Customer page, place
the selected work and owner alongside the next action. Use the single
stage bar to move between departments and local links to move within
the work. Keep contact and property information close to the brief.
Use the available width for work orders and estimating, with the same
reading order and controls on small screens.

### Staff lists and reports (2026-12-29)

Use the shared staff shell. Calendar and Schedule shortcuts follow the
same permissions as the centers. Flux page and section headings inherit
Poppins. Use `x-workspace-filters` to group filters above results on
performance boards, the crew directory and Audit Log. Keep labels visible
and let the controls wrap. Staff and settings lists use `staff-records`
on Flux tables to place actions beneath the record on narrow screens.
Keep comparative financial grids aligned by period and location.
On phones, the Executive Board shows one selected column at a time.

Use day views for field actions. Month and week layouts should open the
relevant day or record. Dragging prepares dates for review. Keep a visible
keyboard and touch path to the same form. Crew documents retain their
own print rules and never inherit staff controls.

## Estimating

Follow the [PaintScout v2 decision](decisions.md#paintscout-v2-estimating-direction-2026-12-19)
for the estimate workspace, including the
[room and template update](decisions.md#paintscout-v2-room-editing-and-quote-templates-2026-12-21).
[Phase 1](decisions.md#banana-estimating-navigation-phase-1-2026-12-23)
uses the shared Banana header, logo, sidebar and mobile menu for both
the Estimates list and the editor. Keep the active section visible.
The list uses the regular staff typography, Cream canvas, Card surfaces,
teal links and yellow New Estimate button. Keep the compact sidebar
option on both pages.
[Phase 2](decisions.md#banana-estimating-workspace-phase-2-2026-12-23)
extends these styles into the staff workspace and dialogs. Use Outfit
for body text and Poppins for headings and actions. Yellow marks primary
actions and the active document tab. Use teal for links and keyboard focus.

[Phase 3](decisions.md#banana-customer-estimates-phase-3-2026-12-23)
uses the same palette and web typography for the customer estimate and
agreement. Keep the Banana Painting identity and customer navigation.
Show selected extras in teal and highlight totals and deposits in pale
yellow. Keep signature fields white. Use email-safe fonts in HTML mail
and embedded DejaVu Sans in the PDF. Print with dark labels that remain
legible when browser background printing is disabled.

Use tabular amounts with cents, a right
Details column and separate Estimate and Options tables inside each area.
At tablet widths use the document menu, a Details shortcut and a full-width
total. Keep the painting logo, sticky preview total and yellow Accept
Estimate action. Give preview controls a separate row on smaller screens
so they leave agreement links clear.

Use Send with Preview/Accept first in the split menu for an editable
estimate. Center the email composer with From, To, subject, a compact
formatting bar and a message. Cancel sits at left and Preview and Send
Estimate at right. Returning from Preview restores the draft. Show
Estimator Notes in the document, with a staff-only hint. Keep the
homeowner link free of staff navigation and editing actions.

## Color tokens (from the guide)

| Token | Value | Use |
| --- | --- | --- |
| Banana Yellow | `#FFD21F` | Primary action, current-item marker. An accent, never a large background. |
| Ink | `#111111` | Header, text, structure. |
| Cream | `#FFF8E8` | Workspace background. |
| Card | `#FFFCF4` | Surfaces: cards, tables, panels. |
| Wall Teal | `#17707A` | Restrained secondary emphasis; focus rings. |

## Typography (from the guide)

| Role | Typeface | Rule |
| --- | --- | --- |
| Navigation, buttons | Poppins 600–800 | Straight, compact, legible. |
| Body, forms, tables | Outfit 400–600 | The default. |
| Money, dates, customer data | Outfit, tabular numerals | Straight and aligned. |
| Branded display | Knewave 400 | Center landing pages, onboarding, selected empty states only. |
| Handwritten accent | Permanent Marker 400 | Rare decorative aside only. |

## Shell (from the guide)

- The compact ink header carries the brand, working location, notices and account.
- The left menu shows Home and the Centers the employee can enter. The
  selected Center exposes its pages. Use the same menu on smaller screens
  through the Menu control. Indicate the current item with text weight, a
  visible marker and accessible state.
- Staff pages use a breadcrumb above the page heading. Home opens directly
  on daily work. Printing and homeowner presentations omit staff navigation.
- Workspace: Cream canvas, Card surfaces, wide enough for real tables and boards.
- Page actions: one clear Yellow primary action; secondary actions recede.
- Location switching: authorized locations only; All Locations needs explicit permission.

## Components (from the guide)

| Component | Rule |
| --- | --- |
| Buttons | Yellow primary. Ink strong secondary when justified. Card or outline ordinary secondary. Direct labels. |
| Cards | Restrained radius and shadow. Never tilted. One treatment per region. |
| Tables | Straight grid, useful sorting and filtering, aligned numbers, visible row actions. No decoration. |
| Forms | Label above, helper text below, error beside the field. Teal focus. Yellow main submit. |
| Status chips | Compact, text-labelled, semantic. Color supports the label, never replaces it. |
| Modals, drawers | Focused tasks only. No long workflows in small modals. |
| Empty states | The best place for a small Banana doodle or a display-font moment. |
| Dashboards | Real metrics only. Never invent analytics to fill a layout. |

## Hard guardrails (from the guide)

- Never Knewave or handwriting for money, dates, customer names, table headers,
  form labels, legal language, pricing, margins, payroll, commissions or errors.
- Never make a critical control playful enough to be ambiguous.
- Never rotate anything decoratively inside dense data areas.
- Readable contrast, visible keyboard focus, generous click targets, text or icon
  labels for state. Never communicate status by color alone.

Personality belongs on: center landing pages, onboarding, empty states, success
confirmations. It stays away from: customer tables, estimate line items,
scheduling grids, financial reports, payroll, commissions, job costing, error
states, legal and proposal terms, dense forms.

## Implementation decisions

Status: **Approved** (2026-10-04).

1. **Tokens in one place.** Colors and fonts are declared once in
   `resources/css/app.css` as Tailwind theme tokens. No hex values in templates.
2. **Flux accent is Banana Yellow with Ink text.** Flux's "primary" button then
   follows the guide automatically. Ink on Yellow is high contrast.
3. **Yellow is never used for text on Cream or Card.** The contrast is too low to read.
4. **Light theme only.** The guide defines a light workspace and no dark palette.
   The starter kit's dark mode and Appearance page are removed rather than left
   half-styled. A dark theme can be designed later.
5. **Fonts load through the font loader already in the starter kit.** All four
   typefaces are free and open-licensed, are downloaded at build time and served
   from this application. No new package.
6. **Tabular numerals** on every money, quantity and date column.
7. **Status colors.** The guide names five colors and asks for semantic chips but
   does not define success, warning or danger hues. In use: green for active, amber
   for invited or pending, grey for inactive, always with a text label and an icon,
   and only for status.
8. **The shell is one layout**, `resources/views/layouts/app.blade.php`, with its
   parts in `resources/views/components/shell/`. The starter kit's sidebar and
   header layouts are retired.
9. **Tables use the free Flux table.** Nothing built so far needs Flux Pro.
10. **The Ink header is the only dark region.** It carries a `dark` class so Flux
    draws its controls for a dark surface there; the rest of the interface is light.
11. **Display type appears in two places only so far:** the home page greeting and
    the empty state on a section that is not built yet. Section titles are straight
    Poppins, because a section page is an operational page. Center landing pages,
    which the guide lists as a place for display type, no longer exist.
12. **The header brand is the supplied Banana Backoffice horizontal logo**, used
    unaltered (2026-10-04). Its lettering is dark, so it sits on a Cream block at the
    start of the Ink header, the same place the guide's mock-up puts its brand
    block. The header height is unchanged. The brand mark is never redrawn in HTML.
    Open: a version of the logo made for dark backgrounds would let it sit directly
    on Ink; the guidelines sheet shows one, but no such file has been supplied.
13. **The favicon, touch icon and in-page icon are the supplied Banana Backoffice
    icon files**, used unaltered (2026-10-04). The sign-in pages show the horizontal
    logo. Nothing derived from the public Banana Painting logos remains in the
    application. Note: the supplied touch icon has a transparent background, which
    some phones fill with black when the site is added to a home screen.
14. **Unbuilt sections in the second row** are muted and not clickable. "Coming
    soon" appears as a tooltip on hover and as hidden text for screen readers, so
    the state is never carried by color alone.
15. **Application confirmations use one styled Flux modal pattern** (2026-10-07).
    The safe Cancel action receives initial focus; keyboard focus stays in the
    dialog; Escape and Cancel dismiss it without a mutation and return focus to
    the trigger. The destructive action is explicit and visually dangerous.
    Livewire locks the pending record identifier, then the confirmation action
    resolves and authorizes that target again before using the existing domain
    action. Application templates do not use native `wire:confirm`,
    `window.confirm`, `alert` or `prompt`. Browser- and operating-system-owned
    permission prompts are not application UI and are never bypassed.

16. **Make the next step clear** (2026-12-19). Keep one primary action
    among alternatives and label recommendations in words. Show exceptions
    before routine work. A zero total is meaningful even when someone still
    needs to approve a payment. Keep the job number beside actions on a
    shared household and the period beside reporting figures.
17. **Keep keyboard focus visible.** On an unsuccessful intake submission
    focus the linked summary and retain matching field errors and entered
    values. A lookup should leave focus where the user placed it. Let long
    action labels wrap. At narrow widths keep the full accessible names of
    compact controls. Give wide grids their own focusable scroll region.

## Assets noted on inspection

- `docs/reference/brand/01`–`06` are the public **Banana Painting** logos (PNG only).
- Subcontractor work orders use the supplied horizontal Banana Painting logo
  on white. The application copy is `public/images/banana-painting-horizontal.png`.
  Use the same crew sheet for browser printing and PDF downloads.
- `Banana Backoffice Brand Guidelines.png` is a single sheet showing the logo
  variants, favicon sizes and colors together. It is a reference, not a source
  file, and nothing is cut out of it.
- The owner supplied the standalone **Banana Backoffice** files on 2026-10-04:
  `backoffice-logo-horizontal.png` (764 by 259, transparent, dark lettering), the
  icon in several sizes (`favicon.ico`, `favicon-16x16.png`, `favicon-32x32.png`,
  `favicon-48x48.png`, `icon-192.png`, `icon-512.png`, `apple-touch-icon.png`) and
  `backoffice-icon-source-1024.png`.
- Those files are copied into `public/` byte for byte. The copies in `public/` are
  part of the application and are committed; `docs/reference/` itself stays out of
  version control and nothing is served from it.
- Still not supplied: a logo for dark backgrounds, and vector (SVG) versions.
