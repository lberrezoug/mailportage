<?php

namespace App\Http\Controllers\Auth;

use App\Auth\Accounts;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use PragmaRX\Google2FA\Google2FA;

final class TwoFactorController
{
    public function __construct(private readonly Accounts $accounts, private readonly Google2FA $totp) {}

    public function form(Request $request): View|RedirectResponse
    {
        if ($request->user()->totp_confirmed_at !== null) {
            return redirect($request->session()->get('two_factor') === $request->user()->id ? '/' : '/login');
        }
        $secret = $this->pending($request) ?? $this->totp->generateSecretKey(32);
        $request->session()->put('two_factor_secret', ['user' => $request->user()->id, 'secret' => $secret]);
        $svg = (new Writer(new ImageRenderer(new RendererStyle(200, 0), new SvgImageBackEnd)))
            ->writeString($this->totp->getQRCodeUrl((string) config('app.name'), $request->user()->email, $secret));

        return view('auth.two-factor', ['qr' => substr($svg, (int) strpos($svg, '<svg')), 'secret' => trim(chunk_split($secret, 4, ' '))]);
    }

    /** The secret shown to this person, never one shown to somebody else in the same browser. */
    private function pending(Request $request): ?string
    {
        $kept = $request->session()->get('two_factor_secret');

        return is_array($kept) && $kept['user'] === $request->user()->id ? $kept['secret'] : null;
    }

    public function enable(Request $request): View|RedirectResponse
    {
        $secret = $this->pending($request);
        if ($secret === null || $request->user()->totp_confirmed_at !== null) {
            return redirect('/two-factor');
        }
        $code = (string) preg_replace('/\s+/', '', $request->validate(['code' => 'required|string|max:20'])['code']);
        $codes = $this->accounts->enableTwoFactor($request->user(), $secret, $code)
            ?? throw ValidationException::withMessages(['code' => __('auth.wrong_code')]);
        $request->session()->forget('two_factor_secret');
        $request->session()->regenerate();
        $request->session()->put('two_factor', $request->user()->id);
        $this->accounts->signedIn($request->user());

        return view('auth.recovery-codes', ['codes' => $codes]);
    }
}
