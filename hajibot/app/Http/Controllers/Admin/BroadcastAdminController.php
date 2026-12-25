<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Broadcast;
use App\Services\BroadcastService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class BroadcastAdminController extends Controller
{
    public function index(): View
    {
        $broadcasts = Broadcast::query()->with('creator')->orderByDesc('id')->paginate(15);

        return view('admin.broadcasts.index', compact('broadcasts'));
    }

    public function store(Request $request, BroadcastService $service): RedirectResponse
    {
        $data = $request->validate([
            'message_text' => ['required', 'string', 'min:2', 'max:4000'],
            'target_filter' => ['required', 'in:all,active_recent,admins'],
        ]);

        if ($service->hasActiveBroadcast()) {
            return back()->withErrors(['message_text' => 'در حال حاضر یک ارسال همگانی فعال در صف است. ابتدا آن را لغو کنید.'])->withInput();
        }

        $broadcast = $service->start($request->user(), 'web_text', $data['message_text'], null, null, $data['target_filter']);
        if (! $broadcast) {
            return back()->withErrors(['message_text' => 'در حال حاضر یک ارسال همگانی فعال در صف است. ابتدا آن را لغو کنید.'])->withInput();
        }

        return redirect()->route('admin.broadcasts.index')->with('status', "ارسال همگانی #{$broadcast->id} در صف قرار گرفت ({$broadcast->total_targets} مخاطب).");
    }

    public function cancel(Broadcast $broadcast, BroadcastService $service): RedirectResponse
    {
        $service->cancel($broadcast);

        return back()->with('status', "ارسال #{$broadcast->id} لغو شد.");
    }

    public function statusJson(Broadcast $broadcast): JsonResponse
    {
        return response()->json([
            'id' => $broadcast->id,
            'status' => $broadcast->status,
            'ok_count' => $broadcast->ok_count,
            'fail_count' => $broadcast->fail_count,
            'total_targets' => $broadcast->total_targets,
            'percent' => $broadcast->progressPercent(),
        ]);
    }
}
