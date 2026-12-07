<?php

use App\Models\AuditLog;
use App\Models\User;
use App\Support\Totp;
use Illuminate\Testing\TestResponse;

const TWO_FACTOR_PASSWORD = 'Staff-Pass-12345';

/** @return array{0: User, 1: string, 2: list<string>} the staff member, their authenticator secret and recovery codes */
function staffWithTwoFactor(string $role = 'order-manager'): array
{
    $staff = orderStaff($role);
    $staff->forceFill(['password' => TWO_FACTOR_PASSWORD])->save();
    $secret = asStaff($staff)->postJson('/api/v1/admin/two-factor', ['password' => TWO_FACTOR_PASSWORD])->assertOk()->json('data.secret');
    $codes = asStaff($staff)->postJson('/api/v1/admin/two-factor/confirm', ['code' => authenticatorCode($secret)])->assertOk()->json('data.recovery_codes');
    test()->travel(31)->seconds(); // the code used at setup cannot be used again

    return [$staff->refresh(), $secret, $codes];
}

function authenticatorCode(string $secret): string
{
    return Totp::codeAt($secret, Totp::currentStep());
}

function signInWithCode(User $staff, ?string $code = null, string $password = TWO_FACTOR_PASSWORD): TestResponse
{
    return guest()->postJson('/api/v1/auth/staff/login', array_filter(['email' => $staff->email, 'password' => $password, 'code' => $code]));
}

beforeEach(fn () => $this->freezeTime());

it('produces the codes in the RFC 6238 test vectors', function (int $time, string $code) {
    expect(Totp::codeAt(Totp::base32Encode('12345678901234567890'), intdiv($time, 30)))->toBe($code);
})->with([[59, '287082'], [1111111109, '081804'], [1234567890, '005924'], [2000000000, '279037']]);

it('asks for a code after the right password and signs in with it', function () {
    [$staff, $secret] = staffWithTwoFactor();

    signInWithCode($staff)->assertUnprocessable()->assertJsonPath('code', 'two_factor_required')->assertJsonMissingPath('data.token');
    signInWithCode($staff, authenticatorCode($secret))->assertOk()->assertJsonPath('data.user.is_staff', true);
});

it('does not reveal that a second step exists to someone with the wrong password', function () {
    [$staff, $secret] = staffWithTwoFactor();

    signInWithCode($staff, authenticatorCode($secret), 'wrong-password-1')->assertUnprocessable()->assertJsonValidationErrorFor('email')->assertJsonMissingPath('code');
});

it('refuses a wrong code and a code that was already used', function () {
    [$staff, $secret] = staffWithTwoFactor();
    $code = authenticatorCode($secret);

    signInWithCode($staff, $code === '000000' ? '111111' : '000000')->assertUnprocessable()->assertJsonValidationErrorFor('code');
    signInWithCode($staff, $code)->assertOk();
    signInWithCode($staff, $code)->assertUnprocessable()->assertJsonValidationErrorFor('code');
});

it('locks code entry after five wrong codes, then opens again', function () {
    [$staff, $secret] = staffWithTwoFactor();
    foreach (range(1, 5) as $attempt) {
        signInWithCode($staff, 'not-a-code')->assertUnprocessable();
    }

    signInWithCode($staff, authenticatorCode($secret))->assertUnprocessable()->assertJsonValidationErrorFor('code');

    $this->travel(16)->minutes();
    signInWithCode($staff, authenticatorCode($secret))->assertOk();
});

it('accepts each recovery code once and records its use', function () {
    [$staff, , $codes] = staffWithTwoFactor();

    signInWithCode($staff, strtoupper($codes[0]))->assertOk();
    signInWithCode($staff, $codes[0])->assertUnprocessable()->assertJsonValidationErrorFor('code');

    expect(AuditLog::where('action', 'staff.recovery_code_used')->count())->toBe(1);
    asStaff($staff->refresh())->getJson('/api/v1/admin/two-factor')->assertJsonPath('data.recovery_codes_remaining', 7);
});

it('stores the secret encrypted and the recovery codes only as hashes', function () {
    [$staff, $secret, $codes] = staffWithTwoFactor();

    $row = (array) DB::table('users')->where('id', $staff->id)->first();

    expect($row['two_factor_secret'])->not->toContain($secret)
        ->and($row['two_factor_recovery_codes'])->not->toContain($codes[0])
        ->and($staff->toArray())->not->toHaveKeys(['two_factor_secret', 'two_factor_recovery_codes']);
});

it('stays off until a right code is confirmed', function () {
    $staff = orderStaff('content-editor');
    $staff->forceFill(['password' => TWO_FACTOR_PASSWORD])->save();
    asStaff($staff)->postJson('/api/v1/admin/two-factor', ['password' => TWO_FACTOR_PASSWORD])->assertOk();

    asStaff($staff)->postJson('/api/v1/admin/two-factor/confirm', ['code' => 'abcdef'])->assertUnprocessable();

    signInWithCode($staff)->assertOk();
});

it('signs out other sessions when it is turned on', function () {
    $staff = orderStaff('order-manager');
    $staff->forceFill(['password' => TWO_FACTOR_PASSWORD])->save();
    $other = signInWithCode($staff)->json('data.token');
    $current = signInWithCode($staff)->json('data.token');
    $secret = guest()->withToken($current)->postJson('/api/v1/admin/two-factor', ['password' => TWO_FACTOR_PASSWORD])->json('data.secret');

    guest()->withToken($current)->postJson('/api/v1/admin/two-factor/confirm', ['code' => authenticatorCode($secret)])->assertOk();

    guest()->withToken($other)->getJson('/api/v1/me')->assertUnauthorized();
    guest()->withToken($current)->getJson('/api/v1/me')->assertOk();
});

it('needs the password to start or turn off', function () {
    [$staff] = staffWithTwoFactor();

    asStaff($staff)->deleteJson('/api/v1/admin/two-factor', ['password' => 'wrong-password-1'])->assertUnprocessable();
    asStaff($staff)->postJson('/api/v1/admin/two-factor', ['password' => 'wrong-password-1'])->assertUnprocessable();
    expect($staff->refresh()->hasTwoFactor())->toBeTrue();

    asStaff($staff)->deleteJson('/api/v1/admin/two-factor', ['password' => TWO_FACTOR_PASSWORD])->assertOk()->assertJsonPath('data.enabled', false);
    signInWithCode($staff)->assertOk();
});

it('is not available to customers', function () {
    asStaff(User::factory()->create())->getJson('/api/v1/admin/two-factor')->assertForbidden();
});

it('lets only a super administrator reset someone else, never themselves', function () {
    [$staff] = staffWithTwoFactor();
    $admin = orderStaff('super-admin');
    $manager = orderStaff('store-manager');

    asStaff($manager)->deleteJson("/api/v1/admin/staff/{$staff->id}/two-factor")->assertForbidden();
    asStaff($admin)->deleteJson("/api/v1/admin/staff/{$admin->id}/two-factor")->assertConflict();
    asStaff($admin)->deleteJson("/api/v1/admin/staff/{$staff->id}/two-factor")->assertOk()->assertJsonPath('data.two_factor_enabled', false);

    signInWithCode($staff)->assertOk();
});

it('can be reset from the server for a locked-out staff member', function () {
    [$staff] = staffWithTwoFactor('super-admin');

    $this->artisan('staff:reset-two-factor', ['email' => $staff->email])->assertSuccessful();

    signInWithCode($staff)->assertOk();
});

it('keeps staff out of the admin until they set it up, when it is required', function () {
    config(['auth.staff_two_factor_required' => true]);
    $staff = orderStaff('super-admin');
    $staff->forceFill(['password' => TWO_FACTOR_PASSWORD])->save();
    $token = signInWithCode($staff)->assertOk()->assertJsonPath('data.user.two_factor_setup_required', true)->json('data.token');

    guest()->withToken($token)->getJson('/api/v1/admin/orders/summary')->assertForbidden()->assertJsonPath('code', 'two_factor_setup_required');

    $secret = guest()->withToken($token)->postJson('/api/v1/admin/two-factor', ['password' => TWO_FACTOR_PASSWORD])->assertOk()->json('data.secret');
    guest()->withToken($token)->postJson('/api/v1/admin/two-factor/confirm', ['code' => authenticatorCode($secret)])->assertOk();

    guest()->withToken($token)->getJson('/api/v1/admin/orders/summary')->assertOk();
    guest()->withToken($token)->getJson('/api/v1/me')->assertJsonPath('data.two_factor_setup_required', false);
});

it('locks the admin again once it is turned off or reset', function () {
    [$staff] = staffWithTwoFactor();
    config(['auth.staff_two_factor_required' => true]);

    asStaff($staff)->deleteJson('/api/v1/admin/two-factor', ['password' => TWO_FACTOR_PASSWORD])->assertOk();

    asStaff($staff->refresh())->getJson('/api/v1/admin/orders/summary')->assertForbidden()->assertJsonPath('code', 'two_factor_setup_required');
});

it('never asks customers to set it up', function () {
    config(['auth.staff_two_factor_required' => true]);

    asStaff(User::factory()->create())->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.two_factor_setup_required', false);
});
