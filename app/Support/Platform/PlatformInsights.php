<?php

namespace App\Support\Platform;

use App\Models\Invitation;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\RestaurantDailyOperation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only, cross-tenant metrics for the platform admin dashboard.
 *
 * Every figure is derived from data the product already writes (shifts,
 * orders, activity events, daily operations, roles, sessions) — no new
 * tracking and no migration. Queries are batched per restaurant-id list so a
 * page of N restaurants costs a fixed number of queries, never N+1.
 *
 * "Last access" of a person comes from the `sessions` table (the SPA runs on
 * Sanctum cookie sessions): it is the last request of a still-stored session,
 * so it is null once the session has been garbage-collected. Callers must
 * present it as "last session activity", not as an audit trail.
 */
class PlatformInsights
{
    /** Activity windows (days). */
    public const ACTIVE_DAYS = 7;

    public const IDLE_DAYS = 30;

    public const STATE_OPERATING = 'operating';

    public const STATE_ACTIVE = 'active';

    public const STATE_IDLE = 'idle';

    public const STATE_DORMANT = 'dormant';

    public const STATE_SUSPENDED = 'suspended';

    /**
     * Metrics for the given restaurants, keyed by restaurant id.
     *
     * @param  Collection<int, Restaurant>  $restaurants
     * @return array<int, array<string, mixed>>
     */
    public function forRestaurants(Collection $restaurants): array
    {
        $ids = $restaurants->pluck('id')->all();
        if ($ids === []) {
            return [];
        }

        $now = CarbonImmutable::now();
        $since7 = $now->subDays(7);
        $since30 = $now->subDays(30);

        $staff = $this->staffCounts($ids);
        $owners = $this->owners($restaurants);
        $onShift = $this->countBy('staff_shifts', $ids, fn ($q) => $q->whereNull('ended_at'));
        $shiftHours = $this->shiftHours($ids, $since30, $now);
        $orders7 = $this->countBy('orders', $ids, fn ($q) => $q->where('created_at', '>=', $since7)->where('status', '!=', Order::STATUS_CANCELLED));
        $orders30 = $this->countBy('orders', $ids, fn ($q) => $q->where('created_at', '>=', $since30)->where('status', '!=', Order::STATUS_CANCELLED));
        $activeDays = $this->activeDays($ids, $since30);
        $tables = $this->countBy('tables', $ids);
        $zones = $this->countBy('zones', $ids);
        $openSessions = $this->countBy('table_sessions', $ids, fn ($q) => $q->where('status', 'open'));
        $openDays = DB::table('restaurant_daily_operations')
            ->whereIn('restaurant_id', $ids)
            ->where('status', RestaurantDailyOperation::STATUS_OPEN)
            ->pluck('opened_at', 'restaurant_id');
        $lastActivity = $this->lastActivity($ids);
        // The wizard table ships with its own migration; the dashboard must keep working where it is not applied yet.
        $setup = Schema::hasTable('restaurant_setup_wizards')
            ? DB::table('restaurant_setup_wizards')->whereIn('restaurant_id', $ids)->pluck('status', 'restaurant_id')
            : collect();

        $result = [];
        foreach ($restaurants as $restaurant) {
            $id = $restaurant->id;
            $last = $lastActivity[$id] ?? null;
            $hasOpenDay = isset($openDays[$id]);

            $result[$id] = [
                'owner' => $owners[$id] ?? null,
                'staff' => $staff[$id] ?? ['total' => 0, 'by_role' => []],
                'on_shift_now' => $onShift[$id] ?? 0,
                'shift_hours_30d' => $shiftHours[$id] ?? 0.0,
                'orders_7d' => $orders7[$id] ?? 0,
                'orders_30d' => $orders30[$id] ?? 0,
                'active_days_30d' => $activeDays[$id] ?? 0,
                'tables' => $tables[$id] ?? 0,
                'zones' => $zones[$id] ?? 0,
                'open_sessions' => $openSessions[$id] ?? 0,
                'day_open_since' => $hasOpenDay ? $this->iso($openDays[$id]) : null,
                'last_activity_at' => $last?->toIso8601String(),
                'days_on_platform' => (int) $restaurant->created_at?->diffInDays($now),
                'setup_status' => $setup[$id] ?? null,
                'activity_state' => $this->state($restaurant->status, $hasOpenDay, $last, $now),
            ];
        }

        return $result;
    }

    /**
     * Whole-platform summary: totals, live numbers, a 14-day order series,
     * the busiest restaurants and what needs attention.
     *
     * @return array<string, mixed>
     */
    public function overview(): array
    {
        $now = CarbonImmutable::now();
        $restaurants = Restaurant::query()->with('organization')->orderBy('id')->get();
        $insights = $this->forRestaurants($restaurants);

        $byState = array_fill_keys([
            self::STATE_OPERATING, self::STATE_ACTIVE, self::STATE_IDLE, self::STATE_DORMANT, self::STATE_SUSPENDED,
        ], 0);
        foreach ($insights as $row) {
            $byState[$row['activity_state']]++;
        }

        $roleTotals = [];
        $staffTotal = 0;
        foreach ($insights as $row) {
            $staffTotal += $row['staff']['total'];
            foreach ($row['staff']['by_role'] as $role => $count) {
                $roleTotals[$role] = ($roleTotals[$role] ?? 0) + $count;
            }
        }

        $users = User::query()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $organizations = DB::table('organizations')->selectRaw('plan, count(*) as total')->groupBy('plan')->pluck('total', 'plan');

        return [
            'restaurants' => [
                'total' => $restaurants->count(),
                'by_status' => $restaurants->countBy('status')->all(),
                'by_activity' => $byState,
                'new_30d' => $restaurants->where('created_at', '>=', $now->subDays(30))->count(),
            ],
            'organizations' => [
                'total' => (int) $organizations->sum(),
                'by_plan' => $organizations->map(fn ($n) => (int) $n)->all(),
            ],
            'users' => [
                'total' => (int) $users->sum(),
                'active' => (int) ($users[User::STATUS_ACTIVE] ?? 0),
                'suspended' => (int) ($users[User::STATUS_SUSPENDED] ?? 0),
            ],
            'staff' => ['total' => $staffTotal, 'by_role' => $roleTotals],
            'live' => [
                'restaurants_operating' => $byState[self::STATE_OPERATING],
                'staff_on_shift' => array_sum(array_column($insights, 'on_shift_now')),
                'open_sessions' => array_sum(array_column($insights, 'open_sessions')),
            ],
            'orders' => [
                'last_7d' => array_sum(array_column($insights, 'orders_7d')),
                'last_30d' => array_sum(array_column($insights, 'orders_30d')),
                'series_14d' => $this->orderSeries(14, $now),
            ],
            'invitations' => [
                'owner_pending' => Invitation::query()
                    ->where('type', Invitation::TYPE_OWNER)
                    ->where('status', Invitation::STATUS_PENDING)
                    ->where('expires_at', '>', $now)
                    ->count(),
                'owner_expired' => Invitation::query()
                    ->where('type', Invitation::TYPE_OWNER)
                    ->where('status', Invitation::STATUS_PENDING)
                    ->where('expires_at', '<=', $now)
                    ->count(),
            ],
            'top_restaurants' => $this->top($restaurants, $insights),
            'attention' => $this->attention($restaurants, $insights),
        ];
    }

    /**
     * One restaurant in depth: the whole roster with each person's role,
     * status, current shift, 30-day hours and last session activity.
     *
     * @return array<string, mixed>
     */
    public function detail(Restaurant $restaurant): array
    {
        $restaurant->loadMissing('organization');
        $now = CarbonImmutable::now();
        $summary = $this->forRestaurants(collect([$restaurant]))[$restaurant->id];

        $assignments = DB::table('user_roles')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->join('users', 'users.id', '=', 'user_roles.user_id')
            ->where('user_roles.organization_id', $restaurant->organization_id)
            ->where(function ($q) use ($restaurant) {
                $q->where('user_roles.restaurant_id', $restaurant->id)
                    ->orWhere(fn ($owner) => $owner->whereNull('user_roles.restaurant_id')->where('roles.slug', 'owner'));
            })
            ->select('users.id', 'users.name', 'users.email', 'users.status', 'users.created_at', 'roles.slug as role')
            ->orderBy('users.name')
            ->get();

        $userIds = $assignments->pluck('id')->unique()->all();
        $seen = $this->lastSeen($userIds);
        $active = DB::table('staff_shifts')
            ->where('restaurant_id', $restaurant->id)->whereNull('ended_at')
            ->pluck('started_at', 'user_id');
        $hours = $this->userShiftHours($restaurant->id, $userIds, $now->subDays(30), $now);

        $people = $assignments->groupBy('id')->map(function (Collection $rows) use ($seen, $active, $hours) {
            $first = $rows->first();

            return [
                'id' => (int) $first->id,
                'name' => $first->name,
                'email' => $first->email,
                'status' => $first->status,
                'roles' => $rows->pluck('role')->unique()->values()->all(),
                'joined_at' => $this->iso($first->created_at),
                'last_seen_at' => ($seen[$first->id] ?? null)?->toIso8601String(),
                'on_shift_since' => isset($active[$first->id]) ? $this->iso($active[$first->id]) : null,
                'shift_hours_30d' => $hours[$first->id] ?? 0.0,
            ];
        })->values()->all();

        return [
            'restaurant' => [
                'id' => $restaurant->id,
                'name' => $restaurant->name,
                'slug' => $restaurant->slug,
                'status' => $restaurant->status,
                'created_at' => $restaurant->created_at,
                'organization' => [
                    'id' => $restaurant->organization->id,
                    'name' => $restaurant->organization->name,
                    'plan' => $restaurant->organization->plan,
                    'subscription_status' => $restaurant->organization->subscription_status,
                ],
            ],
            'insights' => $summary,
            'people' => $people,
            'orders_series_14d' => $this->orderSeries(14, $now, $restaurant->id),
        ];
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, array{total: int, by_role: array<string, int>}>
     */
    private function staffCounts(array $ids): array
    {
        $rows = DB::table('user_roles')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->whereIn('user_roles.restaurant_id', $ids)
            ->where('roles.slug', '!=', 'owner')
            ->selectRaw('user_roles.restaurant_id as restaurant_id, roles.slug as role, count(distinct user_roles.user_id) as total')
            ->groupBy('user_roles.restaurant_id', 'roles.slug')
            ->get();

        $distinct = DB::table('user_roles')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->whereIn('user_roles.restaurant_id', $ids)
            ->where('roles.slug', '!=', 'owner')
            ->selectRaw('user_roles.restaurant_id as restaurant_id, count(distinct user_roles.user_id) as total')
            ->groupBy('user_roles.restaurant_id')
            ->pluck('total', 'restaurant_id');

        $result = [];
        foreach ($rows as $row) {
            $result[$row->restaurant_id]['by_role'][$row->role] = (int) $row->total;
        }
        foreach ($result as $id => &$entry) {
            $entry['total'] = (int) ($distinct[$id] ?? 0);
        }

        return $result;
    }

    /**
     * Owners are organization-level roles (restaurant_id null): every
     * restaurant of the organization shares them.
     *
     * @param  Collection<int, Restaurant>  $restaurants
     * @return array<int, array<string, mixed>|null>
     */
    private function owners(Collection $restaurants): array
    {
        $orgIds = $restaurants->pluck('organization_id')->unique()->all();
        $rows = DB::table('user_roles')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->join('users', 'users.id', '=', 'user_roles.user_id')
            ->where('roles.slug', 'owner')
            ->whereIn('user_roles.organization_id', $orgIds)
            ->select('user_roles.organization_id', 'users.id', 'users.name', 'users.email', 'users.status')
            ->orderBy('users.id')
            ->get()
            ->groupBy('organization_id');

        $seen = $this->lastSeen($rows->flatten(1)->pluck('id')->unique()->all());
        $pending = Invitation::query()
            ->whereIn('organization_id', $orgIds)
            ->where('type', Invitation::TYPE_OWNER)
            ->where('status', Invitation::STATUS_PENDING)
            ->where('expires_at', '>', CarbonImmutable::now())
            ->orderByDesc('id')
            ->get()
            ->groupBy('organization_id');

        $result = [];
        foreach ($restaurants as $restaurant) {
            $owner = $rows[$restaurant->organization_id][0] ?? null;
            if ($owner) {
                $result[$restaurant->id] = [
                    'id' => (int) $owner->id,
                    'name' => $owner->name,
                    'email' => $owner->email,
                    'status' => $owner->status,
                    'last_seen_at' => ($seen[$owner->id] ?? null)?->toIso8601String(),
                    'invitation' => null,
                ];

                continue;
            }
            $invitation = $pending[$restaurant->organization_id][0] ?? null;
            $result[$restaurant->id] = $invitation ? [
                'id' => null,
                'name' => $invitation->name,
                'email' => $invitation->email,
                'status' => 'invited',
                'last_seen_at' => null,
                'invitation' => ['id' => $invitation->id, 'expires_at' => $invitation->expires_at, 'delivery_status' => $invitation->delivery_status],
            ] : null;
        }

        return $result;
    }

    /**
     * @param  list<int>  $userIds
     * @return array<int, CarbonImmutable>
     */
    private function lastSeen(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        return DB::table('sessions')
            ->whereIn('user_id', $userIds)
            ->selectRaw('user_id, max(last_activity) as last_activity')
            ->groupBy('user_id')
            ->pluck('last_activity', 'user_id')
            ->map(fn ($ts) => CarbonImmutable::createFromTimestamp((int) $ts))
            ->all();
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, int>
     */
    private function countBy(string $table, array $ids, ?callable $scope = null): array
    {
        $query = DB::table($table)->whereIn('restaurant_id', $ids);
        if ($scope) {
            $scope($query);
        }

        return $query->selectRaw('restaurant_id, count(*) as total')->groupBy('restaurant_id')
            ->pluck('total', 'restaurant_id')->map(fn ($n) => (int) $n)->all();
    }

    /**
     * Hours worked inside the window: a shift that started earlier (or is still open) only counts its part after `$since`.
     *
     * @param  list<int>  $ids
     * @return array<int, float>
     */
    private function shiftHours(array $ids, CarbonImmutable $since, CarbonImmutable $now): array
    {
        return DB::table('staff_shifts')
            ->whereIn('restaurant_id', $ids)
            ->whereRaw('coalesce(ended_at, ?) > ?', [$now, $since])
            ->selectRaw('restaurant_id, sum(extract(epoch from (coalesce(ended_at, ?) - greatest(started_at, ?)))) as seconds', [$now, $since])
            ->groupBy('restaurant_id')
            ->pluck('seconds', 'restaurant_id')
            ->map(fn ($s) => round(((float) $s) / 3600, 1))
            ->all();
    }

    /**
     * @param  list<int>  $userIds
     * @return array<int, float>
     */
    private function userShiftHours(int $restaurantId, array $userIds, CarbonImmutable $since, CarbonImmutable $now): array
    {
        if ($userIds === []) {
            return [];
        }

        return DB::table('staff_shifts')
            ->where('restaurant_id', $restaurantId)
            ->whereIn('user_id', $userIds)
            ->whereRaw('coalesce(ended_at, ?) > ?', [$now, $since])
            ->selectRaw('user_id, sum(extract(epoch from (coalesce(ended_at, ?) - greatest(started_at, ?)))) as seconds', [$now, $since])
            ->groupBy('user_id')
            ->pluck('seconds', 'user_id')
            ->map(fn ($s) => round(((float) $s) / 3600, 1))
            ->all();
    }

    /**
     * Distinct calendar days (UTC) with at least one order in the window.
     *
     * @param  list<int>  $ids
     * @return array<int, int>
     */
    private function activeDays(array $ids, CarbonImmutable $since): array
    {
        return DB::table('orders')
            ->whereIn('restaurant_id', $ids)
            ->where('created_at', '>=', $since)
            ->selectRaw('restaurant_id, count(distinct created_at::date) as total')
            ->groupBy('restaurant_id')
            ->pluck('total', 'restaurant_id')
            ->map(fn ($n) => (int) $n)
            ->all();
    }

    /**
     * Latest sign of life per restaurant: activity feed, orders, day opened.
     *
     * @param  list<int>  $ids
     * @return array<int, CarbonImmutable>
     */
    private function lastActivity(array $ids): array
    {
        $sources = [
            ['restaurant_activity_events', 'occurred_at'],
            ['orders', 'created_at'],
            ['restaurant_daily_operations', 'opened_at'],
            ['staff_shifts', 'started_at'],
        ];

        $latest = [];
        foreach ($sources as [$table, $column]) {
            $rows = DB::table($table)->whereIn('restaurant_id', $ids)
                ->selectRaw("restaurant_id, max({$column}) as last")->groupBy('restaurant_id')->pluck('last', 'restaurant_id');
            foreach ($rows as $id => $value) {
                $moment = CarbonImmutable::parse($value);
                if (! isset($latest[$id]) || $moment->greaterThan($latest[$id])) {
                    $latest[$id] = $moment;
                }
            }
        }

        return $latest;
    }

    private function state(string $status, bool $dayOpen, ?CarbonImmutable $last, CarbonImmutable $now): string
    {
        if ($status === Restaurant::STATUS_SUSPENDED) {
            return self::STATE_SUSPENDED;
        }
        if ($dayOpen) {
            return self::STATE_OPERATING;
        }
        if (! $last) {
            return self::STATE_DORMANT;
        }
        $days = $last->diffInDays($now);

        return $days <= self::ACTIVE_DAYS ? self::STATE_ACTIVE : ($days <= self::IDLE_DAYS ? self::STATE_IDLE : self::STATE_DORMANT);
    }

    /**
     * Orders per UTC day for the last N days (zero-filled, oldest first).
     *
     * @return list<array{date: string, orders: int}>
     */
    private function orderSeries(int $days, CarbonImmutable $now, ?int $restaurantId = null): array
    {
        $from = $now->subDays($days - 1)->startOfDay();
        $query = DB::table('orders')->where('created_at', '>=', $from)->where('status', '!=', Order::STATUS_CANCELLED);
        if ($restaurantId) {
            $query->where('restaurant_id', $restaurantId);
        }
        $counts = $query->selectRaw('created_at::date as day, count(*) as total')->groupBy('day')->pluck('total', 'day');

        $series = [];
        for ($i = 0; $i < $days; $i++) {
            $date = $from->addDays($i)->toDateString();
            $series[] = ['date' => $date, 'orders' => (int) ($counts[$date] ?? 0)];
        }

        return $series;
    }

    /**
     * @param  Collection<int, Restaurant>  $restaurants
     * @param  array<int, array<string, mixed>>  $insights
     * @return list<array<string, mixed>>
     */
    private function top(Collection $restaurants, array $insights): array
    {
        return $restaurants
            ->sortByDesc(fn (Restaurant $r) => $insights[$r->id]['orders_30d'])
            ->take(5)
            ->map(fn (Restaurant $r) => [
                'id' => $r->id,
                'name' => $r->name,
                'organization' => $r->organization?->name,
                'orders_30d' => $insights[$r->id]['orders_30d'],
                'activity_state' => $insights[$r->id]['activity_state'],
            ])
            ->values()
            ->all();
    }

    /**
     * Restaurants that need a human look, with the reason as a stable code
     * the client translates.
     *
     * @param  Collection<int, Restaurant>  $restaurants
     * @param  array<int, array<string, mixed>>  $insights
     * @return list<array<string, mixed>>
     */
    private function attention(Collection $restaurants, array $insights): array
    {
        $items = [];
        foreach ($restaurants as $restaurant) {
            $row = $insights[$restaurant->id];
            $reasons = [];
            if ($restaurant->status === Restaurant::STATUS_SUSPENDED) {
                $reasons[] = 'suspended';
            }
            if ($row['owner'] === null) {
                $reasons[] = 'no_owner';
            } elseif (($row['owner']['status'] ?? null) === 'invited') {
                $reasons[] = 'owner_not_accepted';
            }
            if ($row['activity_state'] === self::STATE_DORMANT) {
                $reasons[] = 'dormant';
            }
            if ($row['tables'] === 0 && $restaurant->status !== Restaurant::STATUS_SUSPENDED) {
                $reasons[] = 'no_tables';
            }
            if ($reasons !== []) {
                $items[] = ['id' => $restaurant->id, 'name' => $restaurant->name, 'reasons' => $reasons];
            }
        }

        return array_slice($items, 0, 8);
    }

    private function iso(mixed $value): ?string
    {
        return $value ? CarbonImmutable::parse($value)->toIso8601String() : null;
    }
}
