<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdBanner;
use App\Services\SettingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;

class AdAdminController extends Controller
{
    public function index(SettingService $settings): View
    {
        $ads = AdBanner::query()->orderByDesc('id')->get();

        return view('admin.ads.index', [
            'ads' => $ads,
            'adActive' => $settings->is('ad_active', 'yes'),
            'defaultPos' => (string) $settings->raw('ad_pos', 'back'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'kind' => ['required', 'in:text,web_banner'],
            'title' => ['nullable', 'string', 'max:200'],
            'text' => ['nullable', 'string', 'max:2000'],
            'target_url' => ['nullable', 'url:http,https', 'max:500'],
            'position' => ['required', 'in:front,back'],
            'image' => ['nullable', 'image', 'max:4096'],
        ]);

        $imagePath = null;
        if ($request->hasFile('image')) {
            $imagePath = $request->file('image')->store('ads', 'public');
        }

        AdBanner::query()->create([
            'kind' => $imagePath ? 'web_banner' : $data['kind'],
            'title' => $data['title'] ?? null,
            'text' => $data['text'] ?? null,
            'image_path' => $imagePath,
            'target_url' => $data['target_url'] ?? null,
            'position' => $data['position'],
            'is_active' => true,
        ]);

        return back()->with('status', 'بنر تبلیغاتی جدید اضافه شد.');
    }

    public function toggle(AdBanner $ad): RedirectResponse
    {
        $ad->is_active = ! $ad->is_active;
        $ad->save();

        return back()->with('status', 'وضعیت بنر تغییر کرد.');
    }

    public function destroy(AdBanner $ad): RedirectResponse
    {
        if ($ad->image_path) {
            Storage::disk('public')->delete($ad->image_path);
        }
        $ad->delete();

        return back()->with('status', 'بنر حذف شد.');
    }

    public function toggleGlobal(Request $request, SettingService $settings): RedirectResponse
    {
        $settings->setMany([
            'ad_active' => $request->boolean('ad_active') ? 'yes' : 'no',
            'ad_pos' => $request->input('ad_pos') === 'front' ? 'front' : 'back',
        ]);

        return back()->with('status', 'تنظیمات کلی تبلیغات به‌روز شد.');
    }
}
