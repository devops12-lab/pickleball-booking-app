<?php

use App\Models\OpenPlaySession;
use App\Models\User;
use App\Services\OpenPlay\SessionManager;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    config(['app.debug' => false]);
});

$databaseError = fn (): QueryException => new QueryException(
    'sqlite',
    'update "open_play_sessions" set "status" = ?',
    ['in_progress'],
    new PDOException('SQLSTATE[HY000]: General error: no such column'),
);

test('an unexpected failure never describes what broke', function () use ($databaseError): void {
    Route::get('/api/test-broken', fn () => throw $databaseError());

    $response = $this->getJson('/api/test-broken')->assertInternalServerError();

    expect($response->json('message'))->toStartWith('Something went wrong on our side.')
        ->and($response->getContent())->not->toContain('SQLSTATE')->not->toContain('open_play_sessions');
});

test('a database error while running a session is not shown to the host', function () use ($databaseError): void {
    $host = User::factory()->create(['account_status' => 'active']);
    $session = OpenPlaySession::factory()->create(['organizer_id' => $host->id, 'status' => 'in_progress']);

    $this->mock(SessionManager::class)->shouldReceive('pause')->andThrow($databaseError());

    $response = $this->actingAs($host, 'sanctum')->postJson("/api/v1/open-play/{$session->id}/pause");

    expect($response->status())->toBe(500)
        ->and($response->getContent())->not->toContain('SQLSTATE')->not->toContain('open_play_sessions');
});

test('a step that is no longer possible says why', function (): void {
    $host = User::factory()->create(['account_status' => 'active']);
    $session = OpenPlaySession::factory()->create(['organizer_id' => $host->id, 'status' => 'completed']);

    $response = $this->actingAs($host, 'sanctum')->postJson("/api/v1/open-play/{$session->id}/pause");

    expect($response->json('message'))->toBe('This session has already ended.');
});

test('a missing record is named without its class or number', function (): void {
    $user = User::factory()->create(['account_status' => 'active']);

    $this->actingAs($user, 'sanctum')->getJson('/api/v1/open-play/999999')
        ->assertNotFound()
        ->assertJsonPath('message', "We couldn't find that session. The link may be old, or it was removed.");
});

test('a wrong address does not repeat the address', function (): void {
    $this->getJson('/api/v1/no-such-place')
        ->assertNotFound()
        ->assertJsonPath('message', "We couldn't find that. It may have been moved or removed.");
});

test('a custom message for a refused action is kept, and the framework default is not', function (?string $message, string $shown): void {
    Route::get('/api/test-refused', fn () => throw new AuthorizationException($message));

    $this->getJson('/api/test-refused')->assertForbidden()->assertJsonPath('message', $shown);
})->with([
    'ours' => ['Only the host can end this session.', 'Only the host can end this session.'],
    'default' => [null, "You don't have permission to do this. Ask the owner or organizer if you think you should."],
]);

test('an area for another role does not name the role', function (): void {
    $user = User::factory()->create(['account_status' => 'active']);

    $response = $this->actingAs($user, 'sanctum')->getJson('/api/v1/sysadmin/error-logs');

    expect($response->status())->toBe(403)
        ->and($response->json('message'))->toBe("Your account doesn't have access to this area.");
});

test('validation says what to do and keeps the other default messages', function (): void {
    $errors = Validator::make(['court' => 5, 'name' => ''], ['court' => 'in:1,2', 'name' => 'required'])->errors();

    expect($errors->first('court'))->toBe('Choose one of the listed options for court.')
        ->and($errors->first('name'))->toBe('The name field is required.');
});
