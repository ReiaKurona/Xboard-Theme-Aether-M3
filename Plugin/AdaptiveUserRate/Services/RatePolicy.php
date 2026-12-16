<?php

declare(strict_types=1);

namespace Plugin\AdaptiveUserRate\Services;

final class RatePolicy
{
    private const BYTES_PER_MEGABIT = 125000;
    private const WINDOW_SECONDS = 600;
    private const SUSTAINED_MULTIPLIER = 4;
    private const BURST_TIME_FACTOR = 6;
    private const SATURATED = 0.90;
    private const ENTER = [0, -10, -20];
    private const MAX_CREDIT = 100;
    private const ADVANCED_DEFAULTS = ['recovery_hysteresis_points' => 3, 'discount_step_mbps' => 1];
    private const NETWORK_DEFAULTS = ['sustainable_percent' => 4, 'daily_recharge_points' => 100];
    private const DEFAULTS = [
        'first_after_seconds' => 600,
        'second_after_seconds' => 1200,
        'floor_after_seconds' => 1800,
        'first_limit_percent' => 80,
        'second_limit_percent' => 50,
        'floor_limit_mbps' => 50,
        'idle_recovery_seconds' => 300,
        'sustained_duty_percent' => 45,
        ...self::ADVANCED_DEFAULTS,
        ...self::NETWORK_DEFAULTS,
    ];

    private readonly array $settings;

    public function __construct(string|array $raw = [])
    {
        $input = is_array($raw) ? $raw : json_decode($raw, true);
        $settings = is_array($input) ? array_replace(self::DEFAULTS, array_intersect_key($input, self::DEFAULTS)) : self::DEFAULTS;
        foreach ($settings as $key => $value) {
            if (is_string($value) && ctype_digit($value)) {
                $value = $settings[$key] = (int) $value;
            }
            if (!is_int($value) || $value < 1 || $value > 86400) {
                $settings[$key] = self::DEFAULTS[$key];
            }
        }
        if ($settings['first_after_seconds'] >= $settings['second_after_seconds'] ||
            $settings['second_after_seconds'] >= $settings['floor_after_seconds'] ||
            $settings['first_limit_percent'] > 100 || $settings['second_limit_percent'] > $settings['first_limit_percent'] ||
            $settings['floor_limit_mbps'] > 10000) {
            $settings = self::DEFAULTS;
        }
        if ($settings['recovery_hysteresis_points'] > 9) {
            $settings['recovery_hysteresis_points'] = self::ADVANCED_DEFAULTS['recovery_hysteresis_points'];
        }
        if ($settings['discount_step_mbps'] > 25) {
            $settings['discount_step_mbps'] = self::ADVANCED_DEFAULTS['discount_step_mbps'];
        }
        foreach (['sustainable_percent' => 50, 'daily_recharge_points' => 1000] as $key => $max) {
            if ($settings[$key] > $max) {
                $settings[$key] = self::NETWORK_DEFAULTS[$key];
            }
        }
        if ($settings['sustained_duty_percent'] < 20 || $settings['sustained_duty_percent'] > 100) {
            $settings['sustained_duty_percent'] = self::DEFAULTS['sustained_duty_percent'];
        }
        $this->settings = $settings;
    }

    public function signature(): string
    {
        // Keep credits and caps from v1.3 when the new network settings use defaults.
        $signature = array_diff_assoc($this->settings, self::ADVANCED_DEFAULTS + self::NETWORK_DEFAULTS);
        unset($signature['sustained_duty_percent']);
        return hash('sha256', json_encode($signature, JSON_THROW_ON_ERROR));
    }

    public function settings(): array
    {
        return $this->settings;
    }

    public function maxCredit(): int
    {
        return self::MAX_CREDIT;
    }

    public function thresholds(): array
    {
        $margin = $this->settings['recovery_hysteresis_points'];
        return ['enter' => self::ENTER, 'release' => array_map(fn (int $point) => $point + $margin, self::ENTER)];
    }

    public static function caps(string $raw): array
    {
        $values = json_decode($raw, false);
        if (!$values instanceof \stdClass) {
            return [];
        }
        $caps = [];
        foreach (get_object_vars($values) as $id => $cap) {
            if (ctype_digit((string) $id) && (int) $id > 0 && is_int($cap) && $cap >= 50 && $cap <= 10000) {
                $caps[(int) $id] = $cap;
            }
        }
        return $caps;
    }

    public static function staleSeconds(int $reportInterval): int
    {
        return max(self::WINDOW_SECONDS, 3 * $reportInterval);
    }

    public static function canScoreSample(int $elapsed, int $reportInterval): bool
    {
        return $elapsed > 0 && $elapsed <= max(300, 3 * $reportInterval);
    }

    public static function mergeTraffic(array $previous, array $traffic): array
    {
        foreach ($traffic as $id => $sample) {
            if (!ctype_digit((string) $id) || (int) $id <= 0 || !is_array($sample) ||
                !isset($sample[0], $sample[1]) || !is_numeric($sample[0]) || !is_numeric($sample[1])) {
                continue;
            }
            $up = (float) $sample[0];
            $down = (float) $sample[1];
            if ($up < 0 || $down < 0 || !is_finite($up) || !is_finite($down)) {
                continue;
            }
            [$priorUp, $priorDown] = $previous[$id] ?? [0., 0.];
            $previous[$id] = [$priorUp + $up, $priorDown + $down];
        }
        return $previous;
    }

    public function capAt(int $capacity, int $tier): int
    {
        $floor = min($capacity, $this->settings['floor_limit_mbps']);
        return match ($tier) {
            1 => max($floor, intdiv($capacity * $this->settings['first_limit_percent'], 100)),
            2 => max($floor, intdiv($capacity * $this->settings['second_limit_percent'], 100)),
            3 => $floor,
            default => $capacity,
        };
    }

    public function capsForUsers(array $tracked, int $capacity): array
    {
        $limits = [];
        foreach ($tracked as $id => $state) {
            if ($state['tier'] > 0) {
                $limits[$id] = $this->capForAccount($capacity, $this->account($state));
            }
        }
        return $limits;
    }

    public function account(?array $state): array
    {
        if ($state === null) {
            return ['tier' => 0, 'points' => (float) self::MAX_CREDIT];
        }
        if (isset($state['points'])) {
            return $state;
        }
        // Keep pending credits and currently applied caps across a v1.2 upgrade.
        $elapsed = max(0., $this->settings['floor_after_seconds'] - (float) $state['credit']);
        $points = self::MAX_CREDIT * max(0., 1 - $elapsed / $this->settings['first_after_seconds']);
        if ($state['tier'] > 0) {
            $points = (float) self::ENTER[$state['tier'] - 1];
        }
        return ['tier' => $state['tier'], 'points' => $points];
    }

    public function capForAccount(int $capacity, array $state): int
    {
        $tier = $state['tier'];
        if ($tier === 0 || $tier === 3) {
            return $this->capAt($capacity, $tier);
        }
        $upper = $this->capAt($capacity, $tier);
        $lower = $this->capAt($capacity, $tier + 1);
        $fraction = max(0., min(1., (self::ENTER[$tier - 1] - $state['points']) / 10));
        $step = $this->settings['discount_step_mbps'];
        return max($lower, $upper - (int) floor(($upper - $lower) * $fraction / $step) * $step);
    }

    public static function sampleRates(array $traffic, int $seconds): array
    {
        if ($seconds < 1) {
            return [];
        }
        $users = [];
        foreach (self::mergeTraffic([], $traffic) as $id => [$up, $down]) {
            $users[$id] = [$up / ($seconds * self::BYTES_PER_MEGABIT), $down / ($seconds * self::BYTES_PER_MEGABIT)];
        }
        return $users;
    }

    public function observe(
        array $tracked, array $users, int $seconds, array $planLimits = [], ?array $usage = null,
    ): array
    {
        $max = $this->maxCredit();
        $floor = $this->settings['sustainable_percent'] / 100;
        $recharge = $this->settings['daily_recharge_points'] / 86400 * $seconds;
        $release = $this->thresholds()['release'];
        $next = [];
        foreach ($tracked + $users + ($usage ?? []) as $id => $_) {
            $state = $this->account($tracked[$id] ?? null);
            $plan = max(0, (int) ($planLimits[$id] ?? 0));
            $upload = $download = 0.;
            $atCap = false;
            foreach ($users[$id] ?? [] as [$up, $down, $capacity, $weight]) {
                $baseline = $plan > 0 ? min($plan, $capacity) : $capacity;
                $upload += $up / $baseline * $weight;
                $download += $down / $baseline * $weight;
                $cap = min($baseline, $this->capForAccount($capacity, $state));
                $atCap = $atCap || ($state['tier'] > 0 && max($up, $down) >= self::SATURATED * $cap);
            }
            $ratio = min(1., max($upload, $download));
            $history = $state['window'] ?? [];
            $billingSeconds = $seconds;
            if ($usage !== null) {
                $billUp = $billDown = 0.;
                foreach ($usage[$id] ?? [] as [$upBytes, $downBytes, $capacity, $duration]) {
                    $baseline = $plan > 0 ? min($plan, $capacity) : $capacity;
                    $billUp += $upBytes / ($baseline * self::BYTES_PER_MEGABIT);
                    $billDown += $downBytes / ($baseline * self::BYTES_PER_MEGABIT);
                    $billingSeconds = max($billingSeconds, $duration);
                }
                $billRatio = min(1., max($billUp, $billDown) / $billingSeconds);
            } else {
                $billRatio = $ratio;
            }
            if ($state['points'] >= $max && max($ratio, $billRatio) <= $floor && !$history) {
                continue;
            }
            $state['window'] = self::appendSample($history, $ratio, $seconds);
            $spike = max(0., ($billRatio - $floor) / (1 - $floor));
            $sustained = $spike > 0. && $history
                ? max(0., (min($billRatio, $this->sustainedRatio($history)) - $floor) / (1 - $floor))
                : 0.;
            $cost = ($spike + (self::SUSTAINED_MULTIPLIER - 1) * $sustained) * $billingSeconds / self::BURST_TIME_FACTOR;

            if (!$atCap) {
                $state['points'] += $recharge;
            }
            if ($cost > 0.) {
                $state = $this->spend($state, $cost);
            }
            while ($state['tier'] > 0 && $state['points'] + 1e-8 >= $release[$state['tier'] - 1]) {
                $state['tier']--;
            }
            $state['points'] = min($max, $state['points']);
            if ($state['points'] < $max - .001 || max(array_column($state['window'], 0)) > $floor) {
                $next[$id] = $state;
            }
        }
        return $next;
    }

    public function mergeLegacyAccounts(array $accounts, array $legacy): array
    {
        foreach ($legacy as $id => $state) {
            $incoming = $this->account($state);
            $current = $this->account($accounts[$id] ?? null);
            if ($incoming['points'] < $current['points'] ||
                ($incoming['points'] === $current['points'] && $incoming['tier'] > $current['tier'])) {
                $accounts[$id] = ['points' => $incoming['points'], 'tier' => $incoming['tier']];
            }
        }
        return $accounts;
    }

    private function spend(array $state, float $seconds): array
    {
        $first = $this->settings['first_after_seconds'];
        $second = $this->settings['second_after_seconds'];
        $speeds = [self::MAX_CREDIT / $first, 10 / ($second - $first),
            10 / ($this->settings['floor_after_seconds'] - $second)];
        while ($seconds > 0 && $state['tier'] < 3) {
            $tier = $state['tier'];
            $threshold = self::ENTER[$tier];
            $speed = $speeds[$tier];
            $remaining = max(0., ($state['points'] - $threshold) / $speed);
            if ($seconds < $remaining - 1e-8) {
                $state['points'] -= $seconds * $speed;
                return $state;
            }
            $state['points'] = (float) $threshold;
            $state['tier']++;
            $seconds -= $remaining;
        }
        if ($seconds > 0) {
            $state['points'] = max((float) self::ENTER[2], $state['points'] - $seconds * $speeds[2]);
        }
        return $state;
    }

    private static function appendSample(array $window, float $ratio, int $seconds): array
    {
        $last = array_key_last($window);
        if ($last !== null && $window[$last][0] === $ratio) {
            $window[$last][1] += $seconds;
        } else {
            $window[] = [$ratio, $seconds];
        }
        $remaining = self::WINDOW_SECONDS;
        for ($index = count($window) - 1; $index >= 0; $index--) {
            $window[$index][1] = min($remaining, $window[$index][1]);
            $remaining -= $window[$index][1];
            if ($remaining === 0) {
                return array_slice($window, $index);
            }
        }
        return $window;
    }

    private function sustainedRatio(array $window): float
    {
        usort($window, static fn (array $a, array $b): int => $b[0] <=> $a[0]);
        $remaining = intdiv(self::WINDOW_SECONDS * $this->settings['sustained_duty_percent'], 100);
        foreach ($window as [$ratio, $seconds]) {
            $remaining -= $seconds;
            if ($remaining <= 0) {
                return $ratio;
            }
        }
        return 0.;
    }
}
