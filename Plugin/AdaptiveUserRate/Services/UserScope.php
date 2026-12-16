<?php

declare(strict_types=1);

namespace Plugin\AdaptiveUserRate\Services;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

final class UserScope
{
    public function __construct(
        private readonly bool $restricted,
        private readonly array $groupIds,
        private readonly array $planIds,
    ) {
    }

    public static function fromConfig(array $config): self
    {
        $mode = $config['scope_mode'] ?? 'all';
        $groups = [];
        $plans = [];
        foreach (self::targets($config) as $target) {
            [$kind, $id] = explode(':', $target);
            if ($kind === 'group') {
                $groups[] = (int) $id;
            } else {
                $plans[] = (int) $id;
            }
        }
        return new self($mode !== 'all', $groups, $plans);
    }

    public static function targets(array $config): array
    {
        $targets = [];
        foreach ((array) ($config['scope_targets'] ?? []) as $value) {
            if (is_string($value) && preg_match('/^(group|plan):[1-9]\d*$/D', $value)) {
                $targets[] = $value;
            }
        }
        $targets = array_values(array_unique($targets));
        sort($targets, SORT_STRING);
        return $targets;
    }

    public function signature(string $policy): string
    {
        return $this->restricted ? hash('sha256', json_encode([$policy, $this->groupIds, $this->planIds], JSON_THROW_ON_ERROR)) : $policy;
    }

    public function includes(User $user): bool
    {
        return !$this->restricted || in_array((int) $user->group_id, $this->groupIds, true) ||
            in_array((int) $user->plan_id, $this->planIds, true);
    }

    public function retain(array $users): array
    {
        if (!$this->restricted || !$users) {
            return $users;
        }
        if (!$this->groupIds && !$this->planIds) {
            return [];
        }
        $eligible = User::query()->whereIntegerInRaw('id', array_keys($users))
            ->where(function (Builder $query): void {
                $query->whereIntegerInRaw('group_id', $this->groupIds)
                    ->orWhereIntegerInRaw('plan_id', $this->planIds);
            })->pluck('id')->all();
        return array_intersect_key($users, array_fill_keys($eligible, true));
    }
}
