<?php

namespace App\Http\Controllers\Cmdb;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Notifications affichées dans la cloche (alertes de licences…). */
class NotificationController extends Controller
{
    /** Marque la notification comme lue puis ouvre l'élément concerné. */
    public function open(Request $request, string $id): RedirectResponse
    {
        $notification = $request->user()->notifications()->findOrFail($id);
        $notification->markAsRead();

        $url = (string) ($notification->data['url'] ?? '');

        return str_starts_with($url, '/') && ! str_starts_with($url, '//') ? redirect($url) : to_route('dashboard');
    }

    public function readAll(Request $request): RedirectResponse
    {
        $request->user()->unreadNotifications->markAsRead();

        return back();
    }
}
