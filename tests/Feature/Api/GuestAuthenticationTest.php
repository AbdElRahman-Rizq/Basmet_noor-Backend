<?php

use App\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * API guests must always receive the standard 401 envelope.
 *
 * Laravel's `Authenticate` middleware builds a redirect to the named `login`
 * route for requests that do not expect JSON. This API has no such route, so
 * an unauthenticated request without `Accept: application/json` used to blow
 * up with "Route [login] not defined" (500) instead of 401. The bootstrap
 * guard keeps the API stateless while leaving web redirects untouched.
 */
it('returns the 401 envelope for an api guest without an accept header', function () {
    $this->get('/api/v1/me')
        ->assertUnauthorized()
        ->assertHeader('Content-Type', 'application/json')
        ->assertExactJson([
            'success' => false,
            'message' => 'Authentication required.',
            'error' => [
                'code' => 'UNAUTHENTICATED',
                'details' => [],
            ],
        ]);
});

it('returns the same 401 envelope for an api guest that accepts json', function () {
    $this->getJson('/api/v1/me')
        ->assertUnauthorized()
        ->assertExactJson([
            'success' => false,
            'message' => 'Authentication required.',
            'error' => [
                'code' => 'UNAUTHENTICATED',
                'details' => [],
            ],
        ]);
});

it('never redirects an api guest to a login route', function () {
    $response = $this->get('/api/v1/me');

    expect($response->isRedirect())->toBeFalse()
        ->and($response->status())->not->toBe(500);
});

it('keeps the public login route usable without an accept header', function () {
    $user = fixtureUser(fixtureRole(Role::SUPER_ADMIN, 100), [
        'email' => 'no-accept.login@example.test',
    ]);

    // Missing fields: normal 422 envelope, not a redirect.
    $this->post('/api/v1/login', ['email' => 'no-accept.login@example.test'])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'VALIDATION_ERROR');

    // Wrong password: normal generic 401 envelope.
    $this->post('/api/v1/login', ['email' => $user->email, 'password' => 'wrong-password'])
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'INVALID_CREDENTIALS');

    // Correct credentials still log in (the route stays public).
    $this->post('/api/v1/login', ['email' => $user->email, 'password' => 'password'])
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonStructure(['data' => ['token']]);
});

it('throttles login attempts that do not send an accept header', function () {
    $payload = ['email' => 'no-accept.throttle@example.test', 'password' => 'password'];

    for ($i = 0; $i < 5; $i++) {
        $this->post('/api/v1/login', $payload)->assertUnauthorized();
    }

    $this->post('/api/v1/login', $payload)
        ->assertStatus(429)
        ->assertJsonPath('error.code', 'TOO_MANY_ATTEMPTS');
});
