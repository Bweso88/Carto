<?php

namespace App\Http\Controllers\Cmdb;

use App\Http\Controllers\Controller;
use App\Models\License;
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

        // On reconstruit l'adresse depuis la route : fonctionne aussi quand MeriMap est dans un sous-dossier
        $licenseId = $notification->data['license_id'] ?? null;

        return $licenseId && License::withTrashed()->whereKey($licenseId)->exists()
            ? to_route('licenses.show', $licenseId)
            : to_route('dashboard');
    }

    public function readAll(Request $request): RedirectResponse
    {
        $request->user()->unreadNotifications->markAsRead();

        return back();
    }
}
