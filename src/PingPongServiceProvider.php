<?php

namespace KobaltDigital\PingPong;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Events\Dispatcher;
use KobaltDigital\PingPong\Actions\SendHandshake;
use KobaltDigital\PingPong\Commands\PingCommand;
use KobaltDigital\PingPong\Scheduling\ReportScheduledTasks;
use KobaltDigital\PingPong\Scheduling\TaskOverrides;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

class PingPongServiceProvider extends PackageServiceProvider
{
    /**
     * A stale lock from a killed run blocks ticks until it expires, so it
     * expires after one minute instead of Laravel's default of a day.
     */
    public const LOCK_EXPIRES_AFTER_MINUTES = 1;

    public function configurePackage(Package $package): void
    {
        $package
            ->name('waakr-agent')
            ->hasCommand(PingCommand::class);
    }

    public function packageRegistered(): void
    {
        // Retain the original runtime key for apps that configure the Agent in code.
        if (! $this->app->configurationIsCached()) {
            $this->mergeConfigFrom(__DIR__.'/../config/waakr-agent.php', 'waakr-agent');
            config()->set('pingpong-agent', config()->array('waakr-agent'));
            // Cache the shared starting values before application providers override either name.
            config()->set('waakr-agent-initial', config()->array('waakr-agent'));
        }

        $this->app->singleton(ReportScheduledTasks::class);
        $this->app->singleton(TaskOverrides::class);

        // One probe per process, so the database signals share one connect attempt.
        $this->app->singleton(DatabaseProbe::class);

        // Resolved once per process, so a bad interval is warned about once.
        $this->app->singleton(TickInterval::class);

        // Holds what the app registered with Waakr::metric() until the tick reads it.
        $this->app->singleton(Metrics::class);
    }

    public function packageBooted(): void
    {
        if ($this->app->runningInConsole()) {
            foreach (['pingpong-agent', 'waakr-agent'] as $name) {
                $this->publishes([__DIR__.'/../config/waakr-agent.php' => config_path("{$name}.php")], "{$name}-config");
            }
        }

        $this->app->make(Dispatcher::class)->subscribe(ReportScheduledTasks::class);

        foreach (['waakr', 'pingpong'] as $name) {
            Event::macro($name, function (?int $maxRuntime = null, ?int $grace = null) {
                app(TaskOverrides::class)->set($this, $maxRuntime, $grace);

                return $this;
            });
        }

        $this->app->terminating(fn () => $this->app->make(SendHandshake::class)->execute());

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            if (! $this->app->make(Transport::class)->shouldSend()) {
                return;
            }

            $schedule->command(PingCommand::class)
                ->cron($this->app->make(TickInterval::class)->cron())
                ->evenInMaintenanceMode()
                ->withoutOverlapping(self::LOCK_EXPIRES_AFTER_MINUTES);
        });
    }
}
