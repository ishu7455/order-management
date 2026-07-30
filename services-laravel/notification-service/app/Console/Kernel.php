<?php

namespace App\Console;

use App\Support\NotificationJob;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        // Requires `php artisan schedule:work` running (see docker-compose.yml),
        // which checks every minute and fires this when the cron expression matches.
        $schedule->call(fn () => NotificationJob::run())
            ->cron(config('notification.cron'))
            ->name('notification-job')
            ->onFailure(fn () => \Illuminate\Support\Facades\Log::error('Notification job failed'));
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
