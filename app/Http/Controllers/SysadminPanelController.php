<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AuditLogService;
use App\Services\Auth\MfaService;
use App\Services\Sysadmin\SystemConfigService;
use App\Services\Sysadmin\SystemHealthService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;

class SysadminPanelController extends Controller
{
    public function __construct(
        private readonly SystemHealthService $health,
        private readonly SystemConfigService $config,
        private readonly AuditLogService $auditLogs,
        private readonly MfaService $mfa,
    ) {}

    public function showLogin(Request $request): Response|RedirectResponse
    {
        $user = Auth::guard('sysadmin')->user();

        if ($user instanceof User && $user->isActive() && $user->isSysadmin()) {
            return redirect()->route('sysadmin.panel');
        }

        return response()
            ->view('sysadmin.login')
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, private')
            ->header('Pragma', 'no-cache');
    }

    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        if (! Auth::guard('sysadmin')->attempt($credentials)) {
            $email = strtolower(trim((string) $credentials['email']));

            $this->auditLogs->log(
                action: 'sysadmin.panel.login_failed',
                user: User::query()->where('email', $email)->first(),
                oldValues: ['email' => $email],
            );

            return back()
                ->withInput($request->only('email'))
                ->withErrors(['email' => 'Invalid email or password.']);
        }

        /** @var User $user */
        $user = Auth::guard('sysadmin')->user();

        if (! $user->isActive() || ! $user->isSysadmin()) {
            Auth::guard('sysadmin')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return back()
                ->withInput($request->only('email'))
                ->withErrors(['email' => 'This account does not have System Operations Administrator (sysadmin) access.']);
        }

        $refusal = $this->mfa->refusal($user, $request->input('mfa_code'));

        if ($refusal !== null) {
            if ($request->filled('mfa_code')) {
                $this->auditLogs->log(action: 'sysadmin.panel.mfa_failed', user: $user);
            }

            Auth::guard('sysadmin')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return back()
                ->withInput($request->only('email'))
                ->withErrors(['mfa_code' => $refusal]);
        }

        $request->session()->regenerate();

        $this->auditLogs->log(
            action: 'sysadmin.panel.login',
            user: $user,
        );

        return redirect()->intended(route('sysadmin.panel'));
    }

    public function logout(Request $request): RedirectResponse
    {
        $user = Auth::guard('sysadmin')->user();

        if ($user instanceof User) {
            $this->auditLogs->log(
                action: 'sysadmin.panel.logout',
                user: $user,
            );
        }

        Auth::guard('sysadmin')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('sysadmin.panel.login');
    }

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        return response()
            ->view('sysadmin.panel', [
                'user' => $user,
                'initialHealth' => $this->health->collect(),
                'initialConfig' => $this->config->inspect(),
            ])
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, private')
            ->header('Pragma', 'no-cache');
    }
}
