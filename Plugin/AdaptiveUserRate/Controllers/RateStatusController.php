<?php

declare(strict_types=1);

namespace Plugin\AdaptiveUserRate\Controllers;

use App\Models\User;
use App\Services\Plugin\PluginManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Plugin\AdaptiveUserRate\Plugin;

final class RateStatusController
{
    public function __invoke(): JsonResponse
    {
        $user = Auth::guard('sanctum')->user();
        if (!$user instanceof User) {
            abort(401);
        }
        $plugin = app(PluginManager::class)->getEnabledPlugins()['adaptive_user_rate'] ?? null;
        if (!$plugin instanceof Plugin) {
            abort(404);
        }
        return response()->json(['version' => 2, 'data' => $plugin->userStatus($user)])->header('Cache-Control', 'no-store');
    }
}
