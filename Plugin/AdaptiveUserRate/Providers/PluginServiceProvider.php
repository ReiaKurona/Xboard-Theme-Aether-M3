<?php

declare(strict_types=1);

namespace Plugin\AdaptiveUserRate\Providers;

use App\Services\Plugin\PluginConfigService;
use Illuminate\Support\ServiceProvider;
use Plugin\AdaptiveUserRate\Services\SettingsForm;

final class PluginServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->extend(PluginConfigService::class, static fn () => new SettingsForm());
    }
}
