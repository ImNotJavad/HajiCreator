<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\MediaBundle;
use App\Models\MediaItem;
use App\Services\MediaManagementService;
use App\Services\SettingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

class BundleAdminController extends Controller
{
    public function index(Request $request): View
    {
        $q = trim((string) $request->query('q', ''));
        $filter = (string) $request->query('filter', '');

        $query = MediaBundle::query()->whereNull('bot_id')->with(['category', 'uploader'])->withCount('items');

        if ($q !== '') {
            $like = '%'.strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $op = $query->getConnection()->getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';
            $query->where(function ($sub) use ($like, $op): void {
                $sub->whereRaw("code {$op} ? ESCAPE '!'", [$like])
                    ->orWhereRaw("title {$op} ? ESCAPE '!'", [$like])
                    ->orWhereRaw("caption {$op} ? ESCAPE '!'", [$like]);
            });
        }

        match ($filter) {
            'public' => $query->where('is_public', true),
            'hidden' => $query->where('is_public', false),
            'password' => $query->whereNotNull('password')->where('password', '<>', ''),
            default => null,
        };

        $bundles = $query->orderByDesc('id')->paginate(15)->withQueryString();

        return view('admin.bundles.index', compact('bundles'));
    }

    public function create(SettingService $settings): View
    {
        $categories = Category::query()->orderBy('sort_order')->get();
        $maxUploadMb = max(1, (int) ($settings->int('max_upload_mb', 0) ?: config('hajibot.site.web_upload_max_mb', 50)));

        return view('admin.bundles.create', compact('categories', 'maxUploadMb'));
    }

    public function store(Request $request, MediaManagementService $mediaMgmt, SettingService $settings): RedirectResponse
    {
        $maxMb = max(1, (int) ($settings->int('max_upload_mb', 0) ?: config('hajibot.site.web_upload_max_mb', 50)));
        $maxKb = $maxMb * 1024;
        $maxFiles = max(1, (int) config('hajibot.bot.max_bundle_files', 20));

        $data = $request->validate([
            'title' => ['nullable', 'string', 'max:200'],
            'code' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/', 'unique:media_bundles,code'],
            'caption' => ['nullable', 'string', 'max:2000'],
            'password' => ['nullable', 'string', 'max:32'],
            'max_downloads' => ['nullable', 'integer', 'min:0'],
            'category_id' => ['nullable', 'exists:categories,id'],
            'is_public' => ['nullable', 'boolean'],
            'post_to_channel' => ['nullable', 'boolean'],
            'files' => ['required', 'array', 'min:1', "max:{$maxFiles}"],
            'files.*' => ['required', 'file', "max:{$maxKb}"],
        ]);

        $bundle = $mediaMgmt->createWebBundle($request->user(), [
            'title' => $data['title'] ?? null,
            'code' => $data['code'] ?? null,
            'caption' => $data['caption'] ?? null,
            'password' => $data['password'] ?? null,
            'max_downloads' => $data['max_downloads'] ?? 0,
            'category_id' => $data['category_id'] ?? null,
            'is_public' => $request->boolean('is_public'),
        ], $request->file('files', []));

        if ($request->boolean('post_to_channel')) {
            $mediaMgmt->postToMediaChannel($bundle);
        }

        return redirect()->route('admin.bundles.edit', $bundle)->with('status', "بسته {$bundle->code} با موفقیت آپلود و ذخیره شد.");
    }

    public function edit(MediaBundle $bundle): View
    {
        abort_if($bundle->bot_id !== null, 404);
        $bundle->load(['items', 'category']);
        $recentDownloads = $bundle->downloads()->with('user')->orderByDesc('created_at')->limit(50)->get();
        $categories = Category::query()->orderBy('sort_order')->get();

        return view('admin.bundles.edit', compact('bundle', 'categories', 'recentDownloads'));
    }

    public function update(Request $request, MediaBundle $bundle, MediaManagementService $mediaMgmt, SettingService $settings): RedirectResponse
    {
        abort_if($bundle->bot_id !== null, 404);
        $maxMb = max(1, (int) ($settings->int('max_upload_mb', 0) ?: config('hajibot.site.web_upload_max_mb', 50)));
        $maxKb = $maxMb * 1024;
        $maxFiles = max(1, (int) config('hajibot.bot.max_bundle_files', 20));

        $data = $request->validate([
            'title' => ['nullable', 'string', 'max:200'],
            'caption' => ['nullable', 'string', 'max:2000'],
            'max_downloads' => ['required', 'integer', 'min:0'],
            'category_id' => ['nullable', 'exists:categories,id'],
            'is_public' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
            'password' => ['nullable', 'string', 'max:32'],
            'clear_password' => ['nullable', 'boolean'],
            'new_files' => ['nullable', 'array', "max:{$maxFiles}"],
            'new_files.*' => ['file', "max:{$maxKb}"],
        ]);

        $bundle->title = ($data['title'] ?? '') !== '' ? $data['title'] : null;
        $bundle->caption = ($data['caption'] ?? '') !== '' ? $data['caption'] : null;
        $bundle->max_downloads = (int) $data['max_downloads'];
        $bundle->category_id = ! empty($data['category_id']) ? (int) $data['category_id'] : null;
        $bundle->is_public = $request->boolean('is_public');
        $bundle->is_active = $request->boolean('is_active');
        $bundle->save();

        if ($request->boolean('clear_password')) {
            $mediaMgmt->setPassword($bundle, null);
        } elseif (! empty($data['password'])) {
            $mediaMgmt->setPassword($bundle, $data['password']);
        }

        if ($request->hasFile('new_files')) {
            $mediaMgmt->attachUploadedFiles($bundle, $request->file('new_files', []));
        }

        return back()->with('status', 'تغییرات بسته ذخیره شد.');
    }

    public function destroyItem(MediaBundle $bundle, MediaItem $item, MediaManagementService $mediaMgmt): RedirectResponse
    {
        abort_if($bundle->bot_id !== null, 404);
        abort_unless((int) $item->bundle_id === (int) $bundle->id, 404);
        $mediaMgmt->deleteItem($item);

        return back()->with('status', 'فایل از بسته حذف شد.');
    }

    public function destroy(MediaBundle $bundle, MediaManagementService $mediaMgmt): RedirectResponse
    {
        abort_if($bundle->bot_id !== null, 404);
        $mediaMgmt->deleteBundle($bundle);

        return redirect()->route('admin.bundles.index')->with('status', 'بسته رسانه حذف شد.');
    }

    public function bulkDelete(Request $request, MediaManagementService $mediaMgmt): RedirectResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer', 'exists:media_bundles,id'],
        ]);

        $deleted = 0;
        MediaBundle::query()->whereNull('bot_id')->whereIn('id', $data['ids'])->with('items')->get()->each(function (MediaBundle $b) use ($mediaMgmt, &$deleted): void {
            $mediaMgmt->deleteBundle($b);
            $deleted++;
        });

        return back()->with('status', "{$deleted} بسته حذف شد.");
    }

    public function postToChannel(MediaBundle $bundle, MediaManagementService $mediaMgmt): RedirectResponse
    {
        abort_if($bundle->bot_id !== null, 404);
        $ok = $mediaMgmt->postToMediaChannel($bundle);

        return back()->with(
            $ok ? 'status' : 'error',
            $ok ? 'پست با موفقیت به چنل رسانه تلگرام ارسال شد.' : 'ارسال به چنل ناموفق بود (تنظیم چنل رسانه و ادمین‌بودن ربات را بررسی کنید).'
        );
    }

    public function exportCsv(MediaManagementService $mediaMgmt): Response
    {
        $csv = "\xEF\xBB\xBF".$mediaMgmt->csvExport();

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="hajibot-downloads-'.date('Y-m-d').'.csv"',
        ]);
    }
}
