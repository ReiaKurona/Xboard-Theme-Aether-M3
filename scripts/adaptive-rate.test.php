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
    $samples = array_map(static fn (array $speed): array => [[...$speed, 1000, 1.]], $speeds);
    for ($minute = 0; $minute < $minutes; $minute++) {
        $state = $policy->observe($state, $samples, 60, $plans);
    }
    return $state;
}

$policy = new RatePolicy(['sustained_duty_percent' => 80]);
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
    $legacySettings['sustainable_percent'], $legacySettings['daily_recharge_points'], $legacySettings['sustained_duty_percent']);
check($legacy->signature() === hash('sha256', json_encode($legacySettings, JSON_THROW_ON_ERROR)),
    'The default upgrade retains existing policy signatures and credits');

$queued = RatePolicy::mergeTraffic([], [1 => [11250000, 5625000], -2 => [1000, 0]]);
$batched = RatePolicy::mergeTraffic($queued, [1 => [11250000, 5625000], 2 => [0, 22500000]]);
check(RatePolicy::sampleRates($batched, 180) == [1 => [1., .5], 2 => [0., 1.]],
    'Back-to-back batches and a delayed REST report use all valid byte deltas');
check(RatePolicy::canScoreSample(180, 15), 'A three-minute REST report can still update QoS points');
check(!RatePolicy::canScoreSample(720, 15), 'A report after a long gap does not count toward sustained use');
check(RatePolicy::staleSeconds(15) > 300, 'Recent samples stay visible across sparse REST reports');

$splitTraffic = [1 => [[550, 400, 1000, 1.], [450, 300, 1000, 1.]]];
$split = [];
for ($minute = 0; $minute < 5; $minute++) {
    $split = $policy->observe($split, $splitTraffic, 60);
}
check(abs($split[1]['points'] - $short[1]['points']) < 1e-6, 'Concurrent servers debit one account balance using combined directional load');
check($policy->observe([], [2 => [[40, 0, 1000, 1.], [0, 40, 1000, 1.]]], 60) === [],
    'Traffic in opposite directions is not added together');
$rotated = $policy->observe($split, [1 => [[250, 0, 250, 1.]]], 60);
check($rotated[1]['points'] < $split[1]['points'], 'Switching to a server with a different capacity keeps the same balance and history');
$idleStart = [1 => ['points' => 25., 'tier' => 0]];
$idleSamples = [1 => [[0, 0, 1000, 1.], [0, 0, 500, 1.]]];
check($policy->observe($idleStart, $idleSamples, 60) === $policy->observe($idleStart, [], 60),
    'Multiple idle servers recharge an account only once');
$held = $policy->observe($lowest, [1 => [[50, 0, 1000, 1.], [0, 0, 500, 1.]]], 60);
check($held[1]['points'] === -20. && $held[1]['tier'] === 3,
    'A saturated server pauses shared recovery even when another server is idle');
check($policy->capsForUsers($first, 1000)[1] !== $policy->capsForUsers($first, 500)[1],
    'One shared tier produces node-specific bandwidth limits');
$migration = $policy->mergeLegacyAccounts([1 => ['points' => 12., 'tier' => 0]], [
    1 => ['points' => -8., 'tier' => 2, 'window' => [[1., 600]]],
    5 => ['points' => 60., 'tier' => 0],
]);
check($migration === [1 => ['points' => -8., 'tier' => 2], 5 => ['points' => 60., 'tier' => 0]],
    'Upgrade migrates the lowest balance for each user and clears old per-server history');

$adaptive = new RatePolicy();
check($adaptive->signature() === $policy->signature(), 'Changing the rolling duty threshold retains shared credits');
$load = [1 => [[1000, 0, 1000, 1.]]];
$usage = [1 => [[20 * 1000 * 125000, 0, 1000, 20]]];
$withPauses = [];
for ($cycle = 0; $cycle < 25; $cycle++) {
    for ($tick = 0; $tick < 6; $tick++) {
        $withPauses = $adaptive->observe($withPauses, $tick < 3 ? $load : [], 20, [], $tick < 3 ? $usage : []);
    }
}
check($withPauses[1]['tier'] >= 1, 'One minute of full load followed by one minute idle eventually triggers a limit');

$delayedUsage = [1 => [[180 * 1000 * 125000, 0, 1000, 180]]];
$delayed = $adaptive->observe([], [], 20, [], $delayedUsage);
$expectedDebit = 180 / 6 * (100 / 600);
check(abs($delayed[1]['points'] - (100 - $expectedDebit + 100 / 86400 * 20)) < 1e-6,
    'A delayed three-minute report debits the transferred volume even if the latest speed is idle');
$recharged = $adaptive->observe($delayed, $load, 20, [], []);
check($recharged[1]['points'] > $delayed[1]['points'],
    'An already billed rate observation does not trigger a second debit');

echo "Adaptive network rate policy passed\n";
