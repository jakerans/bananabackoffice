<?php

namespace App\Support\Projects;

use App\Enums\Permission;
use App\Models\ProjectInvoice;
use App\Models\User;
use App\Support\Sales\AppointmentDays;
use Illuminate\Support\Facades\URL;

/** A return path to an authorized queue, built solely from named routes and validated filters. */
final class ProjectQueueReturn
{
    /** @param array<string, mixed> $query
     * @return array<string, string>
     */
    public static function parameters(array $query, User $viewer): array
    {
        $queue = $query['queue'] ?? null;
        if ($queue === 'awaiting-costs' && $viewer->can(Permission::ProductionAccess)) {
            return ['queue' => 'awaiting-costs'];
        }
        if ($queue === 'home' && ($viewer->locationsWhere(Permission::ProductionAccess)->isNotEmpty()
            || $viewer->canAny([Permission::SalesAccess, Permission::FinanceAccess]))) {
            return ['queue' => 'home'];
        }
        if ($queue === 'sales-calendar') {
            return self::calendarParameters($query, $viewer);
        }
        $location = $query['queue_location'] ?? null;
        $permission = match ($queue) {
            'production', 'schedule', 'warranty' => Permission::ProductionAccess,
            'receivables', 'job-costing' => Permission::FinanceAccess,
            default => null,
        };

        if ($permission === null || (! is_string($location) && ! is_int($location))) {
            return [];
        }

        $locations = $viewer->locationsWhere($permission);
        $allFinanceLocations = in_array($queue, ['receivables', 'job-costing'], true) && $location === 'all';
        if ($locations->isEmpty() || (! $allFinanceLocations && ! $locations->contains(fn ($item): bool => (string) $item->id === (string) $location))) {
            return [];
        }

        $context = ['queue' => (string) $queue, 'queue_location' => (string) $location];
        if ($queue === 'receivables') {
            $lookup = $query['queue_find'] ?? null;
            if (is_string($lookup) && trim($lookup) !== '' && mb_strlen($lookup) <= ProjectInvoice::NUMBER_LENGTH) {
                $context['queue_find'] = trim($lookup);
            }
            foreach (OutstandingBalances::sections() as $section) {
                $key = 'queue_'.$section.'Page';
                $page = filter_var($query[$key] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 2, 'max_range' => intdiv(PHP_INT_MAX, OutstandingBalances::PER_PAGE)]]);
                if ($page !== false) {
                    $context[$key] = (string) $page;
                }
            }
        }
        $week = $query['queue_week'] ?? null;
        if ($queue === 'schedule' && is_string($week) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $week, $parts) && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            $context['queue_week'] = $week;
            foreach (['queue_view' => ['day', 'week', 'month'], 'queue_status' => ['waiting', 'active', 'finished', 'unassigned', 'overdue'], 'queue_mine' => ['1']] as $key => $allowed) {
                if (in_array($query[$key] ?? null, $allowed, true)) {
                    $context[$key] = $query[$key];
                }
            }
            $crew = filter_var($query['queue_crew'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($crew !== false) {
                $context['queue_crew'] = (string) $crew;
            }
        }

        return $context;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, string>
     */
    private static function calendarParameters(array $query, User $viewer): array
    {
        $view = $query['queue_view'] ?? null;
        if (! $viewer->can(Permission::SalesAccess) || ! in_array($view, ['list', 'day', 'week', 'month'], true)) {
            return [];
        }

        $context = ['queue' => 'sales-calendar', 'queue_view' => $view];
        if ($view !== 'list') {
            $date = $query['queue_date'] ?? null;
            if (! is_string($date) || ! preg_match('/^([1-9]\d{3})-(\d{2})-(\d{2})$/D', $date, $parts)
                || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                return [];
            }
            $context['queue_date'] = $date;
        }

        $location = null;
        if (isset($query['queue_location'])) {
            $location = filter_var($query['queue_location'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($location === false || (! $viewer->locationsWhere(Permission::ViewLeads)->contains($location)
                && ! $viewer->locationsWhere(Permission::ManageAppointments)->contains($location))) {
                return [];
            }
            $context['queue_location'] = (string) $location;
        }

        if (isset($query['queue_estimator'])) {
            $estimator = filter_var($query['queue_estimator'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($estimator === false || ! AppointmentDays::calendar($viewer, $location)->where('salesperson_id', $estimator)->exists()) {
                return [];
            }
            $context['queue_estimator'] = (string) $estimator;
        }

        return $context;
    }

    /** @param array<string, string> $parameters
     * @return array{label:string, url:string, route:string}|null
     */
    public static function link(array $parameters): ?array
    {
        if (($parameters['queue'] ?? null) === 'home') {
            return ['label' => __('My work today'), 'url' => route('dashboard'), 'route' => 'dashboard'];
        }

        if (($parameters['queue'] ?? null) === 'sales-calendar') {
            $filters = array_filter([
                'location' => $parameters['queue_location'] ?? null,
                'view' => $parameters['queue_view'],
                'date' => $parameters['queue_date'] ?? null,
                'month' => $parameters['queue_view'] === 'month' ? substr($parameters['queue_date'], 0, 7) : null,
                'estimator' => $parameters['queue_estimator'] ?? null,
            ]);

            return ['label' => __('Sales calendar'), 'url' => route('sales.calendar', $filters), 'route' => 'sales.calendar'];
        }

        if (($parameters['queue'] ?? null) === 'awaiting-costs') {
            return ['label' => __('Jobs awaiting costs'), 'url' => route('production.awaiting-costs'), 'route' => 'production.awaiting-costs'];
        }

        $target = match ($parameters['queue'] ?? null) {
            'production' => ['production.workspace', __('Production jobs')],
            'job-costing' => ['finance.job-costing', __('Job costing')],
            'warranty' => ['production.warranty', __('Warranty cases')],
            'schedule' => ['production.schedule', __('Production schedule')],
            'receivables' => ['finance.receivables', __('Receivables')],
            default => null,
        };
        if ($target === null) {
            return null;
        }

        $filters = array_filter(['location' => $parameters['queue_location'], 'from' => $parameters['queue_week'] ?? null]);
        if ($parameters['queue'] === 'schedule') {
            foreach (['view', 'status', 'crew', 'mine'] as $filter) {
                if (isset($parameters['queue_'.$filter])) {
                    $filters[$filter] = $parameters['queue_'.$filter];
                }
            }
        }
        if ($parameters['queue'] === 'job-costing' && $parameters['queue_location'] === 'all') {
            unset($filters['location']);
        }
        if ($parameters['queue'] === 'receivables') {
            if (isset($parameters['queue_find'])) {
                $filters['find'] = $parameters['queue_find'];
            }
            foreach (OutstandingBalances::sections() as $section) {
                $name = $section.'Page';
                if (isset($parameters['queue_'.$name])) {
                    $filters[$name] = $parameters['queue_'.$name];
                }
            }
        }

        return ['label' => $target[1], 'url' => route($target[0], $filters), 'route' => $target[0]];
    }

    /** @param array<string, string> $parameters */
    public static function carry(string $url, array $parameters): string
    {
        if ($parameters === []) {
            return $url;
        }

        [$path, $anchor] = array_pad(explode('#', $url, 2), 2, null);

        return URL::query($path, $parameters).($anchor === null ? '' : '#'.$anchor);
    }
}
