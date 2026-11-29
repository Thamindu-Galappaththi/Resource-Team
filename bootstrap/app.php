<?php

use App\Http\Middleware\DenySltEmployeeLists;
use App\Http\Middleware\EnsurePermission;
use App\Http\Middleware\EnsureRole;
use App\Http\Middleware\EnsureUserIsActive;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'active' => EnsureUserIsActive::class,
            'permission' => EnsurePermission::class,
            'role' => EnsureRole::class,
            'deny-slt-lists' => DenySltEmployeeLists::class,
        ]);
    })
    ->withSchedule(function (Schedule $schedule): void {
        $schedule->command('hostel:expire-pending-reservations')->everyMinute()->withoutOverlapping();
        $schedule->command('reservations:expire-pending')->everyMinute()->withoutOverlapping();
        $schedule->command('hostel:complete-reservations')->everyMinute()->withoutOverlapping();
        $schedule->command('canteen:complete-reservations')->hourly()->withoutOverlapping();
        $schedule->command('reservations:send-reminders')
            ->dailyAt('08:00')
            ->timezone(config('reservations.display_timezone', 'Asia/Colombo'))
            ->withoutOverlapping();
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
