<?php

namespace App\Services;

use App\Models\Client;
use App\Models\User;

/** Sidebar definition. Modules not yet built are flagged "soon" (labelled, never silently empty). */
class Navigation
{
    public function build(User $user, ?string $active): array
    {
        $is = fn (string $key) => $active === $key;
        $settingsKeys = ['settings.general', 'settings.gsc', 'settings.gemini', 'settings.rules', 'settings.automation', 'settings.client-data', 'settings.users'];

        $settings = [
            ['label' => 'General', 'url' => route('settings.general'), 'active' => $is('settings.general')],
            ['label' => 'GSC Integration', 'url' => route('settings.gsc'), 'active' => $is('settings.gsc')],
            ['label' => 'Google Gemini', 'url' => route('settings.gemini'), 'active' => $is('settings.gemini')],
            ['label' => 'SEO Rules', 'url' => route('settings.rules'), 'active' => $is('settings.rules')],
            ['label' => 'Automation', 'url' => route('settings.automation'), 'active' => $is('settings.automation')],
            ['label' => 'Client Data', 'url' => route('settings.client-data'), 'active' => $is('settings.client-data')],
        ];
        $settings[] = ['label' => 'User Management', 'url' => route('users.index'), 'active' => $is('settings.users')];

        return [[
            'label' => null,
            'items' => array_values(array_filter([
                ['key' => 'dashboard', 'label' => 'Dashboard', 'icon' => 'layout-dashboard', 'url' => route('dashboard'), 'active' => $is('dashboard')],
                ['key' => 'clients', 'label' => 'Clients', 'icon' => 'building-2', 'url' => route('clients.index'), 'active' => $is('clients'), 'count' => Client::accessibleBy($user)->count()],
                ['key' => 'gsc', 'label' => 'GSC Performance', 'icon' => 'chart-line', 'url' => route('gsc.performance'), 'active' => $is('gsc')],
                ['key' => 'opportunities', 'label' => 'SEO Opportunities', 'icon' => 'lightbulb', 'url' => route('opportunities.index'), 'active' => $is('opportunities')],
                ['key' => 'tasks', 'label' => 'Tasks', 'icon' => 'square-check-big', 'url' => route('tasks.index'), 'active' => $is('tasks')],
                ['key' => 'history', 'label' => 'Analysis History', 'icon' => 'history', 'url' => route('analysis.index'), 'active' => $is('history')],
                ['key' => 'reports', 'label' => 'Reports', 'icon' => 'file-chart-column', 'url' => route('reports.index'), 'active' => $is('reports')],
                $user->isAdmin() ? ['key' => 'settings', 'label' => 'Settings', 'icon' => 'settings', 'active' => in_array($active, $settingsKeys, true), 'children' => $settings] : null,
                ['key' => 'logs', 'label' => 'Activity Logs', 'icon' => 'scroll-text', 'url' => route('logs.index'), 'active' => $is('logs')],
            ])),
        ]];
    }
}
