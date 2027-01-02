<?php

use App\Models\LegalAcceptance;
use App\Models\LegalDocument;
use App\Models\User;
use App\Services\Legal\HtmlSanitizer;
use App\Services\Legal\LegalService;
use Database\Seeders\LegalDocumentsSeeder;
use Database\Seeders\PlatformAdminSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
});

function platformAdmin(): User
{
    test()->seed(PlatformAdminSeeder::class);

    return User::where('email', 'like', '%@courtflex.test')
        ->whereHas('tenantUsers.tenant', fn ($q) => $q->where('slug', 'platform-admin'))
        ->firstOrFail();
}

test('the sanitizer strips scripts, event handlers and javascript links', function (): void {
    $clean = (new HtmlSanitizer)->clean(
        '<p onclick="steal()">Safe <strong>text</strong>.</p><script>alert(1)</script>'
        .'<a href="javascript:evil()" onmouseover="x()">link</a>'
        .'<style>body{}</style><iframe src="https://evil"></iframe><p>After.</p>',
    );

    expect($clean)->toContain('<p>Safe <strong>text</strong>.</p>')
        ->and($clean)->toContain('<p>After.</p>')
        ->and($clean)->not->toContain('script')
        ->not->toContain('onclick')
        ->not->toContain('javascript:')
        ->not->toContain('iframe')
        ->not->toContain('style');
});

test('visitors can read the published privacy policy and terms without an account', function (): void {
    $this->seed(LegalDocumentsSeeder::class);

    $policy = $this->getJson('/api/v1/public/legal/privacy_policy');
    $terms = $this->getJson('/api/v1/public/legal/terms_and_conditions');

    $policy->assertOk()
        ->assertJsonPath('data.type', 'privacy_policy')
        ->assertJsonPath('data.version', 1);
    $terms->assertOk()
        ->assertJsonPath('data.type', 'terms_and_conditions');

    // The draft banner is content, but admin metadata never leaks.
    expect($policy->json('data.content'))->toContain('Data Privacy Act')
        ->and($policy->json('data'))->not->toHaveKey('created_by');
});

test('unpublished and unknown documents return 404 publicly', function (): void {
    LegalDocument::create([
        'type' => 'privacy_policy', 'version' => 1, 'title' => 'Draft',
        'content' => '<p>Hidden draft text that must never be public.</p>', 'status' => 'draft',
    ]);

    $this->getJson('/api/v1/public/legal/privacy_policy')->assertNotFound();
    $this->getJson('/api/v1/public/legal/nothing')->assertNotFound();
});

test('registering records which policy versions the player accepted', function (): void {
    $this->seed(LegalDocumentsSeeder::class);

    $this->withHeaders([
        'Origin' => 'http://localhost:5174',
        'Referer' => 'http://localhost:5174/',
    ])->postJson('/api/v1/auth/register', [
        'name' => 'Acceptance Tester',
        'email' => 'legal-accept@example.test',
        'gender' => 'female',
        'phone' => '',
        'password' => 'Password123!',
        'password_confirmation' => 'Password123!',
        'accept_terms' => true,
    ])->assertCreated();

    $user = User::where('email', 'legal-accept@example.test')->firstOrFail();

    $types = LegalAcceptance::query()
        ->where('user_id', $user->id)
        ->with('document')
        ->get()
        ->map(fn ($a) => $a->document->type.':v'.$a->document->version.':'.$a->context)
        ->sort()
        ->values()
        ->all();

    expect($types)->toBe([
        'privacy_policy:v1:registration',
        'terms_and_conditions:v1:registration',
    ]);
});

test('registration without published documents does not fail and records nothing', function (): void {
    $this->withHeaders([
        'Origin' => 'http://localhost:5174',
        'Referer' => 'http://localhost:5174/',
    ])->postJson('/api/v1/auth/register', [
        'name' => 'No Docs Tester',
        'email' => 'no-docs@example.test',
        'gender' => 'male',
        'phone' => '',
        'password' => 'Password123!',
        'password_confirmation' => 'Password123!',
        'accept_terms' => true,
    ])->assertCreated();

    $user = User::where('email', 'no-docs@example.test')->firstOrFail();

    expect(LegalAcceptance::where('user_id', $user->id)->count())->toBe(0);
});

test('retrying registration acceptance never duplicates rows', function (): void {
    $this->seed(LegalDocumentsSeeder::class);
    $user = User::factory()->create(['account_status' => 'active']);
    $service = app(LegalService::class);

    $service->recordAcceptance($user, 'registration');
    $service->recordAcceptance($user, 'registration');

    expect(LegalAcceptance::where('user_id', $user->id)->count())->toBe(2);
});

test('only platform admins manage legal documents', function (): void {
    $this->getJson('/api/v1/admin/legal')->assertUnauthorized();

    $player = User::factory()->create(['account_status' => 'active']);
    $this->actingAs($player)->getJson('/api/v1/admin/legal')->assertForbidden();
});

test('platform admins draft, publish and cannot edit published versions', function (): void {
    $admin = platformAdmin();

    // Draft v1.
    $created = $this->actingAs($admin)->postJson('/api/v1/admin/legal', [
        'type' => 'privacy_policy',
        'title' => 'Privacy Policy',
        'content' => '<p>Our privacy commitments for every CourtFlex player, under the Data Privacy Act of 2012.</p><script>bad()</script>',
    ]);

    $created->assertCreated()
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.version', 1);

    $draftId = $created->json('data.id');

    // The script was stripped before storage.
    $stored = LegalDocument::find($draftId);
    expect($stored->content)->toContain('Data Privacy Act')
        ->not->toContain('script');

    // It is not public yet.
    $this->getJson('/api/v1/public/legal/privacy_policy')->assertNotFound();

    // Drafts stay editable.
    $this->actingAs($admin)
        ->patchJson("/api/v1/admin/legal/{$draftId}", [
            'title' => 'Privacy Policy',
            'content' => '<p>Updated draft body with far more detail for every reader.</p>',
        ])->assertOk();

    // Publish with an effective date.
    $published = $this->actingAs($admin)
        ->postJson("/api/v1/admin/legal/{$draftId}/publish", ['effective_at' => '2027-01-01']);

    $published->assertOk()
        ->assertJsonPath('data.status', 'published')
        ->assertJsonPath('data.effective_at', '2027-01-01');

    // Now public, and immutable.
    $this->getJson('/api/v1/public/legal/privacy_policy')
        ->assertOk()
        ->assertJsonPath('data.version', 1);

    $this->actingAs($admin)
        ->patchJson("/api/v1/admin/legal/{$draftId}", [
            'title' => 'Rewriting history',
            'content' => '<p>Rewrite.</p>',
        ])->assertStatus(409);

    // The next draft of the same type is version 2.
    $v2 = $this->actingAs($admin)->postJson('/api/v1/admin/legal', [
        'type' => 'privacy_policy',
        'title' => 'Privacy Policy v2',
        'content' => '<p>Second version of the policy, with a much longer body of text.</p>',
    ]);

    $v2->assertCreated()->assertJsonPath('data.version', 2);
});

test('acceptance history is visible to platform admins per version', function (): void {
    $this->seed(LegalDocumentsSeeder::class);
    $admin = platformAdmin();

    $user = User::factory()->create(['account_status' => 'active']);
    app(LegalService::class)->recordAcceptance($user, 'registration');

    $document = LegalDocument::where('type', 'privacy_policy')->where('status', 'published')->firstOrFail();
    $id = (string) $document->id;

    $response = $this->actingAs($admin)->getJson("/api/v1/admin/legal/{$id}/acceptances");

    $response->assertOk();

    $rows = collect($response->json('data'));

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['user']['id'])->toBe((string) $user->id)
        ->and($rows[0]['context'])->toBe('registration');
});

test('an unknown document type is refused with the field to fix', function (): void {
    $admin = platformAdmin();

    $this->actingAs($admin)->getJson('/api/v1/admin/legal?type=nope')
        ->assertUnprocessable()->assertJsonPath('errors.type.0', 'Choose a document type.');

    $this->actingAs($admin)->postJson('/api/v1/admin/legal', [
        'title' => 'Privacy Policy',
        'content' => '<p>A long enough body of text for a real policy draft.</p>',
    ])->assertUnprocessable()->assertJsonStructure(['errors' => ['type']]);

    expect(LegalDocument::query()->count())->toBe(0);
});

test('publishing with a badly written date keeps the document a draft', function (): void {
    $admin = platformAdmin();
    $draftId = $this->actingAs($admin)->postJson('/api/v1/admin/legal', [
        'type' => 'privacy_policy',
        'title' => 'Privacy Policy',
        'content' => '<p>A long enough body of text for a real policy draft.</p>',
    ])->assertCreated()->json('data.id');

    $this->actingAs($admin)->postJson("/api/v1/admin/legal/{$draftId}/publish", ['effective_at' => '01/02/2027'])
        ->assertUnprocessable()->assertJsonPath('errors.effective_at.0', 'Use YYYY-MM-DD.');

    expect(LegalDocument::query()->find($draftId)->status)->toBe('draft');
});
