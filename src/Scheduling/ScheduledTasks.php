<?php

namespace KobaltDigital\PingPong\Scheduling;

use DateTimeZone;
use Illuminate\Console\Application;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class ScheduledTasks
{
    public const SLUG_MAX_LENGTH = 100;

    /**
     * Waakr treats the tick as a built in task of its own.
     */
    public const PING_SLUG = 'pingpong-ping';

    public function __construct(private TaskOverrides $overrides) {}

    /**
     * Null for what Waakr does not follow: sub minute tasks, closures
     * without a name and the Agent's own ping.
     */
    public function find(Event $event): ?ScheduledTask
    {
        if ($event->isRepeatable()) {
            return null;
        }

        $command = $event instanceof CallbackEvent || $event->command === null
            ? null
            : $this->withoutBinaries($event->command);

        $slug = $this->slug($command ?? $event->description);

        if ($slug === null || $slug === self::PING_SLUG || $command === 'waakr:ping') {
            return null;
        }

        $overrides = $this->overrides->for($event);

        try {
            $timezone = $this->timezone($event);
        } catch (Throwable $exception) {
            Log::warning('Waakr Agent could not read a scheduled task timezone.', [
                'exception' => $exception->getMessage(),
            ]);

            return null;
        }

        return new ScheduledTask(
            slug: $slug,
            command: $command,
            description: $event->description,
            cron: $event->expression,
            timezone: $timezone,
            maxRuntime: $overrides['max_runtime'],
            grace: $overrides['grace'],
        );
    }

    public function isUnnamedClosure(Event $event): bool
    {
        return $event instanceof CallbackEvent && blank($event->description);
    }

    /**
     * Built from what the code says, so it survives a deploy: the command
     * without the PHP and artisan binaries in front of it, or the name of a
     * closure or job.
     */
    private function slug(?string $name): ?string
    {
        if ($name === null || blank($name)) {
            return null;
        }

        $normalized = preg_replace('/[^\pL\pN]+/u', ' ', $name);

        if ($normalized === null) {
            return null;
        }

        $slug = Str::slug($normalized);

        if (strlen($slug) <= self::SLUG_MAX_LENGTH) {
            return $slug;
        }

        $hash = substr(sha1($name), 0, 8);

        return rtrim(substr($slug, 0, self::SLUG_MAX_LENGTH - 9), '-')."-{$hash}";
    }

    private function withoutBinaries(string $command): string
    {
        $phpBinary = '(?:\'[^\']*\'|"[^"]*"|\S+)';
        $artisanBinary = preg_quote(Application::artisanBinary(), '/');

        if (! preg_match("/^{$phpBinary}\s+{$artisanBinary}\s+/", $command, $prefix)) {
            return $command;
        }

        return substr($command, strlen($prefix[0]));
    }

    private function timezone(Event $event): string
    {
        $timezone = blank($event->timezone) ? config()->string('app.timezone') : $event->timezone;

        return $timezone instanceof DateTimeZone ? $timezone->getName() : $timezone;
    }
}
