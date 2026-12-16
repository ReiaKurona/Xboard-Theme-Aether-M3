<?php

declare(strict_types=1);

namespace Plugin\AdaptiveUserRate\Services;

use App\Models\Plan;
use App\Models\Plugin;
use App\Models\ServerGroup;
use App\Services\Plugin\PluginConfigService;
use Illuminate\Support\Facades\DB;

final class SettingsForm extends PluginConfigService
{
    private const CODE = 'adaptive_user_rate';

    public function getConfig(string $pluginCode): array
    {
        $fields = parent::getConfig($pluginCode);
        if ($pluginCode === self::CODE && isset($fields['scope_selector'])) {
            $fields['scope_selector']['value'] = 'keep';
            unset($fields['scope_mode'], $fields['scope_targets'], $fields['idle_recovery_seconds']);
        }
        return $fields;
    }

    public function updateConfig(string $pluginCode, array $config): bool
    {
        if ($pluginCode !== self::CODE) {
            return parent::updateConfig($pluginCode, $config);
        }
        return DB::transaction(function () use ($pluginCode, $config): bool {
            $record = Plugin::query()->where('code', $pluginCode)->lockForUpdate()->firstOrFail();
            $current = json_decode($record->config ?: '{}', true, 512, JSON_THROW_ON_ERROR);
            $targets = UserScope::targets($current);
            $mode = $current['scope_mode'] ?? 'all';
            $action = $config['scope_selector'] ?? 'keep';
            if ($action === 'all' || $action === 'clear') {
                $mode = $action === 'all' ? 'all' : 'selected';
                $targets = [];
            } elseif ($action !== 'keep') {
                if (!is_string($action) || !preg_match('/^(add|remove):((group|plan):[1-9]\d*)$/D', $action, $parts) ||
                    !isset($this->catalog()[$parts[2]])) {
                    throw new \InvalidArgumentException('所選權限組或套餐已不存在，請重新開啟設定。');
                }
                $target = $parts[2];
                if ($parts[1] === 'add') {
                    $mode = 'selected';
                    $targets = array_values(array_unique([...$targets, $target]));
                } elseif ($mode === 'selected') {
                    $targets = array_values(array_diff($targets, [$target]));
                }
            }
            unset($config['scope_selector']);
            $config['scope_mode'] = $mode;
            $config['scope_targets'] = $targets;
            return parent::updateConfig($pluginCode, array_replace($current, $config));
        });
    }

    protected function getDefaultConfig(string $pluginCode): array
    {
        $fields = parent::getDefaultConfig($pluginCode);
        if ($pluginCode !== self::CODE || !$fields) {
            return $fields;
        }

        $current = $this->getDbConfig($pluginCode);
        $targets = UserScope::targets($current);
        $catalog = $this->catalog();
        $labels = array_values(array_intersect_key($catalog, array_fill_keys($targets, true)));
        $appliesToAll = ($current['scope_mode'] ?? 'all') === 'all';
        if ($appliesToAll) {
            $options = [self::option('keep', '套用到全部用戶')];
        } else {
            $selected = $targets ? '已選項目不可用' : '已暫停套用';
            if ($labels) {
                $selected = '已選 ' . count($labels) . ' 項 · ' . implode('、', array_slice($labels, 0, 2));
            }
            $options = [self::option('keep', $selected), self::option('all', '套用到全部用戶')];
        }
        if ($appliesToAll || $targets) {
            $options[] = self::option('clear', '清空選擇並暫停套用');
        }
        foreach ($catalog as $value => $label) {
            $alreadySelected = !$appliesToAll && in_array($value, $targets, true);
            $options[] = self::option(($alreadySelected ? 'remove:' : 'add:') . $value, ($alreadySelected ? '移除 ' : '加入 ') . $label);
        }
        $fields['scope_selector']['options'] = $options;
        $fields['scope_mode'] = ['type' => 'internal', 'default' => 'all'];
        $fields['scope_targets'] = ['type' => 'internal', 'default' => []];
        // Preserve the old value for cached policy signatures during upgrade.
        $fields['idle_recovery_seconds'] = ['type' => 'internal', 'default' => 300];
        return $fields;
    }

    private function catalog(): array
    {
        $catalog = [];
        foreach (ServerGroup::query()->orderBy('id')->get(['id', 'name']) as $group) {
            $catalog['group:' . $group->id] = "權限組 · {$group->name} (#{$group->id})";
        }
        foreach (Plan::query()->orderBy('id')->get(['id', 'name']) as $plan) {
            $catalog['plan:' . $plan->id] = "套餐 · {$plan->name} (#{$plan->id})";
        }
        return $catalog;
    }

    private static function option(string $value, string $label): array
    {
        return ['value' => $value, 'label' => $label];
    }
}
