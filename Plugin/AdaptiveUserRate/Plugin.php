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

    private int $refreshConfigAt = 0;

    public function update(string $oldVersion, string $newVersion): void
    {
        $settings = app(PluginConfigService::class);
        if (version_compare($oldVersion, '1.1.0', '>=')) {
            $settings->updateConfig($this->getPluginCode(), []);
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
                    $this->record($node, $capacity, $traffic, $this->policy(), $this->scope());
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
                $state = Cache::get($this->key((int) $node->id));
                if (!$this->hasPolicy($state, $capacity, $scope->signature($policy->signature()))) {
                    return $users;
                }
                $limits = $scope->retain($policy->capsForUsers($state['users'], $capacity));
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
            $caps = [];
            if ($budget !== null) {
                foreach (Server::query()->where('enabled', true)->get(['id', 'type', 'enabled', 'protocol_settings']) as $node) {
                    $caps[(int) $node->id] = $budget->forNode((int) $node->id, true, (string) $node->type,
                        (array) $node->protocol_settings);
                }
            }
            $policy = $this->policy();
            $scope = $this->scope();
            $index = 'adaptive-user-rate:v1:tracked-nodes';
            $previous = Cache::get($index, []);
            $tracked = array_keys($caps);
            foreach (array_unique([...$tracked, ...$previous]) as $node) {
                try {
                    if ($this->sync((int) $node, $caps[$node] ?? null, $policy, $scope)) {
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
        $result = [];
        foreach (ServerService::getAvailableServers($user) as $server) {
            $node = (int) $server['id'];
            $capacity = $budget->forNode($node, (bool) ($server['enabled'] ?? true), (string) $server['type'],
                (array) ($server['protocol_settings'] ?? []));
            if ($capacity === null) {
                continue;
            }
            $raw = Cache::get($this->key($node));
            $state = $this->hasPolicy($raw, $capacity, $signature) ? $raw : null;
            $account = $policy->account($state['users'][$user->id] ?? null);
            $age = $state === null ? null : time() - $state['at'];
            $rate = $age !== null && $age >= 0 && $age < RatePolicy::staleSeconds($this->interval())
                ? ($state['rates'][$user->id] ?? null) : null;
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
                'sampled_at' => $rate === null ? null : $state['at'],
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

    private function hasPolicy(?array $state, int $capacity, string $signature): bool
    {
        return $state !== null && $state['capacity'] === $capacity && ($state['policy'] ?? '') === $signature;
    }

    private function record(int $node, int $capacity, array $traffic, RatePolicy $policy, UserScope $scope): void
    {
        $key = $this->key($node);
        Cache::lock($key . ':lock', 10)->get(function () use ($key, $capacity, $traffic, $policy, $scope): void {
            $now = time();
            $state = Cache::get($key) ?? ['at' => 0, 'capacity' => $capacity, 'users' => [], 'published' => [], 'synced' => 0];
            $seconds = $now - $state['at'];
            $interval = $this->interval();
            $signature = $scope->signature($policy->signature());
            if ($state['at'] && $seconds >= 0 && $seconds < max(3, intdiv($interval, 3))) {
                return;
            }
            $state['rates'] = [];
            if (!$this->hasPolicy($state, $capacity, $signature) || !$state['at']) {
                $state['users'] = [];
            } elseif ($seconds > 0 && $seconds <= 2 * $interval) {
                $state['rates'] = RatePolicy::sampleRates($traffic, $seconds);
                $planLimits = $state['rates'] ? User::query()
                    ->whereIntegerInRaw('id', array_keys($state['rates']))
                    ->where('speed_limit', '>', 0)
                    ->pluck('speed_limit', 'id')->all() : [];
                $state['users'] = $scope->retain($policy->observe($state['users'], $state['rates'], $capacity, $seconds, $planLimits));
            } else {
                foreach ($state['users'] as &$account) {
                    unset($account['window']);
                }
                unset($account);
            }
            $state['at'] = $now;
            $state['capacity'] = $capacity;
            $state['policy'] = $signature;
            Cache::put($key, $state, now()->addDays(self::RETENTION_DAYS));
        });
    }

    private function sync(int $node, ?int $capacity, RatePolicy $policy, UserScope $scope): bool
    {
        $key = $this->key($node);
        $result = Cache::lock($key . ':lock', 20)->get(function () use ($key, $node, $capacity, $policy, $scope): ?bool {
            $state = Cache::get($key);
            if (!$state) {
                return null;
            }
            $now = time();
            if ($capacity === null || !$this->hasPolicy($state, $capacity, $scope->signature($policy->signature()))) {
                $state['users'] = [];
            }
            $active = $capacity === null ? [] : $scope->retain($policy->capsForUsers($state['users'], $capacity));
            $published = $state['published'];
            $retryRestored = !$active && $now < ($state['restore_until'] ?? 0);
            if (!NodeSyncService::isNodeOnline($node) || ($active === $published &&
                (!$active || $now - $state['synced'] < 300) && !$retryRestored)) {
                return $published || $retryRestored ? true : null;
            }
            $server = Server::find($node);
            if (!$server) {
                return null;
            }
            // Use the normal full-user sync for this node so the backend applies
            // changed limits to already connected accounts using its usual diff.
            NodeSyncService::push($node, 'sync.users', ['users' => ServerService::getAvailableUsers($server)->toArray()]);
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
