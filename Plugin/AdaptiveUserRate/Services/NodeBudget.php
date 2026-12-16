<?php

declare(strict_types=1);

namespace Plugin\AdaptiveUserRate\Services;

final class NodeBudget
{
    private readonly int $default;
    private readonly array $overrides;

    public function __construct(array $config)
    {
        $this->default = self::validRate($config['default_node_mbps'] ?? null) ?? 180;
        $overrides = [];
        $entries = preg_split('/[,，\n]+/u', (string) ($config['node_rate_overrides'] ?? '')) ?: [];
        foreach ($entries as $entry) {
            if (preg_match('/^\s*(\d+)\s*:\s*(\d+)\s*$/D', $entry, $parts) && (int) $parts[1] > 0) {
                $rate = self::validRate($parts[2]);
                if ($rate !== null) {
                    $overrides[(int) $parts[1]] = $rate;
                }
            }
        }
        $this->overrides = $overrides;
    }

    public function forNode(int $id, bool $enabled, string $type, array $settings): ?int
    {
        if ($id <= 0 || !$enabled) {
            return null;
        }
        return $this->overrides[$id] ?? self::protocolRate($type, $settings) ?? $this->default;
    }

    private static function protocolRate(string $type, array $settings): ?int
    {
        if ($type === 'hysteria') {
            $up = $settings['bandwidth']['up'] ?? null;
            $down = $settings['bandwidth']['down'] ?? null;
        } elseif (!empty($settings['multiplex']['enabled']) && !empty($settings['multiplex']['brutal']['enabled'])) {
            $up = $settings['multiplex']['brutal']['up_mbps'] ?? null;
            $down = $settings['multiplex']['brutal']['down_mbps'] ?? null;
        } else {
            return null;
        }
        $rates = array_filter([self::validRate($up), self::validRate($down)]);
        return $rates ? min($rates) : null;
    }

    private static function validRate(mixed $value): ?int
    {
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
            return null;
        }
        $rate = (int) $value;
        return $rate >= 1 && $rate <= 10000 ? $rate : null;
    }
}
