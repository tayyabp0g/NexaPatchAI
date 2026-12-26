<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\VerificationEmailService;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

class EmailVerificationController extends Controller
{
    public function __construct(
        private readonly VerificationEmailService $verificationEmailService,
    ) {}

    public function notice(): View
    {
        return view('auth.verify-email');
    }

    public function verify(Request $request, int $id, string $hash): RedirectResponse
    {
        $user = User::findOrFail($id);

        abort_unless(hash_equals(sha1($user->getEmailForVerification()), $hash), 403);

        if ($user->markEmailAsVerified()) {
            event(new Verified($user));
        }

        return redirect()->route('login')->with('status', 'Email verified. You can now sign in.');
    }

    public function resend(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email:rfc', 'max:190'],
        ]);

        $user = User::query()
            ->where('email', Str::lower($data['email']))
            ->first();

        if ($user && ! $user->hasVerifiedEmail()) {
            $this->verificationEmailService->send($user);
        }

        return back()->with('status', 'If that account needs verification, a new link has been sent.');
    }
}
