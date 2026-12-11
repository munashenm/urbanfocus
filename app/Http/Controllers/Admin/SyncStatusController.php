<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\SyncStatusService;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class SyncStatusController extends Controller
{
    public function index(SyncStatusService $status): View
    {
        return view('admin.sync-status', [
            'suppliers' => $status->suppliers(),
            'catalogue' => $status->catalogue(),
            'pending' => $status->pending(),
            'lossReport' => $status->latestReport('loss-check'),
            'repriceReport' => $status->latestReport('reprice'),
        ]);
    }

    public function queueLossCheck(SyncStatusService $status): RedirectResponse
    {
        $status->queue('pending_loss_check');

        return back()->with('success', 'Loss check queued. It runs on the next schedule:run (within a minute) and does not change any prices.');
    }

    public function queueReprice(SyncStatusService $status): RedirectResponse
    {
        $status->queue('pending_reprice');

        return back()->with('success', 'Reprice dry-run queued. It runs on the next schedule:run (within a minute) and does not change any prices.');
    }
}
