<?php

namespace App\Console\Commands;

use App\Jobs\SendRentalActivationReminder;
use App\Models\ContentEntitlement;
use Illuminate\Console\Command;

class RemindUnstartedRentals extends Command
{
    protected $signature = 'rentals:remind-unstarted';

    protected $description = 'Queue one reminder during the last three days of an unstarted rental';

    public function handle(): int
    {
        ContentEntitlement::query()->active()->whereNull('activated_at')->whereNull('activation_reminder_sent_at')
            ->where('activation_deadline_at', '<=', now()->addDays(3))->where('activation_deadline_at', '>', now())
            ->select('id')->chunkById(200, function ($rentals): void {
                foreach ($rentals as $rental) {
                    SendRentalActivationReminder::dispatch($rental->id);
                }
            });

        return self::SUCCESS;
    }
}
