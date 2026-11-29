<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\Api\V1\LoginRequest;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

final class LoginController
{
    /**
     * PROVISIONAL pending P-32 — see docs/PENDING_REQUIREMENTS.md.
     * The staff identifier may change (email/mobile/both) once the client
     * resolves the decision; this endpoint is a dev-unblock measure only.
     */
    public function __invoke(LoginRequest $request): JsonResponse
    {
        $email = $request->string('email')->toString();
        $password = $request->string('password')->toString();

        $user = User::where('email', $email)->first();

        // Always run the hash comparison so unknown/inactive accounts do not
        // leak their existence through response timing.
        $credentialsMatch = Hash::check($password, $user?->password ?? self::dummyHash());

        if ($user === null || ! $user->is_active || ! $credentialsMatch) {
            // One generic failure for unknown email, wrong password and
            // inactive accounts: account existence/state never leaks.
            return self::invalidCredentials();
        }

        // Only the super admin may use this provisional endpoint. Every other
        // role gets the exact same generic 401, so role membership does not
        // leak either (P-32 still undecided).
        if (! $user->isSuperAdmin()) {
            return self::invalidCredentials();
        }

        $user->forceFill(['last_login_at' => now()])->save();

        return ApiResponse::success([
            'token' => $user->createToken('admin-ui')->plainTextToken,
        ], 'Logged in successfully');
    }

    private static function invalidCredentials(): JsonResponse
    {
        return ApiResponse::error(
            'INVALID_CREDENTIALS',
            'The provided credentials are invalid.',
            401,
        );
    }

    private static function dummyHash(): string
    {
        static $hash;

        return $hash ??= Hash::make(Str::random(40));
    }
}
