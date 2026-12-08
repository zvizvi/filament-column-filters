<?php

namespace Zvizvi\FilamentColumnFilters;

use Error;
use Filament\Facades\Filament;
use Filament\Tables\Columns\Column;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Component;
use WeakMap;
use Zvizvi\FilamentColumnFilters\Filters\ColumnFilter;

use function Livewire\after;
use function Livewire\before;
use function Livewire\on;

class FilamentColumnFilters
{
    /**
     * @var WeakMap<Column, ColumnFilter> | null
     */
    protected static ?WeakMap $registry = null;

    /**
     * The label each decorated column carried before its decoration.
     *
     * @var WeakMap<Column, string | Htmlable> | null
     */
    protected static ?WeakMap $decorated = null;

    /**
     * Columns kept out of automatic mode with `->withoutColumnFilter()`.
     *
     * @var WeakMap<Column, true>|null
     */
    protected static ?WeakMap $excluded = null;

    public static function registerColumnMacro(): void
    {
        if (Column::hasMacro('columnFilter')) {
            return;
        }

        Column::macro('columnFilter', function (ColumnFilter $filter) {
            /** @var Column $this */
            FilamentColumnFilters::attach($this, $filter);

            return $this;
        });

        // Keeps a column out of automatic mode.
        Column::macro('withoutColumnFilter', function () {
            /** @var Column $this */
            FilamentColumnFilters::exclude($this);

            return $this;
        });
    }

    /**
     * Filters must be registered on the table before Livewire updates, calls
     * and rendering, so we process the table as early as possible on every
     * request. All listeners are idempotent; Livewire's own lifecycle
     * listeners (which build the table) are registered first, so by the time
     * these run the table is available.
     *
     * Livewire's event bus is bound to the application instance, so this must
     * run on every boot of the service provider (no static guard).
     *
     * These cover every path Filament itself takes, but they are still REQUEST
     * events: a driver that builds the table headlessly, with no Livewire
     * request behind it, fires none of them. Such a page opts into
     * `Concerns\HasColumnFilters`, which calls processComponent() from a boot
     * hook that both paths run.
     */
    public static function registerLivewireListeners(): void
    {
        on('mount', function ($component) {
            static::processComponent($component);
        });

        on('hydrate', function ($component) {
            static::processComponent($component);
        });

        on('call', function ($component, $method = null, $params = null) {
            static::processComponent($component);
            static::handleFilterRemovalCall($component, $method, is_array($params) ? $params : []);
        });

        // Filament (5.12.5+) copies the column labels into the column manager
        // from a `rendering` hook, which Livewire runs on this same event, and
        // draws them there as HTML. The headers therefore carry their own
        // labels while the hooks run - a component decorated from its boot
        // included - and are decorated once all of them are done.
        before('render', function ($component) {
            static::restoreColumnLabels($component);
        });

        after('render', function ($component) {
            static::processComponent($component, decorate: true);
        });
    }

    public static function attach(Column $column, ColumnFilter $filter): void
    {
        static::registry()->offsetSet($column, $filter);
    }

    public static function exclude(Column $column): void
    {
        static::excludedRegistry()->offsetSet($column, true);
    }

    public static function isExcluded(Column $column): bool
    {
        return static::excludedRegistry()->offsetExists($column);
    }

    /**
     * Whether the current panel runs the plugin in automatic mode.
     */
    public static function isAutomatic(): bool
    {
        // The default panel when none is current yet: a component can be
        // mounted before the panel middleware has run (a test, a headless
        // driver), and a single-panel app means that panel either way.
        $panel = Filament::getCurrentOrDefaultPanel();

        if ($panel === null || ! $panel->hasPlugin('filament-column-filters')) {
            return false;
        }

        $plugin = $panel->getPlugin('filament-column-filters');

        return $plugin instanceof FilamentColumnFiltersPlugin && $plugin->isAutomatic();
    }

    public static function getColumnFilter(Column $column): ?ColumnFilter
    {
        return static::registry()->offsetExists($column)
            ? static::registry()->offsetGet($column)
            : null;
    }

    /**
     * Register the auto-generated table filters for configured columns and,
     * on render, decorate the column headers with the filter trigger + popup.
     *
     * Public and idempotent by design: it is both what the Livewire listeners
     * call and the entry point for anything driving a table outside a Livewire
     * request. Call it once the component's table exists — see
     * `Concerns\HasColumnFilters` for the supported way to do that.
     */
    public static function processComponent(mixed $component, bool $decorate = false): void
    {
        if (! $component instanceof Component || ! $component instanceof HasTable) {
            return;
        }

        try {
            $table = $component->getTable();
        } catch (Error) {
            // The table has not been booted yet; a later listener will retry.
            return;
        }

        $isAutomatic = static::isAutomatic();

        foreach ($table->getColumns() as $column) {
            $config = static::getColumnFilter($column);

            if ($config === null && $isAutomatic && ! static::isExcluded($column)) {
                $config = AutomaticColumnFilters::for($column, $table);

                if ($config !== null) {
                    static::attach($column, $config);
                }
            }

            if ($config === null) {
                continue;
            }

            $filterName = $config->getTargetFilterName($column);
            $targetFilter = $table->getFilter($filterName);

            if ($targetFilter === null && ! $config->isSyncingWithExisting()) {
                // A matching regular filter (same name or, for selects, same
                // attribute) is synced with automatically, so the popup and
                // the regular filter share one state and one indicator.
                $existingFilter = $config->findExistingFilter($table, $column);

                if ($existingFilter !== null) {
                    $filterName = $existingFilter->getName();
                    $targetFilter = $existingFilter;
                } else {
                    // Otherwise a filter is generated. It exists only in the
                    // header popup and its indicators: it is registered after
                    // the filters form schema was built and cached, so it
                    // never renders in the standard filters dropdown.
                    $targetFilter = $config->makeTableFilter($column);
                    $table->pushFilters([$targetFilter]);

                    static::seedFilterState($component, $filterName, $config->getDefaultState());
                }
            }

            if ($decorate) {
                static::decorateColumnHeader($component, $table, $column, $config, $filterName, $targetFilter);
            }
        }
    }

    /**
     * Generated filters have no fields in the (cached) filters form, so
     * Filament's own removeTableFilter() cannot reset their state — the
     * indicator's remove button would silently do nothing. The state is
     * reset here instead, before the Livewire call runs.
     *
     * @param  array<int, mixed>  $params
     */
    protected static function handleFilterRemovalCall(mixed $component, ?string $method, array $params): void
    {
        if (! in_array($method, ['removeTableFilter', 'removeTableFilters'], true)) {
            return;
        }

        if (! $component instanceof Component || ! $component instanceof HasTable) {
            return;
        }

        try {
            $table = $component->getTable();
        } catch (Error) {
            return;
        }

        foreach ($table->getColumns() as $column) {
            $config = static::getColumnFilter($column);

            if ($config === null || $config->isSyncingWithExisting()) {
                continue;
            }

            $filterName = $config->getTargetFilterName($column);

            // Auto-synced filters (matched existing regular filters) reset
            // through the filters form like any regular filter; only
            // generated filters, which exist under the generated name, need
            // manual resetting.
            if ($table->getFilter($filterName) === null) {
                continue;
            }

            if ($method === 'removeTableFilter' && ($params[0] ?? null) !== $filterName) {
                continue;
            }

            $defaultState = $config->getDefaultState();
            $field = $method === 'removeTableFilter' ? ($params[1] ?? null) : null;

            foreach (['tableFilters', 'tableDeferredFilters'] as $property) {
                if (! property_exists($component, $property)) {
                    continue;
                }

                $state = $component->{$property} ?? [];

                if ($field !== null && array_key_exists($field, $defaultState)) {
                    $state[$filterName][$field] = $defaultState[$field];
                } else {
                    $state[$filterName] = $defaultState;
                }

                $component->{$property} = $state;
            }
        }
    }

    /**
     * Seed the default state for a generated filter without touching any
     * existing filter state.
     *
     * @param  array<string, mixed>  $defaultState
     */
    protected static function seedFilterState(Component $component, string $filterName, array $defaultState): void
    {
        foreach (['tableFilters', 'tableDeferredFilters'] as $property) {
            if (! property_exists($component, $property)) {
                continue;
            }

            $state = $component->{$property} ?? [];

            if (! array_key_exists($filterName, $state)) {
                $state[$filterName] = $defaultState;

                $component->{$property} = $state;
            }
        }
    }

    /**
     * Give decorated columns their own labels back, until they are decorated
     * again.
     */
    protected static function restoreColumnLabels(mixed $component): void
    {
        if (! $component instanceof Component || ! $component instanceof HasTable) {
            return;
        }

        try {
            $table = $component->getTable();
        } catch (Error) {
            return;
        }

        foreach ($table->getColumns() as $column) {
            if (! static::decoratedRegistry()->offsetExists($column)) {
                continue;
            }

            $column->label(static::decoratedRegistry()->offsetGet($column));

            static::decoratedRegistry()->offsetUnset($column);
        }
    }

    protected static function decorateColumnHeader(
        Component & HasTable $component,
        Table $table,
        Column $column,
        ColumnFilter $config,
        string $filterName,
        mixed $targetFilter,
    ): void {
        if (static::decoratedRegistry()->offsetExists($column)) {
            return;
        }

        // getLabel() already applies translateLabel() here, so the flag must
        // be turned off afterwards — otherwise Filament would pass the
        // HtmlString wrapper to the translator, which only accepts strings.
        $label = $column->getLabel();
        $labelHtml = $label instanceof Htmlable ? $label->toHtml() : e($label);

        static::decoratedRegistry()->offsetSet($column, $label);

        $state = $component->getTableFilterState($filterName);

        // The popup must bind to the resolved filter name, which may be an
        // auto-detected existing filter rather than the generated name.
        $popupConfig = $config->getPopupConfig($column, $table, $targetFilter);
        $popupConfig['filterName'] = $filterName;

        $html = view('filament-column-filters::column-filter-header', [
            'labelHtml' => $labelHtml,
            'type' => $config->getType(),
            'config' => $popupConfig,
            'isActive' => static::hasActiveState($state),
        ])->render();

        $plainLabel = $label instanceof Htmlable
            ? trim(html_entity_decode(strip_tags($label->toHtml()), ENT_QUOTES | ENT_HTML5))
            : (string) $label;

        $column
            ->label(new ColumnFilterHeaderLabel($html, $plainLabel))
            ->translateLabel(false)
            ->extraHeaderAttributes(['class' => 'fcf-th'], merge: true);
    }

    /**
     * @return WeakMap<Column, ColumnFilter>
     */
    protected static function registry(): WeakMap
    {
        return static::$registry ??= new WeakMap;
    }

    /**
     * @return WeakMap<Column, true>
     */
    protected static function excludedRegistry(): WeakMap
    {
        return static::$excluded ??= new WeakMap;
    }

    /**
     * @return WeakMap<Column, string | Htmlable>
     */
    protected static function decoratedRegistry(): WeakMap
    {
        return static::$decorated ??= new WeakMap;
    }

    protected static function hasActiveState(mixed $state): bool
    {
        if (! is_array($state)) {
            return filled($state);
        }

        foreach ($state as $value) {
            if (is_array($value) ? $value !== [] : filled($value)) {
                return true;
            }
        }

        return false;
    }
}
