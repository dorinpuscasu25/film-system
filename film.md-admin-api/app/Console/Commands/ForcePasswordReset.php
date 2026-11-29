<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * php artisan security:force-password-reset              (every account)
 * php artisan security:force-password-reset --user=a@b.md
 */
class ForcePasswordReset extends Command
{
    protected $signature = 'security:force-password-reset
        {--user=* : Email address(es); default is every account}
        {--keep-sessions : Do not sign the accounts out}';

    protected $description = 'Require accounts to choose a new password on their next login and sign them out';

    public function handle(): int
    {
        $emails = array_map('strtolower', (array) $this->option('user'));

        $query = User::query()->where('status', '!=', 'deleted')
            ->when($emails !== [], fn ($q) => $q->whereIn('email', $emails));

        $count = (clone $query)->count();

        if ($count === 0) {
            $this->warn('No matching accounts.');

            return self::FAILURE;
        }

        if ($emails === [] && ! $this->confirm("Force a password change for all {$count} accounts?", true)) {
            return self::FAILURE;
        }

        DB::transaction(function () use ($query): void {
            $ids = (clone $query)->pluck('id');
            User::query()->whereIn('id', $ids)->update(['must_change_password' => true]);

            if (! $this->option('keep-sessions')) {
                DB::table('personal_access_tokens')->whereIn('user_id', $ids)->delete();
            }
        });

        $this->info("{$count} account(s) must choose a new password on next login".($this->option('keep-sessions') ? '.' : ' and were signed out.'));

        return self::SUCCESS;
    }
}
