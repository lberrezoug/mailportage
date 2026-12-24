<?php

namespace App\Http\Controllers;

use App\Auth\Accounts;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Each person decides whether to receive the emails about migrations. */
final class AlertController
{
    public function show(Request $request): View
    {
        abort_if($request->user()->role === 'viewer', 404);

        return view('alerts', ['user' => $request->user()]);
    }

    public function save(Request $request, Accounts $accounts): RedirectResponse
    {
        abort_if($request->user()->role === 'viewer', 404);
        $accounts->wantAlerts($request->user(), (bool) ($request->validate(['alerts' => 'boolean'])['alerts'] ?? false));

        return redirect('/alerts')->with('status', __('alerts.saved'));
    }
}
