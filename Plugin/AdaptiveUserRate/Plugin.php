<?php

declare(strict_types=1);

namespace Plugin\AdaptiveUserRate;

use App\Models\Server;
use App\Models\User;
use App\Models\Plugin as PluginRecord;
use App\Services\NodeSyncService;
use App\Services\Plugin\AbstractPlugin;
use App\Services\Plugin\PluginConfigService;
use App\Services\ServerService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Plugin\AdaptiveUserRate\Services\NodeBudget;
use Plugin\AdaptiveUserRate\Services\RatePolicy;
use Plugin\AdaptiveUserRate\Services\UserScope;

final class Plugin extends AbstractPlugin
{
    private const RETENTION_DAYS = 7;
    private const USAGE_RETENTION_SECONDS = 600;
    private const ACCOUNTS_KEY = 'adaptive-user-rate:v2:accounts';

    private int $refreshConfigAt = 0;

    public function update(string $oldVersion, string $newVersion): void
    {
        $settings = app(PluginConfigService::class);
        if (version_compare($oldVersion, '1.1.0', '>=')) {
            $settings->updateConfig($this->getPluginCode(), []);
            if (version_compare($oldVersion, '1.5.0', '<')) {
                $this->migrateAccounts();
            }
            return;
        }
        $caps = RatePolicy::caps((string) $this->getConfig('node_caps_mbps', '{}'));
        $policy = new RatePolicy((string) $this->getConfig('rate_policy', '{}'));
        $overrides = [];
        foreach ($caps as $id => $cap) {
            if ($cap !== 180) {
                $overrides[] = "$id:$cap";
            }
        }
        $settings->updateConfig($this->getPluginCode(), $policy->settings() + [
            'rate_enabled' => true,
            'scope_mode' => 'all',
            'default_node_mbps' => 180,
            'node_rate_overrides' => implode(', ', $overrides),
        ]);
    }

    public function boot(): void
    {
        $this->filter('traffic.process.before', function (array $report): array {
            [$server, , $traffic] = $report;
            $node = (int) ($server['id'] ?? 0);
            $capacity = $this->budget()?->forNode($node, (bool) ($server['enabled'] ?? true),
                (string) ($server['type'] ?? ''), (array) ($server['protocol_settings'] ?? []));
            if ($capacity !== null) {
                try {
                    $this->record($node, $traffic);
                } catch (\Throwable $error) {
                    Log::warning('AdaptiveUserRate skipped a sample', ['node' => $node, 'error' => $error::class]);
                }
            }
            return $report;
        });

        $this->filter('server.users.get', function (Collection $users, Server $node): Collection {
            $capacity = $this->budget()?->forNode((int) $node->id, (bool) $node->enabled, (string) $node->type,
                (array) $node->protocol_settings);
            if ($capacity === null) {
                return $users;
            }
            try {
                $policy = $this->policy();
                $scope = $this->scope();
                $accounts = $this->sharedAccounts($scope->signature($policy->signature()));
                $limits = $policy->capsForUsers(array_intersect_key($accounts, $users->keyBy('id')->all()), $capacity);
                $limits = $scope->retain($limits);
                if (!$limits) {
                    return $users;
                }
                return $users->map(function ($user) use ($limits) {
                    if (!isset($limits[$user->id])) {
                        return $user;
                    }
                    $copy = clone $user;
                    $original = (int) $user->speed_limit;
                    $copy->speed_limit = $original > 0 ? min($original, $limits[$user->id]) : $limits[$user->id];
                    return $copy;
                });
            } catch (\Throwable $error) {
                Log::warning('AdaptiveUserRate could not read limits', ['node' => $node->id, 'error' => $error::class]);
                return $users;
            }
        }, 80);
    }

    public function schedule(Schedule $schedule): void
    {
        $schedule->call(function (): void {
            $budget = $this->budget();
            if ($budget !== null) {
                $caps = Cache::remember(self::ACCOUNTS_KEY . ':capacities', 60, fn () => $this->capacities($budget));
                $this->updateAccounts($caps, $this->policy(), $this->scope());
            }
        })->name('adaptive-user-rate-accounting')->everyTenSeconds()->withoutOverlapping(1);

        $schedule->call(function (): void {
            $budget = $this->budget();
            $caps = $budget === null ? [] : $this->capacities($budget);
            $policy = $this->policy();
            $scope = $this->scope();
            $accounts = $budget === null ? [] : $this->sharedAccounts($scope->signature($policy->signature()));
            $index = 'adaptive-user-rate:v1:tracked-nodes';
            $previous = Cache::get($index, []);
            $tracked = array_keys($caps);
            foreach (array_unique([...$tracked, ...$previous]) as $node) {
                try {
                    if ($this->sync((int) $node, $caps[$node] ?? null, $policy, $accounts)) {
                        $tracked[] = $node;
                    }
                } catch (\Throwable $error) {
                    $tracked[] = $node;
                    Log::warning('AdaptiveUserRate sync failed', ['node' => $node, 'error' => $error::class]);
                }
            }
            Cache::put($index, array_values(array_unique($tracked)), now()->addDay());
        })->name('adaptive-user-rate-sync')->everyMinute()->withoutOverlapping(3);
    }

    public function userStatus(User $user): array
    {
        $budget = $this->budget();
        $policy = $this->policy();
        $scope = $this->scope();
        if ($budget === null || !$scope->includes($user)) {
            return [];
        }
        $signature = $scope->signature($policy->signature());
        $account = $policy->account($this->sharedAccounts($signature)[$user->id] ?? null);
        $now = time();
        $rateTtl = RatePolicy::staleSeconds($this->interval());
        $result = [];
        foreach (ServerService::getAvailableServers($user) as $server) {
            $node = (int) $server['id'];
            $capacity = $budget->forNode($node, (bool) ($server['enabled'] ?? true), (string) $server['type'],
                (array) ($server['protocol_settings'] ?? []));
            if ($capacity === null) {
                continue;
            }
            $raw = Cache::get($this->key($node));
            $sampledAt = $raw['rate_at'][$user->id] ?? $raw['at'] ?? 0;
            $age = $now - $sampledAt;
            $rate = $age >= 0 && $age < $rateTtl ? ($raw['rates'][$user->id] ?? null) : null;
            $plan = (int) $user->speed_limit;
            $limited = $policy->capForAccount($capacity, $account);
            $result[] = [
                'node_id' => $node,
                'node_budget_mbps' => $capacity,
                'upload_mbps' => $rate === null ? null : round($rate[0], 2),
                'download_mbps' => $rate === null ? null : round($rate[1], 2),
                'tier' => $account['tier'],
                'limit_mbps' => $account['tier'] > 0 ? ($plan > 0 ? min($plan, $limited) : $limited) : ($plan ?: null),
                'credit' => round($account['points'], 2),
                'credit_max' => $policy->maxCredit(),
                'credit_min' => -20,
                'credit_thresholds' => $policy->thresholds(),
                'dynamic_limit_mbps' => $account['tier'] > 0 ? $limited : null,
                'discount_percent' => $account['tier'] > 0 ? round(100 * (1 - $limited / $capacity), 2) : 0,
                'policy_limits_mbps' => array_map(fn (int $tier) => $policy->capAt($capacity, $tier), [1, 2, 3]),
                'sampled_at' => $rate === null ? null : $sampledAt,
            ];
        }
        return $result;
    }

    private function budget(): ?NodeBudget
    {
        $this->refreshConfig();
        return filter_var($this->getConfig('rate_enabled', true), FILTER_VALIDATE_BOOLEAN)
            ? new NodeBudget($this->getConfig()) : null;
    }

    private function refreshConfig(): void
    {
        if (time() < $this->refreshConfigAt) {
            return;
        }
        $this->refreshConfigAt = time() + 5;
        try {
            $raw = PluginRecord::query()->where('code', $this->getPluginCode())->where('is_enabled', true)->value('config');
            $config = $raw === null ? ['rate_enabled' => false] : json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            if (is_array($config)) {
                $this->setConfig($config);
            }
        } catch (\Throwable $error) {
            Log::warning('AdaptiveUserRate could not refresh settings', ['error' => $error::class]);
        }
    }

    private function policy(): RatePolicy
    {
        return new RatePolicy($this->getConfig());
    }

    private function scope(): UserScope
    {
        return UserScope::fromConfig($this->getConfig());
    }

    private function key(int $node): string
    {
        return "adaptive-user-rate:v1:node:{$node}";
    }

    private function interval(): int
    {
        return max(5, min(300, (int) admin_setting('server_push_interval', 60)));
    }

    private function accountingInterval(): int
    {
        $seconds = (int) $this->getConfig('accounting_interval_seconds', 20);
        return in_array($seconds, [10, 20, 30, 60], true) ? $seconds : 20;
    }

    private function capacities(NodeBudget $budget): array
    {
        $caps = [];
        foreach (Server::query()->where('enabled', true)->get(['id', 'type', 'protocol_settings']) as $node) {
            $caps[(int) $node->id] = $budget->forNode((int) $node->id, true, (string) $node->type,
                (array) $node->protocol_settings);
        }
        return $caps;
    }

    private function sharedAccounts(string $signature): array
    {
        $state = Cache::get(self::ACCOUNTS_KEY);
        if ($state === null) {
            $this->migrateAccounts();
            $state = Cache::get(self::ACCOUNTS_KEY);
        }
        return ($state['policy'] ?? null) === $signature ? $state['users'] : [];
    }

    private function migrateAccounts(): void
    {
        if (Cache::has(self::ACCOUNTS_KEY)) {
            return;
        }
        $policy = $this->policy();
        $scope = $this->scope();
        $signature = $scope->signature($policy->signature());
        $caps = $this->capacities(new NodeBudget($this->getConfig()));
        Cache::lock(self::ACCOUNTS_KEY . ':lock', 50)->block(5, function () use ($caps, $policy, $scope, $signature): void {
            if (Cache::has(self::ACCOUNTS_KEY)) {
                return;
            }
            $accounts = [];
            $snapshots = $caps ? Cache::many(array_map($this->key(...), array_keys($caps))) : [];
            foreach ($caps as $node => $capacity) {
                $legacy = $snapshots[$this->key($node)] ?? null;
                if (($legacy['policy'] ?? null) === $signature && ($legacy['capacity'] ?? null) === $capacity) {
                    $accounts = $policy->mergeLegacyAccounts($accounts, $legacy['users'] ?? []);
                }
            }
            Cache::put(self::ACCOUNTS_KEY, [
                'policy' => $signature,
                'users' => $scope->retain($accounts),
                'at' => time(),
            ], now()->addDays(self::RETENTION_DAYS));
        });
    }

    private function updateAccounts(array $caps, RatePolicy $policy, UserScope $scope): void
    {
        $this->migrateAccounts();
        Cache::lock(self::ACCOUNTS_KEY . ':lock', 50)->get(function () use ($caps, $policy, $scope): void {
            $now = time();
            $signature = $scope->signature($policy->signature());
            $state = Cache::get(self::ACCOUNTS_KEY, []);
            $accounts = ($state['policy'] ?? null) === $signature ? $state['users'] : [];
            $elapsed = $now - ($state['at'] ?? $now - 60);
            if ($elapsed < $this->accountingInterval() - 1) {
                return;
            }
            $seconds = min(120, $elapsed);
            if ($elapsed > 120) {
                foreach ($accounts as &$account) {
                    unset($account['window']);
                }
                unset($account);
            }
            $samples = [];
            $usage = [];
            $receipts = $state['receipts'] ?? [];
            $acknowledged = [];
            $oldestReport = ($now - self::USAGE_RETENTION_SECONDS) * 1000;
            $snapshots = $caps ? Cache::many(array_map($this->key(...), array_keys($caps))) : [];
            foreach ($caps as $node => $capacity) {
                $snapshot = $snapshots[$this->key($node)] ?? [];
                foreach ($snapshot['meter_until'] ?? [] as $id => $until) {
                    $at = $snapshot['rate_at'][$id] ?? 0;
                    // Use only the part of the estimated sample that overlaps this tick.
                    $from = $at - ($until - $at);
                    $weight = max(0, min($now, $until) - max($now - $seconds, $from)) / $seconds;
                    if ($at > 0 && $weight > 0 && isset($snapshot['rates'][$id])) {
                        [$up, $down] = $snapshot['rates'][$id];
                        $samples[$id][] = [$up, $down, $capacity, $weight];
                    }
                }
                $receipt = $receipts[$node] ?? 0;
                foreach ($snapshot['usage_reports'] ?? [] as $id => [$duration, $traffic]) {
                    if ($id <= $receipt || $id < $oldestReport) {
                        continue;
                    }
                    $receipts[$node] = max($receipts[$node] ?? 0, $id);
                    $acknowledged[$this->key($node) . ':receipt'] = $receipts[$node];
                    foreach ($traffic as $user => [$up, $down]) {
                        [$priorUp, $priorDown, , $priorDuration] = $usage[$user][$node] ?? [0., 0., $capacity, 0];
                        $usage[$user][$node] = [
                            $priorUp + $up,
                            $priorDown + $down,
                            $capacity,
                            $priorDuration + $duration,
                        ];
                    }
                }
            }
            $eligible = $scope->retain($samples + $usage + $accounts);
            $samples = array_intersect_key($samples, $eligible);
            $usage = array_intersect_key($usage, $eligible);
            $accounts = array_intersect_key($accounts, $eligible);
            $metered = $usage + $samples;
            $planLimits = $metered ? User::query()->whereIntegerInRaw('id', array_keys($metered))
                ->where('speed_limit', '>', 0)->pluck('speed_limit', 'id')->all() : [];
            $saved = Cache::put(self::ACCOUNTS_KEY, [
                'policy' => $signature,
                'users' => $policy->observe($accounts, $samples, $seconds, $planLimits, $usage),
                'at' => $now,
                'receipts' => $receipts,
            ], now()->addDays(self::RETENTION_DAYS));
            if ($saved && $acknowledged) {
                Cache::putMany($acknowledged, self::USAGE_RETENTION_SECONDS);
            }
        });
    }

    private function record(int $node, array $traffic): void
    {
        $key = $this->key($node);
        Cache::lock($key . ':lock', 10)->block(1, function () use ($key, $traffic): void {
            $now = time();
            $state = Cache::get($key) ?? ['at' => 0, 'published' => [], 'synced' => 0];
            $seconds = $state['at'] ? $now - $state['at'] : 0;
            $interval = $this->interval();
            $lastReport = $state['last_usage_at'] ?? $state['at'];
            $duration = $lastReport ? max(1, min($now - $lastReport, RatePolicy::staleSeconds($interval))) : $interval;
            $usageBytes = RatePolicy::mergeTraffic([], $traffic);
            if ($usageBytes) {
                $reports = $state['usage_reports'] ?? [];
                if (count($reports) >= 8) {
                    $cutoff = max((int) Cache::get($key . ':receipt', 0), ($now - self::USAGE_RETENTION_SECONDS) * 1000 - 1);
                    $reports = array_filter($reports, static fn (int $id) => $id > $cutoff, ARRAY_FILTER_USE_KEY);
                }
                $id = max($now * 1000, ($state['last_usage_id'] ?? 0) + 1);
                $reports[$id] = [$duration, $usageBytes];
                $state['usage_reports'] = $reports;
                $state['last_usage_at'] = $now;
                $state['last_usage_id'] = $id;
            }
            $pending = $seconds >= 0 ? ($state['pending_traffic'] ?? []) : [];
            $traffic = $pending ? RatePolicy::mergeTraffic($pending, $usageBytes) : $usageBytes;
            if ($state['at'] && $seconds >= 0 && $seconds < max(2, min(5, intdiv($interval, 3)))) {
                $state['pending_traffic'] = $traffic;
                Cache::put($key, $state, now()->addDays(self::RETENTION_DAYS));
                return;
            }
            unset($state['pending_traffic']);
            if (isset($state['users']) && Cache::has(self::ACCOUNTS_KEY)) {
                unset($state['users'], $state['policy'], $state['capacity']);
            }
            $rates = RatePolicy::sampleRates($traffic, $seconds > 0 ? $seconds : $interval);
            $rateTtl = RatePolicy::staleSeconds($interval);
            $rateAt = $state['rate_at'] ?? array_fill_keys(array_keys($state['rates'] ?? []), $state['at']);
            $recent = array_filter($rateAt, fn (int $at) => $now >= $at && $now - $at < $rateTtl);
            $olderMeter = array_diff_key(array_intersect_key($state['meter_until'] ?? [], $recent), $rates);
            $latestMeter = RatePolicy::canScoreSample($seconds, $interval)
                ? array_fill_keys(array_keys($rates), $now + max($interval, $seconds)) : [];
            $state['meter_until'] = $latestMeter + $olderMeter;
            $state['rates'] = $rates + array_intersect_key($state['rates'] ?? [], $recent);
            $state['rate_at'] = array_fill_keys(array_keys($rates), $now) + $recent;
            $state['at'] = $now;
            Cache::put($key, $state, now()->addDays(self::RETENTION_DAYS));
        });
    }

    private function sync(int $node, ?int $capacity, RatePolicy $policy, array $accounts): bool
    {
        $nodeKey = $this->key($node);
        $key = $nodeKey . ':sync';
        $result = Cache::lock($key . ':lock', 20)->get(function () use ($key, $nodeKey, $node, $capacity, $policy, $accounts): ?bool {
            $state = Cache::get($key);
            if ($state === null) {
                $legacy = Cache::get($nodeKey, []);
                $state = array_intersect_key($legacy, ['published' => true, 'synced' => true, 'restore_until' => true])
                    + ['published' => [], 'synced' => 0];
            }
            $now = time();
            $limits = $capacity === null ? [] : $policy->capsForUsers($accounts, $capacity);
            $published = $state['published'];
            $restorePending = $now < ($state['restore_until'] ?? 0);
            if ((!$limits && !$published && !$restorePending) || !NodeSyncService::isNodeOnline($node)) {
                return $published || $restorePending ? true : null;
            }
            $server = Server::find($node);
            if (!$server) {
                return null;
            }
            $users = ServerService::getAvailableUsers($server);
            $active = array_intersect_key($limits, $users->keyBy('id')->all());
            $retryRestored = !$active && $restorePending;
            if ($active === $published && (!$active || $now - $state['synced'] < 300) && !$retryRestored) {
                return $published ? true : null;
            }
            // Use the normal full-user sync for this node so the backend applies
            // changed limits to already connected accounts using its usual diff.
            NodeSyncService::push($node, 'sync.users', ['users' => $users->toArray()]);
            $state['published'] = $active;
            $state['synced'] = $now;
            if (!$active && $published) {
                $state['restore_until'] = $now + 180;
            } elseif ($active) {
                $state['restore_until'] = 0;
            }
            Cache::put($key, $state, now()->addDays(self::RETENTION_DAYS));
            return $active || $retryRestored || ($state['restore_until'] ?? 0) > $now ? true : null;
        });
        return $result !== null;
    }
}
