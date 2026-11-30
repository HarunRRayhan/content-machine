<?php

namespace App\Http\Middleware;

use App\Models\AccountAlert;
use App\Support\CurrentWorkspace;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $request->user(),
            ],
            'registrationEnabled' => config('app.registration_enabled'),
            // One-request flash from WorkspaceApiTokensController@store: the
            // freshly minted token's only appearance. Consumed by the API
            // access page into client state, so it survives partial reloads
            // until dismissed there — but a full navigation loses it, which
            // is the point of showing-it-once.
            'newApiToken' => fn () => $request->session()->get('new_api_token'),
            // Open account alerts (an account that needs reconnecting) for the current workspace.
            'accountAlerts' => fn () => ($workspace = app(CurrentWorkspace::class)->get()) === null ? [] : AccountAlert::query()
                ->where('workspace_id', $workspace->id)
                ->open()
                ->orderBy('first_seen_at')
                ->get()
                ->map(fn (AccountAlert $alert): array => [
                    'id' => $alert->id,
                    'severity' => $alert->severity,
                    'message' => $alert->message(),
                ])
                ->all(),
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }
}
