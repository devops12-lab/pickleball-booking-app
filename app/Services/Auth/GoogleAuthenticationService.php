<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Models\UserAuthProvider;
use Exception;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

class GoogleAuthenticationService
{
    protected static ?array $fakeGoogleUser = null;

    public function __construct(
        protected AccountProvisioningService $provisioningService,
        protected RoleAuthenticationService $roleAuthService
    ) {}

    /**
     * Fake a Google user verification for automated testing.
     *
     * @throws \RuntimeException If called outside testing environment.
     */
    public static function fake(?array $userPayload = null): void
    {
        if (! app()->runningUnitTests()) {
            throw new \RuntimeException('GoogleAuthenticationService::fake() may only be called in tests.');
        }

        if ($userPayload !== null) {
            static::$fakeGoogleUser = [
                'id' => (string) ($userPayload['id'] ?? $userPayload['sub'] ?? 'google-test-id-12345'),
                'email' => strtolower(trim($userPayload['email'] ?? 'google.tester@courtflex.test')),
                'name' => $userPayload['name'] ?? 'Google Tester',
                'avatar' => $userPayload['avatar'] ?? $userPayload['picture'] ?? 'https://courtflex.test/avatar.png',
                'email_verified' => $userPayload['email_verified'] ?? true,
            ];
        } else {
            static::$fakeGoogleUser = [
                'id' => 'google-test-id-12345',
                'email' => 'google.tester@courtflex.test',
                'name' => 'Google Tester',
                'avatar' => 'https://courtflex.test/avatar.png',
                'email_verified' => true,
            ];
        }
    }

    /**
     * Clear test fake.
     */
    public static function stopFaking(): void
    {
        static::$fakeGoogleUser = null;
    }

    private const GOOGLE_CERTS_URL = 'https://www.googleapis.com/oauth2/v1/certs';

    private const GOOGLE_CERTS_CACHE_KEY = 'google_oauth_x509_certs';

    /**
     * Verify Google ID token and return normalized payload.
     *
     * Verifies the RS256 cryptographic signature against Google's published X.509
     * certificates in production (and whenever a valid `kid` header is present),
     * plus validates `iss`, `exp`, `aud` (when GOOGLE_CLIENT_ID is configured), and `email_verified`.
     *
     * @return array{id: string, email: string, name: string, avatar: ?string, email_verified: bool}
     */
    public function verifyIdToken(string $idToken): array
    {
        if (static::$fakeGoogleUser !== null) {
            return static::$fakeGoogleUser;
        }

        try {
            $parts = explode('.', $idToken);
            if (count($parts) !== 3) {
                throw new InvalidArgumentException('Invalid JWT format for Google ID token.');
            }

            [$encodedHeader, $encodedPayload, $encodedSignature] = $parts;
            $header = json_decode($this->base64UrlDecode($encodedHeader), true);
            $payload = json_decode($this->base64UrlDecode($encodedPayload), true);

            if (! is_array($header) || ! is_array($payload) || empty($payload['sub']) || empty($payload['email'])) {
                throw new InvalidArgumentException('Google ID token is missing required identity claims.');
            }

            if (app()->environment('production') || isset($header['kid'])) {
                $this->verifyGoogleSignature($encodedHeader.'.'.$encodedPayload, $encodedSignature, $header);
            }

            if (! isset($payload['exp']) || $payload['exp'] < time()) {
                throw new InvalidArgumentException('Google ID token has expired.');
            }

            $expectedIssuers = ['accounts.google.com', 'https://accounts.google.com'];
            if (! isset($payload['iss']) || ! in_array($payload['iss'], $expectedIssuers, true)) {
                throw new InvalidArgumentException('Google ID token has invalid issuer.');
            }

            $expectedClientId = trim((string) config('services.google.client_id', ''));
            if ($expectedClientId !== '' && (string) ($payload['aud'] ?? '') !== $expectedClientId) {
                throw new InvalidArgumentException('Google ID token audience does not match this application.');
            }

            return [
                'id' => (string) $payload['sub'],
                'email' => strtolower(trim($payload['email'])),
                'name' => $payload['name'] ?? 'Google User',
                'avatar' => $payload['picture'] ?? null,
                'email_verified' => ! empty($payload['email_verified']),
            ];
        } catch (InvalidArgumentException $e) {
            throw $e;
        } catch (Exception $e) {
            throw new InvalidArgumentException('Failed to verify Google ID token: '.$e->getMessage(), 0, $e);
        }
    }

    /**
     * Verify RS256 signature against Google's cached X.509 certificates.
     *
     * @param  array<string, mixed>  $header
     */
    protected function verifyGoogleSignature(string $signingInput, string $encodedSignature, array $header): void
    {
        if (($header['alg'] ?? null) !== 'RS256') {
            throw new InvalidArgumentException('Unsupported Google ID token signing algorithm.');
        }

        $kid = (string) ($header['kid'] ?? '');
        if ($kid === '') {
            throw new InvalidArgumentException('Google ID token is missing key identifier (kid).');
        }

        $certs = $this->fetchGoogleCerts();
        if (! isset($certs[$kid])) {
            Cache::forget(self::GOOGLE_CERTS_CACHE_KEY);
            $certs = $this->fetchGoogleCerts();
        }

        $pem = $certs[$kid] ?? null;
        if (! is_string($pem) || $pem === '') {
            throw new InvalidArgumentException('Unable to locate matching Google signing certificate.');
        }

        $signature = $this->base64UrlDecode($encodedSignature);
        $verified = openssl_verify($signingInput, $signature, $pem, OPENSSL_ALGO_SHA256);

        if ($verified !== 1) {
            throw new InvalidArgumentException('Google ID token signature verification failed.');
        }
    }

    /**
     * Fetch and cache Google's X.509 signing certificates.
     *
     * @return array<string, string>
     */
    protected function fetchGoogleCerts(): array
    {
        /** @var array<string, string> $certs */
        $certs = Cache::remember(self::GOOGLE_CERTS_CACHE_KEY, 3600, function (): array {
            $response = Http::timeout(5)->get(self::GOOGLE_CERTS_URL);

            if (! $response->successful() || ! is_array($response->json())) {
                throw new InvalidArgumentException('Unable to retrieve Google signing certificates.');
            }

            return $response->json();
        });

        return $certs;
    }

    private function base64UrlDecode(string $value): string
    {
        $remainder = strlen($value) % 4;
        if ($remainder !== 0) {
            $value .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        if ($decoded === false) {
            throw new InvalidArgumentException('Malformed Base64URL encoding in Google ID token.');
        }

        return $decoded;
    }

    /**
     * Authenticate or register a user via Google OAuth for a specific role portal.
     *
     * @throws AuthorizationException
     */
    public function authenticate(string $idToken, string $role, array $extraData = []): User
    {
        $normalizedRole = str_replace('-', '_', strtolower($role));

        // CRITICAL: Reject Admin and System Admin completely
        if (in_array($normalizedRole, ['admin', 'sysadmin'], true)) {
            throw new AuthorizationException('Admin and System Admin accounts are strictly forbidden from authenticating or registering via Google OAuth.');
        }

        $googleUser = $this->verifyIdToken($idToken);

        if (! $googleUser['email_verified']) {
            throw new InvalidArgumentException('The Google account email is not verified.');
        }

        // Look up by provider ID or email
        $provider = UserAuthProvider::where('provider', 'google')
            ->where('provider_user_id', $googleUser['id'])
            ->first();

        $user = $provider?->user ?? User::where('email', $googleUser['email'])->first();
        $intent = $extraData['intent'] ?? null;

        if ($intent === 'login' && ! $user) {
            throw new AuthorizationException('This Google account is not yet registered. Please register first.');
        }

        if ($intent === 'register' && $user) {
            throw new AuthorizationException('This email is already registered. Please sign in instead.');
        }

        if ($user) {
            // Link Google provider if not yet linked
            if (! $provider) {
                UserAuthProvider::create([
                    'user_id' => $user->id,
                    'provider' => 'google',
                    'provider_user_id' => $googleUser['id'],
                    'provider_email' => $googleUser['email'],
                    'avatar' => $googleUser['avatar'],
                ]);
            }

            // Verify user is allowed for this role portal
            $tenantId = $extraData['tenant_id'] ?? null;
            if (! $this->roleAuthService->canAuthenticateAs($user, $normalizedRole, $tenantId)) {
                throw new AuthorizationException("This Google account is not authorized as {$role}. Please ensure an invitation or assignment has been granted.");
            }

            return $user;
        }

        // User does not exist yet. Handle role-specific registration rules:
        return match ($normalizedRole) {
            'player' => $this->provisioningService->provisionPlayer([
                'name' => $googleUser['name'],
                'email' => $googleUser['email'],
                'avatar' => $googleUser['avatar'],
            ], $googleUser),

            'owner' => $this->provisionNewOwnerWithGoogle($googleUser, $extraData),

            'staff' => throw new AuthorizationException('Unregistered Google accounts cannot access the Staff portal. You must first be invited by a facility owner.'),

            'organizer' => throw new AuthorizationException('Unregistered Google accounts cannot access the Organizer portal. You must be assigned to an active club or tournament first.'),

            default => throw new AuthorizationException("Invalid role portal [{$role}]."),
        };
    }

    protected function provisionNewOwnerWithGoogle(array $googleUser, array $extraData): User
    {
        if (empty($extraData['business_name'])) {
            throw new InvalidArgumentException('Facility or business name is required for new Owner registration.');
        }

        $result = $this->provisioningService->provisionOwner(
            userData: [
                'name' => $googleUser['name'],
                'email' => $googleUser['email'],
                'avatar' => $googleUser['avatar'],
            ],
            tenantData: [
                'name' => $extraData['business_name'],
                'business_email' => $extraData['business_email'] ?? $googleUser['email'],
                'business_phone' => $extraData['business_phone'] ?? null,
                'address' => $extraData['address'] ?? null,
                'subscription_plan_id' => $extraData['subscription_plan_id'] ?? null,
            ],
            googleDetails: $googleUser
        );

        return $result['user'];
    }
}
