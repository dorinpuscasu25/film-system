<?php

namespace App\Jobs;

use App\Mail\RentalActivationReminder;
use App\Models\ContentEntitlement;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class SendRentalActivationReminder implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 3600;

    public function __construct(public int $entitlementId) {}

    public function uniqueId(): string
    {
        return (string) $this->entitlementId;
    }

    public function handle(): void
    {
        DB::transaction(function (): void {
            $rental = ContentEntitlement::query()->with('user', 'content')->whereKey($this->entitlementId)->lockForUpdate()->first();
            if (! $rental || ! $rental->isActive() || $rental->activated_at !== null || $rental->activation_deadline_at === null
                || $rental->activation_deadline_at->gt(now()->addDays(3)) || $rental->activation_reminder_sent_at !== null
                || ! $rental->user?->email || ! $rental->content) {
                return;
            }
            Mail::to($rental->user->email)->send(new RentalActivationReminder($rental));
            $rental->forceFill(['activation_reminder_sent_at' => now()])->save();
        });
    }
}
