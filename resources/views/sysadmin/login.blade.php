@php
    $logo = asset(config('api-docs.logo', 'images/courtflex_logo.png'));
    $appName = (string) config('app.name', 'CourtFlex');
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" data-theme="dark">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <meta name="robots" content="noindex, nofollow">

        <title>{{ $appName }} — System Operations Sign In</title>

        <link rel="icon" type="image/png" href="{{ $logo }}">
        <script>
            (() => {
                const stored = localStorage.getItem('sysadmin-panel-theme');
                const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;
                document.documentElement.dataset.theme = stored ?? (prefersDark ? 'dark' : 'light');
            })();
        </script>

        @fonts('inter')
        @vite(['resources/css/sysadmin-panel.css'])
    </head>
    <body class="auth-body">
        <main class="auth-shell">
            <div class="auth-card">
                <div class="auth-header">
                    <div class="auth-brand">
                        <img src="{{ $logo }}" alt="{{ $appName }}" class="brand-logo">
                        <div>
                            <div class="auth-title-row">
                                <h1>{{ $appName }}</h1>
                                <span class="pill pill-accent">SysAdmin</span>
                            </div>
                            <p class="muted">System Operations &amp; Infrastructure Console</p>
                        </div>
                    </div>
                </div>

                @if ($errors->any())
                    <div class="alert alert-danger" role="alert">
                        <strong>Sign-in failed.</strong>
                        <span>{{ $errors->first() }}</span>
                    </div>
                @endif

                <form method="POST" action="{{ route('sysadmin.panel.login.submit') }}" class="auth-form" novalidate>
                    @csrf
                    <div class="field">
                        <label for="email">System Administrator Email</label>
                        <input
                            id="email"
                            name="email"
                            type="email"
                            value="{{ old('email') }}"
                            required
                            autofocus
                            autocomplete="username"
                            placeholder="sysadmin@courtflex.online"
                        >
                    </div>

                    <div class="field">
                        <label for="password">Password</label>
                        <input
                            id="password"
                            name="password"
                            type="password"
                            required
                            autocomplete="current-password"
                            placeholder="••••••••••••"
                        >
                    </div>

                    <div class="field">
                        <label for="mfa_code">Authenticator code</label>
                        <input
                            id="mfa_code"
                            name="mfa_code"
                            type="text"
                            inputmode="numeric"
                            maxlength="7"
                            autocomplete="one-time-code"
                            aria-describedby="mfa_code_hint"
                            placeholder="123456"
                        >
                        <span id="mfa_code_hint" class="muted">Leave blank if two-step sign-in isn't on for your account.</span>
                    </div>

                    <button type="submit" class="btn btn-primary btn-block" data-login-submit>
                        <span class="btn-label">Sign in to Operations Panel</span>
                    </button>
                </form>

                <div class="auth-footer">
                    <span>Restricted to provisioned <code>sysadmin</code> accounts only.</span>
                    <span class="mono">{{ strtoupper((string) config('app.env')) }}</span>
                </div>
            </div>
        </main>
        <script>
            document.querySelector('.auth-form')?.addEventListener('submit', (e) => {
                const btn = e.currentTarget.querySelector('[data-login-submit]');
                if (btn) {
                    btn.disabled = true;
                    btn.classList.add('is-loading');
                    const lbl = btn.querySelector('.btn-label');
                    if (lbl) lbl.textContent = 'Signing in…';
                }
            });
        </script>
    </body>
</html>
