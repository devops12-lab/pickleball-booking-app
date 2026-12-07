<?php

use App\Http\Requests\CourtFront\UploadCourtFrontImageRequest;
use App\Http\Requests\Courts\AddCourtImageRequest;
use App\Http\Requests\Courts\StoreCourtRequest;
use App\Http\Requests\PaymentMethods\StorePlatformPaymentMethodRequest;
use App\Http\Requests\PaymentMethods\StoreTenantPaymentMethodRequest;
use App\Http\Requests\PaymentMethods\UpdatePlatformPaymentMethodRequest;
use App\Http\Requests\PaymentMethods\UpdateTenantPaymentMethodRequest;
use App\Http\Requests\Uploads\UploadAvatarRequest;
use App\Http\Requests\Uploads\UploadPaymentProofRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

uses(RefreshDatabase::class);

describe('Image Upload Size Limits (avatar and logo 5 MB, everything else 10 MB)', function (): void {
    test('avatar, payment proof, and QR code uploads enforce a 5 MB maximum', function (): void {
        expect((new UploadAvatarRequest)->rules()['avatar'])->toContain('max:5120')
            ->and((new UploadPaymentProofRequest)->rules()['proof'])->toContain('max:5120')
            ->and((new StorePlatformPaymentMethodRequest)->rules()['qr_image'])->toContain('max:5120')
            ->and((new UpdatePlatformPaymentMethodRequest)->rules()['qr_image'])->toContain('max:5120')
            ->and((new StoreTenantPaymentMethodRequest)->rules()['qr_image'])->toContain('max:5120')
            ->and((new UpdateTenantPaymentMethodRequest)->rules()['qr_image'])->toContain('max:5120');

        $rules = ['avatar' => (new UploadAvatarRequest)->rules()['avatar']];

        $validAvatar = UploadedFile::fake()->image('avatar.jpg')->size(5120);
        $oversizedAvatar = UploadedFile::fake()->image('avatar-large.jpg')->size(5121);

        expect(Validator::make(['avatar' => $validAvatar], $rules)->passes())->toBeTrue()
            ->and(Validator::make(['avatar' => $oversizedAvatar], $rules)->fails())->toBeTrue();
    });

    test('court image uploads enforce a 10 MB maximum', function (): void {
        expect((new AddCourtImageRequest)->rules()['images.*'])->toContain('max:10240')
            ->and((new StoreCourtRequest)->rules()['images.*'])->toContain('max:10240');

        $rules = ['images.*' => (new AddCourtImageRequest)->rules()['images.*']];

        $validPhoto = UploadedFile::fake()->image('court.jpg')->size(10240);
        $oversizedPhoto = UploadedFile::fake()->image('court-huge.jpg')->size(10241);

        expect(Validator::make(['images' => [$validPhoto]], $rules)->passes())->toBeTrue()
            ->and(Validator::make(['images' => [$oversizedPhoto]], $rules)->fails())->toBeTrue();
    });

    test('court front logo enforces 5 MB while cover enforces 10 MB', function (): void {
        $logoRequest = UploadCourtFrontImageRequest::create('/api/v1/owners/court-front/logo', 'POST');
        $logoRoute = (new Route(['POST'], '/api/v1/owners/court-front/logo', []))->name('owners.court_front.logo');
        $logoRequest->setRouteResolver(fn (): Route => $logoRoute);

        $coverRequest = UploadCourtFrontImageRequest::create('/api/v1/owners/court-front/cover', 'POST');
        $coverRoute = (new Route(['POST'], '/api/v1/owners/court-front/cover', []))->name('owners.court_front.cover');
        $coverRequest->setRouteResolver(fn (): Route => $coverRoute);

        expect($logoRequest->rules()['image'])->toContain('max:5120')
            ->and($coverRequest->rules()['image'])->toContain('max:10240');
    });

    test('POST /api/v1/communities/media uploads logos up to 5 MB and covers up to 10 MB', function (): void {
        Storage::fake('public');
        config(['filesystems.upload_disk' => 'public']);

        $organizer = User::factory()->create([
            'account_status' => 'active',
            'organizer_status' => 'approved',
        ]);

        // Logo within 5 MB using `image` field succeeds
        $logoResponse = $this->actingAs($organizer)->post('/api/v1/communities/media', [
            'kind' => 'logo',
            'image' => UploadedFile::fake()->image('club-logo.png', 400, 400)->size(5120),
        ]);

        $logoResponse->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['data' => ['url', 'path']]);
        Storage::disk('public')->assertExists($logoResponse->json('data.path'));

        // Logo over 5 MB fails with 422
        $this->actingAs($organizer)->post('/api/v1/communities/media', [
            'kind' => 'logo',
            'image' => UploadedFile::fake()->image('club-logo-big.png')->size(5121),
        ])->assertStatus(422)->assertJsonValidationErrors(['image']);

        // Cover up to 10 MB using `file` field succeeds
        $coverResponse = $this->actingAs($organizer)->post('/api/v1/communities/media', [
            'kind' => 'cover',
            'file' => UploadedFile::fake()->image('club-cover.jpg', 1200, 600)->size(10240),
        ]);

        $coverResponse->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['data' => ['url', 'path']]);
        Storage::disk('public')->assertExists($coverResponse->json('data.path'));

        // Cover over 10 MB fails with 422
        $this->actingAs($organizer)->post('/api/v1/communities/media', [
            'kind' => 'cover',
            'file' => UploadedFile::fake()->image('club-cover-huge.jpg')->size(10241),
        ])->assertStatus(422)->assertJsonValidationErrors(['file']);
    });
});
