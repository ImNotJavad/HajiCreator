<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AuthTokenService;
use App\Services\JalaliDate;
use App\Services\TelegramClient;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class AuthController extends Controller
{
    public function showLogin(TelegramClient $tg): View|RedirectResponse
    {
        if (Auth::check()) {
            return redirect()->route('account.index');
        }

        return view('web.login', [
            'botUsername' => $tg->botUsername(),
            'widgetEnabled' => (string) config('hajibot.bot.token', '') !== '' && $tg->botUsername() !== 'bot',
        ]);
    }

    public function loginWithOtp(Request $request, AuthTokenService $authTokens): RedirectResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:32'],
        ]);

        $user = $authTokens->consumeOtp($data['code']);
        if (! $user) {
            return back()->withErrors(['code' => 'کد ورود نامعتبر یا منقضی شده است. در ربات /weblogin بزنید.'])->withInput();
        }
        if ($user->is_banned || $user->isTempBanned()) {
            return back()->withErrors(['code' => 'حساب کاربری شما مسدود است.']);
        }

        Auth::login($user, true);
        $request->session()->regenerate();

        return redirect()->intended($user->isAdmin() ? route('admin.dashboard') : route('account.index'));
    }

    public function telegramWidgetCallback(Request $request, AuthTokenService $authTokens): RedirectResponse
    {
        $payload = $request->only(['id', 'first_name', 'last_name', 'username', 'photo_url', 'auth_date', 'hash']);
        if (! $authTokens->verifyTelegramWidgetPayload($payload)) {
            return redirect()->route('login')->withErrors(['auth' => 'اعتبارسنجی ورود تلگرام ناموفق بود.']);
        }

        $name = trim((string) ($payload['first_name'] ?? '').' '.(string) ($payload['last_name'] ?? ''));
        $user = $authTokens->findOrCreateTelegramUser(
            (int) $payload['id'],
            $name,
            $payload['username'] ?? null,
            $payload['photo_url'] ?? null
        );

        if ($user->is_banned || $user->isTempBanned()) {
            return redirect()->route('login')->withErrors(['auth' => 'حساب کاربری شما مسدود است.']);
        }

        Auth::login($user, true);
        $request->session()->regenerate();

        return redirect()->intended($user->isAdmin() ? route('admin.dashboard') : route('account.index'));
    }

    public function loginWithPassword(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        if (! Auth::attempt($credentials, $request->boolean('remember'))) {
            return back()->withErrors(['email' => 'ایمیل یا رمز عبور اشتباه است.'])->withInput();
        }

        $user = Auth::user();
        if ($user && ($user->is_banned || $user->isTempBanned())) {
            Auth::logout();

            return back()->withErrors(['email' => 'حساب کاربری شما مسدود است.']);
        }

        $request->session()->regenerate();

        return redirect()->intended($user && $user->isAdmin() ? route('admin.dashboard') : route('account.index'));
    }

    public function register(Request $request, JalaliDate $jalali): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'ref' => ['nullable', 'string', 'max:32'],
        ]);

        $refCode = trim((string) ($data['ref'] ?? $request->session()->pull('ref_code', '')));
        $referrer = $refCode !== '' ? User::query()->where('referral_code', $refCode)->first() : null;

        // SECURITY: Unverified email signups start with 0 coins and do NOT mint referral rewards
        // (prevents unlimited coin-farming via disposable emails; Telegram signup bonus stays intact).
        $user = new User([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => $data['password'],
            'joined_jalali' => $jalali->today(),
        ]);
        $user->coins = 0;
        if ($referrer) {
            $user->referred_by = $referrer->id;
        }
        $user->save();

        $user->ensureReferralCode();

        Auth::login($user, true);
        $request->session()->regenerate();

        return redirect()->route('studio.index')->with('status', 'ثبت‌نام با موفقیت انجام شد! به استودیو ساخت ربات خوش آمدید.');
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home');
    }
}
