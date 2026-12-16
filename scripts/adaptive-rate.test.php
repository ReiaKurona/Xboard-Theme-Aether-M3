<?php

declare(strict_types=1);

use Plugin\AdaptiveUserRate\Services\RatePolicy;

require __DIR__ . '/../Plugin/AdaptiveUserRate/Services/RatePolicy.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function simulate(RatePolicy $policy, array $state, array $speeds, int $minutes, array $plans = []): array
{
    for ($minute = 0; $minute < $minutes; $minute++) {
        $state = $policy->observe($state, $speeds, 1000, 60, $plans);
    }
    return $state;
}

$policy = new RatePolicy();
check(simulate($policy, [], [1 => [40, 40]], 300) === [], 'Four percent in each direction uses no credits');
$short = simulate($policy, [], [1 => [1000, 900]], 5);
check($short[1]['tier'] === 0 && $short[1]['points'] > 90, 'Short bursts draw down a small portion of credit');
check(simulate($policy, [], [1 => [1000, 0]], 5) === $short, 'Only the faster direction is counted');
$plan = simulate($policy, [], [2 => [0, 100]], 5, [2 => 100]);
check(abs($plan[2]['points'] - $short[1]['points']) < 1e-6, 'A lower plan cap sets the metering baseline');

$continuous = simulate($policy, [], [1 => [1000, 0], 2 => [0, 35]], 20);
check($continuous[1]['tier'] === 0 && !isset($continuous[2]), 'Credits remain separate per account');
$first = simulate($policy, $continuous, [1 => [1000, 0]], 2);
check($first[1]['tier'] === 1 && $policy->capsForUsers($first, 1000)[1] <= 800, 'Continuous full load reaches tier one by minute 22');
$second = simulate($policy, $first, [1 => [800, 0]], 25);
check($second[1]['tier'] >= 2, 'Sustained use at the current cap continues to lower the tier');
$lowest = simulate($policy, $second, [1 => [500, 0]], 75);
check($lowest[1]['tier'] === 3 && $policy->capsForUsers($lowest, 1000) === [1 => 50], 'Third tier applies the configured floor');
check(simulate($policy, $lowest, [1 => [50, 0]], 30)[1]['points'] === -20., 'Saturation holds the lowest tier without charging credits below the minimum');
$idle = simulate($policy, $lowest, [], 44);
check($idle[1]['tier'] === 2, 'Idle recovery first moves from tier three to tier two');
$idle = simulate($policy, $idle, [], 145);
check($idle[1]['tier'] === 1, 'Idle recovery moves from tier two to tier one');
$idle = simulate($policy, $idle, [], 143);
check($idle[1]['tier'] === 0 && $policy->capsForUsers($idle, 1000) === [], 'Idle recovery removes the cap at three credits');

$intermittent = [];
for ($cycle = 0; $cycle < 4; $cycle++) {
    $intermittent = simulate($policy, $intermittent, [1 => [1000, 0]], 4);
    $intermittent = simulate($policy, $intermittent, [], 4);
}
check($intermittent[1]['tier'] === 0 && $intermittent[1]['points'] > 50, 'Intermittent bursts do not qualify as sustained');

$custom = new RatePolicy(['sustainable_percent' => 10, 'daily_recharge_points' => 200]);
check(simulate($custom, [], [1 => [0, 100]], 30) === [], 'Custom sustainable usage is applied');
$recovered = simulate($custom, [1 => ['points' => -20., 'tier' => 3]], [], 22);
check($recovered[1]['tier'] === 2, 'Configured daily recharge adjusts time to release a tier');
check($custom->signature() !== $policy->signature(), 'Changed thresholds invalidate cached policy state');
$legacy = new RatePolicy(['idle_recovery_seconds' => 900]);
$legacySettings = $legacy->settings();
unset($legacySettings['recovery_hysteresis_points'], $legacySettings['discount_step_mbps'],
    $legacySettings['sustainable_percent'], $legacySettings['daily_recharge_points']);
check($legacy->signature() === hash('sha256', json_encode($legacySettings, JSON_THROW_ON_ERROR)),
    'The default upgrade retains existing policy signatures and credits');

echo "Adaptive network rate policy passed\n";
