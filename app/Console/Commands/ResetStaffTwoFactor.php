<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Administration\AuditLogger;
use App\Services\Administration\TwoFactorAuthentication;
use Illuminate\Console\Command;

class ResetStaffTwoFactor extends Command
{
    protected $signature = 'staff:reset-two-factor {email : the staff member\'s email address}';

    protected $description = 'Turn off two-step sign-in for a staff member who is locked out (lost phone and recovery codes)';

    public function handle(TwoFactorAuthentication $twoFactor, AuditLogger $audit): int
    {
        $user = User::query()->whereHas('roles')->firstWhere('email', mb_strtolower($this->argument('email')));
        if (! $user) {
            $this->error('No staff member with that email.');

            return self::FAILURE;
        }

        $twoFactor->disable($user);
        $user->tokens()->delete();
        $audit->record('staff.two_factor_reset', $user);
        $this->info('Two-step sign-in is off. They can sign in with their password and set it up again.');

        return self::SUCCESS;
    }
}
