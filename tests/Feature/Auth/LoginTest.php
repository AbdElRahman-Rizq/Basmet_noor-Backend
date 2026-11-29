<?php

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function b51LoginPayload(User $user, string $password = 'password'): array
{
    return ['email' => $user->email, 'password' => $password];
}

it('logs in with valid credentials and returns a token that authenticates', function () {
    $user = fixtureUser(fixtureRole('SUPER_ADMIN', 100), [
        'email' => 'staff.login@example.test',
    ]);

    $response = $this->postJson('/api/v1/login', b51LoginPayload($user));

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('message', 'Logged in successfully')
        ->assertJsonPath('meta', null);

    $token = $response->json('data.token');

    expect($token)->toBeString()->not->toBeEmpty();

    $this->withToken($token)
        ->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.id', $user->id);
});

it('rejects a wrong password with the generic 401 envelope', function () {
    $user = fixtureUser(fixtureRole('SPECIALIST', 40));

    $this->postJson('/api/v1/login', b51LoginPayload($user, 'wrong-password'))
        ->assertUnauthorized()
        ->assertExactJson([
            'success' => false,
            'message' => 'The provided credentials are invalid.',
            'error' => [
                'code' => 'INVALID_CREDENTIALS',
                'details' => [],
            ],
        ]);
});

it('returns an identical 401 body for an unknown email', function () {
    $user = fixtureUser(fixtureRole('SPECIALIST', 40));

    $wrongPassword = $this->postJson('/api/v1/login', b51LoginPayload($user, 'wrong-password'));
    $unknownEmail = $this->postJson('/api/v1/login', [
        'email' => 'nobody@example.test',
        'password' => 'whatever-password',
    ]);

    $unknownEmail->assertUnauthorized();
    $wrongPassword->assertUnauthorized();

    expect($unknownEmail->json())->toBe($wrongPassword->json())
        ->and($unknownEmail->json('error.code'))->toBe('INVALID_CREDENTIALS');
});

it('returns the same generic 401 for an inactive account', function () {
    $user = fixtureUser(fixtureRole('SPECIALIST', 40), ['is_active' => false]);

    $this->postJson('/api/v1/login', b51LoginPayload($user))
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'INVALID_CREDENTIALS')
        ->assertJsonPath('message', 'The provided credentials are invalid.');
});

it('rejects missing or invalid fields with 422 VALIDATION_ERROR', function (array $payload) {
    $this->postJson('/api/v1/login', $payload)
        ->assertUnprocessable()
        ->assertJsonPath('success', false)
        ->assertJsonPath('error.code', 'VALIDATION_ERROR');
})->with([
    'missing password' => [['email' => 'staff@example.test']],
    'missing email' => [['password' => 'password']],
    'invalid email' => [['email' => 'not-an-email', 'password' => 'password']],
]);

it('throttles the sixth rapid login attempt with 429 TOO_MANY_ATTEMPTS', function () {
    $payload = ['email' => 'throttle@example.test', 'password' => 'password'];

    for ($i = 0; $i < 5; $i++) {
        $this->postJson('/api/v1/login', $payload)->assertUnauthorized();
    }

    $this->postJson('/api/v1/login', $payload)
        ->assertStatus(429)
        ->assertExactJson([
            'success' => false,
            'message' => 'Too many login attempts. Please try again later.',
            'error' => [
                'code' => 'TOO_MANY_ATTEMPTS',
                'details' => [],
            ],
        ]);
});

it('enables the provisional login by default in testing', function () {
    expect(config('features.provisional_login_enabled'))->toBeTrue();
});

it('returns the standard 404 envelope when the provisional login is disabled', function () {
    $user = fixtureUser(fixtureRole(Role::SUPER_ADMIN, 100), [
        'email' => 'disabled.login@example.test',
    ]);

    config(['features.provisional_login_enabled' => false]);

    $this->postJson('/api/v1/login', b51LoginPayload($user))
        ->assertNotFound()
        ->assertExactJson([
            'success' => false,
            'message' => 'Resource not found.',
            'error' => [
                'code' => 'NOT_FOUND',
                'details' => [],
            ],
        ]);

    config(['features.provisional_login_enabled' => true]);

    $this->postJson('/api/v1/login', b51LoginPayload($user))
        ->assertOk()
        ->assertJsonPath('success', true);
});

it('rejects a valid non-super-admin login with the same 401 as a wrong password', function () {
    $user = fixtureUser(fixtureRole(Role::CO_ADMIN, 80), [
        'email' => 'coadmin.login@example.test',
    ]);

    $wrongPassword = $this->postJson('/api/v1/login', b51LoginPayload($user, 'wrong-password'))
        ->assertUnauthorized();

    $validPassword = $this->postJson('/api/v1/login', b51LoginPayload($user))
        ->assertUnauthorized();

    expect($validPassword->json())->toBe($wrongPassword->json())
        ->and($validPassword->json('error.code'))->toBe('INVALID_CREDENTIALS')
        ->and($validPassword->json('data'))->toBeNull();
});

it('rejects every non-super-admin role with the generic 401', function (string $roleName, int $level) {
    $user = fixtureUser(fixtureRole($roleName, $level), [
        'name' => 'B5 '.$roleName,
        'email' => 'b5.'.strtolower($roleName).'@example.test',
    ]);

    $this->postJson('/api/v1/login', b51LoginPayload($user))
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'INVALID_CREDENTIALS')
        ->assertJsonPath('message', 'The provided credentials are invalid.');
})->with([
    'CO_ADMIN' => [Role::CO_ADMIN, 80],
    'SPECIALIST' => [Role::SPECIALIST, 40],
    'RECEPTION' => ['RECEPTION', 10],
    'PARENT' => ['PARENT', 20],
]);
