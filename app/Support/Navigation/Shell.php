<?php

namespace App\Support\Navigation;

use App\Models\Appointment;
use App\Models\Estimate;
use App\Models\Lead;
use App\Models\Location;
use App\Models\Project;
use App\Models\User;
use App\Support\Access\CurrentLocation;
use App\Support\Access\LocationContext;
use App\Support\Projects\ProjectQueueReturn;
use App\Support\Sales\VisitContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;

/**
 * Everything the application shell needs to draw itself for the signed-in staff member.
 */
class Shell
{
    /** @var array<string, string>|null */
    private ?array $queueContext = null;

    private ?string $navigationRoute = null;

    /**
     * Remembers which center the staff member was last in. It only decides which
     * menu is drawn around a shared page; it never grants access to anything.
     */
    public const string LAST_CENTER_KEY = 'backoffice.center';

    public function __construct(
        private Request $request,
        private Navigation $navigation,
        private CurrentLocation $currentLocation,
    ) {}

    public function user(): User
    {
        return $this->request->user();
    }

    /**
     * Get the centers the staff member may open in their current location.
     *
     * @return list<NavigationItem>
     */
    public function centers(): array
    {
        return $this->navigation->centersFor($this->user());
    }

    /**
     * Get the external surfaces the staff member may open in their current location.
     *
     * @return list<NavigationItem>
     */
    public function externalSurfaces(): array
    {
        return $this->navigation->externalSurfacesFor($this->user());
    }

    /**
     * Get the navigation destination the current page belongs to.
     *
     * A shared page, such as Leads, sits in more than one center's menu. It is
     * shown under a center the staff member may open, preferring the one they
     * were last in, so the menu around the page does not jump unexpectedly.
     */
    public function currentDestination(): ?NavigationItem
    {
        $user = $this->user();

        $candidates = array_values(array_filter(
            $this->navigation->destinationsForRoute($this->navigationRoute()),
            fn (NavigationItem $destination): bool => $this->navigation->allows($user, $destination),
        ));

        if ($candidates === []) {
            return null;
        }

        $session = $this->request->hasSession() ? $this->request->session() : null;
        $lastDestinationId = $session?->get(self::LAST_CENTER_KEY);

        if ($lastDestinationId === 'settings') {
            $lastDestinationId = 'company';
        }

        $destination = collect($candidates)->firstWhere('id', $lastDestinationId) ?? $candidates[0];

        $session?->put(self::LAST_CENTER_KEY, $destination->id);

        return $destination;
    }

    /**
     * Get the section of a center the current page sits inside, when that section has pages of its own.
     */
    public function currentSection(NavigationItem $center): ?NavigationItem
    {
        return collect($center->children)->first(
            fn (NavigationItem $section): bool => $section->children !== [] && $this->isWithin($section),
        );
    }

    /**
     * Get the page a section opens on for this staff member: itself when it has
     * a page, otherwise its first sub-section they may open.
     */
    public function landingFor(NavigationItem $section): ?NavigationItem
    {
        if ($section->isReachable()) {
            return $section;
        }

        return $section->children === [] ? null : $this->navigation->landingFor($this->user(), $section);
    }

    /** Use the same destination and permission for a shortcut as for its menu item. */
    public function shortcutUrl(string $id): ?string
    {
        $item = $this->navigation->find($id);

        return $item !== null && $item->route !== null && $this->navigation->allows($this->user(), $item)
            ? route($item->route) : null;
    }

    public function isCurrent(NavigationItem $item): bool
    {
        $routeName = $this->navigationRoute();

        return $routeName !== null && $item->ownsRoute($routeName);
    }

    public function estimateDirectoryUrl(): ?string
    {
        $url = $this->shortcutUrl('sales.estimates');
        $filters = $this->estimateReturnContext();
        if (($filters['from'] ?? null) !== 'estimates') {
            return $url;
        }

        unset($filters['from']);

        return $url && $filters ? route('estimates.index', $filters) : $url;
    }

    /** @return array<string, int|string> */
    public function estimateReturnContext(): array
    {
        if ($this->request->query('from') === 'visits' && $this->shortcutUrl('sales.workspace.today')) {
            $who = $this->request->query('who');

            return is_string($who) && ($who === 'everyone' || ctype_digit($who))
                ? ['from' => 'visits', 'who' => $who]
                : ['from' => 'visits'];
        }

        if ($this->request->query('from') !== 'estimates') {
            return [];
        }

        $filters = array_filter($this->request->only([
            'type', 'status', 'sort', 'direction', 'fromDate', 'toDate', 'estimator', 'minimum', 'maximum', 'archived',
        ]), static fn (mixed $value): bool => is_string($value) && $value !== '');

        if ($this->request->integer('page') > 1) {
            $filters['page'] = $this->request->integer('page');
        }

        return ['from' => 'estimates', ...$filters];
    }

    /** @return list<array{label:string, url:string}> */
    public function pageParents(?NavigationItem $destination): array
    {
        $links = [['label' => 'Home', 'url' => route('dashboard')]];
        if ($destination?->route !== null) {
            $links[] = ['label' => $destination->label, 'url' => route($destination->route)];
        }

        $queue = ProjectQueueReturn::link($this->queueContext());
        if ($queue !== null && $destination !== null) {
            $links[] = ['label' => $queue['label'], 'url' => $queue['url']];
        } elseif ($destination !== null) {
            foreach ($destination->flatten() as $item) {
                if ($item !== $destination && $item->route !== null && $item->route !== $this->request->route()?->getName()
                    && $this->isCurrent($item) && $this->navigation->allows($this->user(), $item)) {
                    $links[] = ['label' => $item->label, 'url' => route($item->route)];
                }
            }
        }

        $record = $this->request->route('project') ?? $this->request->route('lead');
        if (($record instanceof Project || $record instanceof Lead) && $record->account !== null
            && $this->user()->can('view', $record) && $this->user()->can('viewJourney', $record->account)
            && (! $record instanceof Project || $this->user()->can('viewOnJourney', [$record, $record->account_id]))) {
            $selection = $record instanceof Project ? ['project' => $record->id] : ['lead' => $record->id];
            if ($this->request->routeIs('leads.estimate')) {
                $selection['stage'] = 'estimate';
                $estimate = $this->request->route('estimate');
                $selection['appointment'] = $record instanceof Lead && $estimate instanceof Estimate
                    ? VisitContext::fromEstimateQuery($record, $estimate)
                    : ($this->request->integer('appointment') ?: null);
            } elseif (($visit = $this->request->route('appointment')) instanceof Appointment) {
                $selection['stage'] = 'appointment';
                $selection['appointment'] = $visit->id;
            }
            $links[] = ['label' => $record->account->display_name, 'url' => route('customers.journey', [
                'account' => $record->account_id, ...$selection, ...$this->queueContext(),
            ])];
        } elseif ($this->request->routeIs('leads.estimate') && $record instanceof Lead && $this->user()->can('view', $record)) {
            $links[] = ['label' => $record->displayName() ?? __('Lead'), 'url' => route('leads.show', $record)];
        }

        return $links;
    }

    /**
     * @param  array{label: string, url: string}  $parent
     * @return array{label: string, url: string}
     */
    public function estimateReturnLink(string $directory, array $parent): array
    {
        $context = $this->estimateReturnContext();
        if (($context['from'] ?? null) === 'estimates') {
            return ['label' => __('Back to Estimates'), 'url' => $directory];
        }

        if (($context['from'] ?? null) === 'visits' && $this->request->integer('appointment') > 0) {
            return [
                'label' => __('Back to Sales visits'),
                'url' => route('sales.workspace', ['who' => $context['who'] ?? null]).'#visit-'.$this->request->integer('appointment'),
            ];
        }

        return ['label' => __('Back to inquiry'), 'url' => $parent['url']];
    }

    private function navigationRoute(): ?string
    {
        if ($this->navigationRoute !== null) {
            return $this->navigationRoute;
        }

        if ($this->request->routeIs('leads.estimate') && $this->shortcutUrl('sales.estimates')) {
            return $this->navigationRoute = 'estimates.index';
        }

        return $this->navigationRoute = ProjectQueueReturn::link($this->queueContext())['route'] ?? $this->request->route()?->getName();
    }

    /** @return array<string, string> */
    private function queueContext(): array
    {
        return $this->queueContext ??= $this->request->routeIs('projects.*', 'customers.journey', 'customers.workspace', 'customers.show')
            ? ProjectQueueReturn::parameters($this->request->query(), $this->user()) : [];
    }

    /**
     * Determine whether the current page is this item or one of the pages beneath it.
     */
    public function isWithin(NavigationItem $item): bool
    {
        return collect($item->flatten())->contains(fn (NavigationItem $descendant): bool => $this->isCurrent($descendant));
    }

    public function locationContext(): ?LocationContext
    {
        return $this->currentLocation->context($this->user());
    }

    /**
     * Get the locations the staff member may switch to.
     *
     * @return Collection<int, Location>
     */
    public function locationOptions(): Collection
    {
        return $this->currentLocation->options($this->user());
    }

    public function canViewAllLocations(): bool
    {
        return $this->user()->canViewAllLocations();
    }

    /**
     * The switcher is only worth showing when there is something to switch to.
     */
    public function canSwitchLocation(): bool
    {
        return $this->locationOptions()->count() + ($this->canViewAllLocations() ? 1 : 0) > 1;
    }
}
