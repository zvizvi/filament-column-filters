# Changelog

All notable changes to `filament-column-filters` will be documented in this file.

## 0.0.11 - 2026-12-08

- The filter trigger and popup no longer show up in the column manager. Filament 5.12.5 copies the column labels into it again right before rendering, by which time the headers were already decorated; they are now decorated after that copy is taken.

## Unreleased

- An empty number or date range on a relationship's column (`order.number`) no longer narrows the list. It used to ask for the relationship to exist, which hid every row without one.

## 0.0.10 - 2026-11-18

- The header icon is marked active from the filter's live state (`$wire.tableFilters`), not only from the render. The header is drawn once, so wherever it is not drawn again after a filter is applied or cleared - a relation manager, a table whose rows are refetched without its header (Villament) - the icon kept the state the page was first drawn with: still lit after clearing until the next reload, and never lit where the filter state is not in the URL.

## 0.0.9 - 2026-11-12

- A decorated column header label is a `ColumnFilterHeaderLabel`: HTML for the table header, and `HasLabel::getLabel()` with the column's own plain label for everything else that reads it - an export heading row read the popup's markup (its options, its placeholders) as the column's name.

## 0.0.8 - 2026-11-12

- Automatic mode: `FilamentColumnFiltersPlugin::make()->automatic()` gives every text column that names no filter of its own the one that fits it — a select when the table already has a SelectFilter on the attribute or the attribute is cast to a backed enum (its cases and labels become the options), a date range for a date/time database column, a number range for a numeric one (keys excluded), and a search for a searchable column or a text database column. Anything else (an accessor, a computed state, an image) gets none. A column that names a filter keeps it; `->withoutColumnFilter()` keeps one out.

## 0.0.5 - 2026-07-26

- New `Concerns\HasColumnFilters` trait, for pages whose table is built outside a Livewire request. The generated filters are registered from Livewire's mount/hydrate/call/render events; code that instantiates a page and reads `getTable()` directly fires none of them, so the filters never reached the table there and applying one failed with "The filter [cf_x] does not exist." The trait registers — and decorates — from the component's own boot instead, which both paths run.

## 0.0.4 - 2026-07-26

- Dark mode: the header filter icon no longer stays at the white-background accent shade when it is active or its panel is open — the highlighted states and the active dot step up to `--primary-400` / `--primary-300`.

## 0.0.3 - 2026-07-24

- The header filter icon is now highlighted while its popup is open, so the open column is obvious. Themeable via `--fcf-trigger-color-open` / `--fcf-trigger-bg-open`.

## 0.0.2 - 2026-07-24

- Theming: every colour is exposed as an `--fcf-*` CSS variable, overridable on `:root` and `.dark`. Most derive from `--fcf-accent`, which defaults to the panel's primary colour.
- The column header icon is lighter when idle, and dark mode no longer inherits the shade picked for a white background.

## 0.0.1 - 2026-07-24

- Initial release: Excel-style column header filters (search, date range with quick presets, single/multi select) with syncing to regular Filament table filters. English + Hebrew translations, RTL support.
