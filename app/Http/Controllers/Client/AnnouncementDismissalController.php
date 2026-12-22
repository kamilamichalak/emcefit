<?php

namespace App\Http\Controllers\Client;

use App\Domain\Club\Models\Announcement;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Klientka zamyka komunikat krzyżykiem — zapamiętane na koncie, nie na urządzeniu. */
class AnnouncementDismissalController extends Controller
{
    public function store(Request $request, Announcement $announcement): RedirectResponse
    {
        $announcement->dismissedBy()->syncWithoutDetaching([$request->user()->id]);

        return back();
    }
}
