<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Exceptions\CommerceException;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Administration\AuditLogger;
use App\Services\Administration\SettingsRepository;
use App\Services\Administration\TwoFactorAuthentication;
use App\Support\Totp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/** A staff member's own two-step sign-in. Turning it on or off needs their password again. */
class TwoFactorController extends Controller
{
    public function __construct(private TwoFactorAuthentication $twoFactor, private AuditLogger $audit, private SettingsRepository $settings) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->status($request->user())]);
    }

    public function store(Request $request): JsonResponse
    {
        $request->validate(['password' => ['required', 'current_password:sanctum']]);
        $user = $request->user();
        if ($user->hasTwoFactor()) {
            throw new CommerceException('two_factor_enabled', 'Two-step sign-in is already on. Turn it off first to set it up again.', 409);
        }

        $secret = $this->twoFactor->begin($user);
        // The name the account is listed under in the authenticator app.
        $issuer = (string) ($this->settings->get('business', 'name') ?: config('app.name'));

        return response()->json(['data' => ['secret' => $secret, 'uri' => Totp::uri($secret, $user->email, $issuer)]]);
    }

    public function confirm(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:32']]);
        $user = $request->user();
        if ($user->hasTwoFactor() || $user->two_factor_secret === null) {
            throw new CommerceException('two_factor_not_started', 'Start the setup again.', 409);
        }

        $codes = $this->twoFactor->confirm($user, $data['code']);

        // Anyone else signed in as this person (on the password alone) is signed out.
        $current = $user->currentAccessToken();
        $user->tokens()->when($current instanceof PersonalAccessToken, fn ($q) => $q->whereKeyNot($current->getKey()))->delete();
        $this->audit->record('staff.two_factor_enabled', $user);

        return response()->json(['data' => ['recovery_codes' => $codes]]);
    }

    public function destroy(Request $request): JsonResponse
    {
        $request->validate(['password' => ['required', 'current_password:sanctum']]);
        $this->twoFactor->disable($request->user());
        $this->audit->record('staff.two_factor_disabled', $request->user());

        return response()->json(['data' => $this->status($request->user())]);
    }

    /** @return array{enabled: bool, required: bool, recovery_codes_remaining: int} */
    private function status(User $user): array
    {
        return [
            'enabled' => $user->hasTwoFactor(),
            'required' => (bool) config('auth.staff_two_factor_required'),
            'recovery_codes_remaining' => count($user->two_factor_recovery_codes ?? []),
        ];
    }
}
