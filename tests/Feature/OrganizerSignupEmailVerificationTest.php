<?php

use App\Models\User;
use App\Services\Mail\EmailSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Cache::flush();
});

describe('Organizer Signup Email Verification', function (): void {
    test('organizer signup rejects submission without a verified email code', function (): void {
        $response = $this->postJson('/api/v1/organizer-signup', [
            'name' => 'Alex Organizer',
            'email' => 'alex.organizer@example.com',
            'phone' => '09171234567',
            'password' => 'Password123',
            'password_confirmation' => 'Password123',
            'community_name' => 'Cebu Dinkers',
            'community_type' => 'club',
            'accept_terms' => true,
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['verification_id']);

        $this->assertDatabaseMissing('users', ['email' => 'alex.organizer@example.com']);
    });

    test('organizer can request a 6-digit code, verify it, and submit the application', function (): void {
        $capturedCode = null;

        $mockMail = Mockery::mock(EmailSettingsService::class);
        $mockMail->shouldReceive('trySend')
            ->twice()
            ->andReturnUsing(function (string $to, string $subject, array $lines) use (&$capturedCode): bool {
                foreach ($lines as $line) {
                    if (preg_match('/(\d{6})/', $line, $matches) === 1) {
                        $capturedCode = $matches[1];
                    }
                }

                return true;
            });

        $this->app->instance(EmailSettingsService::class, $mockMail);

        // 1. Request verification code
        $codeResponse = $this->postJson('/api/v1/organizer-signup/code', [
            'name' => 'Alex Organizer',
            'email' => 'alex.organizer@example.com',
        ]);

        $codeResponse->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.email', 'alex.organizer@example.com')
            ->assertJsonStructure(['data' => ['verification_id', 'email', 'expires_at', 'resend_after']]);

        $verificationId = (string) $codeResponse->json('data.verification_id');
        expect($capturedCode)->toMatch('/^\d{6}$/');

        // 2. Immediate resend is blocked by 60s cooldown
        $this->postJson('/api/v1/organizer-signup/code', [
            'name' => 'Alex Organizer',
            'email' => 'alex.organizer@example.com',
        ])->assertStatus(429);

        // 3. Wrong code fails
        $this->postJson('/api/v1/organizer-signup/verify', [
            'verification_id' => $verificationId,
            'code' => $capturedCode === '000000' ? '111111' : '000000',
        ])->assertStatus(422)->assertJsonValidationErrors(['code']);

        // 4. Correct code verifies email
        $this->postJson('/api/v1/organizer-signup/verify', [
            'verification_id' => $verificationId,
            'code' => $capturedCode,
        ])->assertOk()->assertJsonPath('data.verified', true);

        // 5. Submit organizer application with verified verification_id
        $submitResponse = $this->postJson('/api/v1/organizer-signup', [
            'name' => 'Alex Organizer',
            'email' => 'alex.organizer@example.com',
            'phone' => '09171234567',
            'password' => 'Password123',
            'password_confirmation' => 'Password123',
            'community_name' => 'Cebu Dinkers',
            'community_type' => 'club',
            'accept_terms' => true,
            'verification_id' => $verificationId,
        ]);

        $submitResponse->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'pending_review');

        $user = User::query()->where('email', 'alex.organizer@example.com')->firstOrFail();
        expect($user->email_verified_at)->not->toBeNull()
            ->and($user->organizer_status)->toBe('pending')
            ->and($user->account_status)->toBe('pending');
    });
});
