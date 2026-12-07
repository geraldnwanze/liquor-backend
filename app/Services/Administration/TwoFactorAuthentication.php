<?php

namespace App\Services\Administration;

use App\Models\User;
use App\Support\Totp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The second step of staff sign-in: a code from an authenticator app, or one of the single-use recovery codes
 * given at setup (for a lost phone). Recovery codes are stored only as hashes.
 */
class TwoFactorAuthentication
{
    private const RECOVERY_CODES = 8;

    private const MAX_WRONG_CODES = 5;

    private const LOCK_SECONDS = 900;

    /** Stores a fresh secret. Nothing changes at sign-in until a code from it is confirmed. */
    public function begin(User $user): string
    {
        $secret = Totp::generateSecret();
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => null, 'two_factor_recovery_codes' => null, 'two_factor_last_step' => null])->save();

        return $secret;
    }

    /**
     * Turns two-step sign-in on once the app has shown a right code.
     *
     * @return list<string> the recovery codes, readable only now
     */
    public function confirm(User $user, string $code): array
    {
        $this->refuseIfLocked($user);
        $step = Totp::matchingStep($user->two_factor_secret, $this->normalise($code));
        if ($step === null) {
            $this->refuseWrongCode($user);
        }

        $codes = array_map(fn () => Str::lower(Str::random(5).'-'.Str::random(5)), range(1, self::RECOVERY_CODES));
        $user->forceFill([
            'two_factor_confirmed_at' => now(),
            'two_factor_last_step' => $step,
            'two_factor_recovery_codes' => array_map($this->hash(...), $codes),
        ])->save();
        RateLimiter::clear($this->limiterKey($user));

        return $codes;
    }

    /**
     * Accepts a code at sign-in and uses it up. Wrong codes are counted per account, whatever address they come
     * from, so six digits cannot be guessed by someone who already has the password.
     *
     * @return bool whether a recovery code was used
     */
    public function verify(User $user, string $code): bool
    {
        $this->refuseIfLocked($user);
        $code = $this->normalise($code);

        $used = DB::transaction(function () use ($user, $code): ?string {
            $fresh = User::query()->lockForUpdate()->findOrFail($user->id);

            $step = Totp::matchingStep($fresh->two_factor_secret, $code);
            if ($step !== null && $step > (int) $fresh->two_factor_last_step) {
                $fresh->forceFill(['two_factor_last_step' => $step])->save();

                return 'app';
            }

            $remaining = $fresh->two_factor_recovery_codes ?? [];
            if (in_array($this->hash($code), $remaining, true)) {
                $fresh->forceFill(['two_factor_recovery_codes' => array_values(array_diff($remaining, [$this->hash($code)]))])->save();

                return 'recovery';
            }

            return null;
        });

        if ($used === null) {
            $this->refuseWrongCode($user);
        }
        RateLimiter::clear($this->limiterKey($user));

        return $used === 'recovery';
    }

    public function disable(User $user): void
    {
        $user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null, 'two_factor_last_step' => null])->save();
        RateLimiter::clear($this->limiterKey($user));
    }

    private function refuseIfLocked(User $user): void
    {
        if (RateLimiter::tooManyAttempts($this->limiterKey($user), self::MAX_WRONG_CODES)) {
            $minutes = (int) ceil(RateLimiter::availableIn($this->limiterKey($user)) / 60);

            throw ValidationException::withMessages(['code' => ["Too many wrong codes. Try again in {$minutes} minutes."]]);
        }
    }

    private function refuseWrongCode(User $user): never
    {
        RateLimiter::hit($this->limiterKey($user), self::LOCK_SECONDS);

        throw ValidationException::withMessages(['code' => ["That code didn't work. Wait for the next one and try again."]]);
    }

    private function limiterKey(User $user): string
    {
        return 'two-factor:'.$user->id;
    }

    private function normalise(string $code): string
    {
        return Str::lower(preg_replace('/\s+/', '', $code));
    }

    private function hash(string $code): string
    {
        return hash('sha256', $code);
    }
}
