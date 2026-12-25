<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\AdBanner;
use App\Models\MediaBookmark;
use App\Models\MediaBundle;
use App\Models\MediaItem;
use App\Models\MediaReaction;
use App\Models\User;
use App\Services\MediaDeliveryService;
use App\Services\QrCodeService;
use App\Services\SettingService;
use App\Services\TextFormatter;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class BundleController extends Controller
{
    private function assertWebAccessible(MediaBundle $bundle, ?User $user): void
    {
        if (! $bundle->is_active) {
            abort(404);
        }
        // Private child-bot bundles are restricted to their bot owner or platform admins on the web
        if ($bundle->bot_id !== null && ! $bundle->is_public) {
            $bundle->loadMissing('bot');
            $isBotOwner = $user && $bundle->bot && (int) $bundle->bot->owner_id === (int) $user->id;
            $isAdmin = $user && $user->isAdmin();
            if (! $isBotOwner && ! $isAdmin) {
                abort(404);
            }
        }
    }

    private function passwordToken(MediaBundle $bundle): string
    {
        return hash('sha256', (string) ($bundle->password ?? ''));
    }

    private function isUnlockedInSession(Request $request, MediaBundle $bundle): bool
    {
        if (! $bundle->hasPassword()) {
            return true;
        }
        $stored = $request->session()->get("unlocked_bundle_{$bundle->code}");

        return is_string($stored) && hash_equals($this->passwordToken($bundle), $stored);
    }

    public function show(
        Request $request,
        string $code,
        QrCodeService $qr,
        TextFormatter $formatter,
        SettingService $settings,
    ): View {
        $bundle = MediaBundle::query()
            ->with(['items', 'category', 'bot'])
            ->where('code', $code)
            ->where('is_active', true)
            ->firstOrFail();

        $user = $request->user();
        $this->assertWebAccessible($bundle, $user);

        $unlocked = $this->isUnlockedInSession($request, $bundle);
        // For child-bot bundles, deep-link QR/button must point to the child bot (not Master Bot)
        if ($bundle->bot_id !== null && $bundle->bot && trim((string) $bundle->bot->username) !== '') {
            $childUsername = ltrim(trim((string) $bundle->bot->username), '@');
            $telegramUrl = "https://t.me/{$childUsername}?start=dl_{$bundle->code}";
        } else {
            $telegramUrl = $formatter->downloadLink($bundle->code, false);
        }
        $pageUrl = route('files.show', $bundle->code);

        $signedUrls = [];
        if ($unlocked && ! $bundle->isLimitReached()) {
            foreach ($bundle->items as $item) {
                if ($item->isWebDownloadable()) {
                    $signedUrls[$item->id] = URL::temporarySignedRoute(
                        'files.download',
                        now()->addMinutes(30),
                        ['bundle' => $bundle->code, 'item' => $item->id]
                    );
                }
            }
        }

        $bookmarked = $user ? MediaBookmark::query()->where('bundle_id', $bundle->id)->where('user_id', $user->id)->exists() : false;
        $userReaction = $user ? MediaReaction::query()->where('bundle_id', $bundle->id)->where('user_id', $user->id)->first() : null;

        $frontAd = $settings->is('ad_active', 'yes')
            ? AdBanner::query()->activeAt('front')->whereIn('kind', ['text', 'web_banner'])->inRandomOrder()->first()
            : null;
        $backAd = $settings->is('ad_active', 'yes')
            ? AdBanner::query()->activeAt('back')->whereIn('kind', ['text', 'web_banner'])->inRandomOrder()->first()
            : null;

        return view('web.bundle-show', [
            'bundle' => $bundle,
            'unlocked' => $unlocked,
            'signedUrls' => $signedUrls,
            'telegramUrl' => $telegramUrl,
            'qrDataUri' => $qr->dataUri($telegramUrl),
            'pageUrl' => $pageUrl,
            'bookmarked' => $bookmarked,
            'userReaction' => $userReaction,
            'frontAd' => $frontAd,
            'backAd' => $backAd,
            'likesEnabled' => $settings->is('like_active'),
        ]);
    }

    public function unlock(Request $request, string $code, MediaDeliveryService $delivery): RedirectResponse
    {
        $bundle = MediaBundle::query()->where('code', $code)->where('is_active', true)->firstOrFail();
        $this->assertWebAccessible($bundle, $request->user());

        $data = $request->validate([
            'password' => ['required', 'string', 'max:50'],
        ]);

        if (! $delivery->verifyPassword($bundle, $data['password'])) {
            return back()->withErrors(['password' => 'رمز عبور اشتباه است.']);
        }

        // Store hash fingerprint of current password so rotating password invalidates prior sessions
        $bundle->refresh();
        $request->session()->put("unlocked_bundle_{$bundle->code}", $this->passwordToken($bundle));

        return redirect()->route('files.show', $bundle->code)->with('status', 'قفل فایل باز شد.');
    }

    public function react(Request $request, string $code, MediaDeliveryService $delivery): JsonResponse|RedirectResponse
    {
        $bundle = MediaBundle::query()->where('code', $code)->where('is_active', true)->firstOrFail();
        $this->assertWebAccessible($bundle, $request->user());

        $data = $request->validate([
            'is_like' => ['required', 'boolean'],
        ]);

        $res = $delivery->react($bundle, $request->user(), (bool) $data['is_like']);
        if ($request->expectsJson()) {
            if ($res === 'duplicate') {
                return response()->json(['ok' => false, 'message' => 'شما قبلا رای داده‌اید.'], 409);
            }

            return response()->json(['ok' => true, 'likes' => $res['likes'], 'dislikes' => $res['dislikes']]);
        }

        return back()->with(
            $res === 'duplicate' ? 'error' : 'status',
            $res === 'duplicate' ? 'شما قبلا به این بسته واکنش داده‌اید.' : 'بازخورد شما ثبت شد.'
        );
    }

    public function bookmark(Request $request, string $code): RedirectResponse
    {
        $bundle = MediaBundle::query()->where('code', $code)->where('is_active', true)->firstOrFail();
        $this->assertWebAccessible($bundle, $request->user());
        $user = $request->user();

        $existing = MediaBookmark::query()
            ->where('bundle_id', $bundle->id)
            ->where('user_id', $user->id)
            ->first();

        if ($existing) {
            $existing->delete();

            return back()->with('status', 'از نشان‌شده‌ها حذف شد.');
        }

        try {
            MediaBookmark::query()->create([
                'bundle_id' => $bundle->id,
                'user_id' => $user->id,
                'created_at' => now(),
            ]);
        } catch (QueryException) {
            // Concurrent bookmark click already inserted
        }

        return back()->with('status', 'به نشان‌شده‌ها اضافه شد.');
    }

    public function download(
        Request $request,
        MediaBundle $bundle,
        MediaItem $item,
        MediaDeliveryService $delivery,
    ): Response {
        $this->assertWebAccessible($bundle, $request->user());

        if (! $this->isUnlockedInSession($request, $bundle)) {
            abort(403, 'برای دانلود این فایل ابتدا رمز عبور را وارد کنید.');
        }

        return $delivery->streamItemForWeb($bundle, $item, $request->user(), (string) $request->ip());
    }
}
