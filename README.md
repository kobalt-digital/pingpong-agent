# PingPong Agent

[![Latest Version on Packagist](https://img.shields.io/packagist/v/kobaltdigital/pingpong-agent.svg?style=flat-square)](https://packagist.org/packages/kobaltdigital/pingpong-agent)
[![GitHub Tests Action Status](https://img.shields.io/github/actions/workflow/status/kobalt-digital/pingpong-agent/run-tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/kobalt-digital/pingpong-agent/actions?query=workflow%3Arun-tests+branch%3Amain)
[![GitHub Code Style Action Status](https://img.shields.io/github/actions/workflow/status/kobalt-digital/pingpong-agent/fix-php-code-style-issues.yml?branch=main&label=code%20style&style=flat-square)](https://github.com/kobalt-digital/pingpong-agent/actions?query=workflow%3A"Fix+PHP+code+style+issues"+branch%3Amain)
[![Total Downloads](https://img.shields.io/packagist/dt/kobaltdigital/pingpong-agent.svg?style=flat-square)](https://packagist.org/packages/kobaltdigital/pingpong-agent)

The Agent reports a Laravel app to [PingPong](https://pingpong.kobaltdigital.nl), the uptime and incident platform of Kobalt Digital. Once installed it announces itself to PingPong and ticks every minute (configurable per environment) from the app's own scheduler, so PingPong raises an Incident when the scheduler stops.

This package is built for internal use at Kobalt Digital. It is public so client apps can install it without credentials, but it comes without support. Issues and pull requests from outside Kobalt Digital may go unanswered.

## Requirements

- PHP 8.2 or higher
- Laravel 12 or 13
- The app's scheduler in cron, once a minute:

```
* * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1
```

The tick runs from that scheduler. Without the cron line PingPong receives the handshake but no ticks, and says so on the Monitor.

## Installation

Install the package via composer:

```bash
composer require kobaltdigital/pingpong-agent
```

Create an Agent key on the app's Monitor in PingPong and add it to the app's `.env`:

```
PINGPONG_KEY=pp_agent_...
```

That is all. Every environment of an app is its own Monitor with its own key, so acceptance and production each get their own `PINGPONG_KEY`. Without a key the Agent sends nothing and schedules nothing.

Optionally, publish the config file:

```bash
php artisan vendor:publish --tag="pingpong-agent-config"
```

This is the contents of the published config file:

```php
use KobaltDigital\PingPong\Signals;

return [
    'enabled' => env('PINGPONG_ENABLED', true),
    'endpoint' => env('PINGPONG_ENDPOINT', 'https://pingpong.kobaltdigital.nl'),
    'key' => env('PINGPONG_KEY'),
    'tick_minutes' => env('PINGPONG_TICK_MINUTES', 1),
    'fleet' => env('PINGPONG_FLEET'),
    'signals' => [
        Signals\Database::class,
        Signals\Cache::class,
        Signals\Disk::class,
        Signals\FailedJobs::class,
        Signals\Queue::class,
        Signals\Load::class,
        Signals\Memory::class,
        Signals\Cpu::class,
        Signals\Pressure::class,
        Signals\HostState::class,
        Signals\AppState::class,
        Signals\Pm2::class,
        Signals\Flare::class,
    ],
];
```

Set `PINGPONG_ENDPOINT` only to point the app at a local or staging PingPong. It must be the final `https` URL. The Agent still follows a redirect, but logs a warning naming the URL to set instead. Removing a class from `signals` stops the tick from sending that signal. For Supervisor, add `Signals\Supervisor::class` to an existing published signal list. The scheduler user needs access to run `supervisorctl status` and read the program configuration. A socket permission error is reported as an unreadable status. A published config keeps the list it was published with, so an app that published it before `Signals\Cpu`, `Signals\Pressure` and `Signals\HostState` existed sends none of them until it adds them to its `signals` list.

The tick runs every minute. Set `PINGPONG_TICK_MINUTES` to tick less often on one environment, for example `5` on acceptance. The value must divide 60 (1, 2, 3, 4, 5, 6, 10, 12, 15, 20 or 30); any other value logs a warning and ticks every minute. Each tick carries its interval, so PingPong can tell a slower environment from a late tick.

An app that runs as short-lived instances (containers replaced on every deploy, each with a hostname of its own) tells PingPong which fleet each one belongs to, so PingPong keeps them as one server instead of a new server per deploy. The Agent finds the fleet by itself on ECS (`ecs:{cluster}/{service}`) and in a pod of a Kubernetes Deployment (`k8s:{namespace}/{deployment}`, read from the pod's name). On any other such platform, set `PINGPONG_FLEET` to a name that stays the same from deploy to deploy, such as `swarm:shop_web`; it also wins over the fleet the Agent finds. Give the web, worker and scheduler instances names of their own when they should be separate servers.

## Metrics

An app can report numbers of its own, such as orders waiting or how far an import lags behind. Register each one once, in a service provider, with a closure that reads it:

```php
use KobaltDigital\PingPong\PingPong;

public function boot(): void
{
    PingPong::metric('orders.pending', fn () => Order::pending()->count());
    PingPong::metric('import.lag', fn () => Import::lagInSeconds(), unit: 'seconds');
}
```

The Agent reads every metric once per tick, on the server that ticks, and PingPong charts it on the Monitor. Nothing in a request or a job sends a metric, so the closure runs as often as the tick does, no matter how busy the app is. Keep it as cheap as the other signals: a count on an indexed column, not a report.

The rules keep the data clean:

- A name is lower case words split by dots, at most 64 characters: `orders.pending`, `queue.import_wait`. A name is a series, so put no ids or customers in it.
- A unit is `count` (the default), `percent`, `ms`, `seconds` or `bytes`.
- An app reports at most 20 metrics. Registering a name again replaces it.
- A value is an integer or a float, finite and at most `1e15` either side of zero.

A name, unit or registration outside these rules is ignored with a warning in the log. A closure that throws or reads anything else is left out of that tick with a warning. Neither ever breaks the app or the tick. PingPong checks the same rules again, and keeps at most 50 different names per Monitor.

## Switching it off

Set `PINGPONG_ENABLED=false` to silence the Agent without removing the key, for example on a local machine that has a copy of the production `.env`. The Agent then sends no handshake and adds nothing to the schedule.

The Agent is also silent while the app runs its unit tests (`APP_ENV=testing`), even with a key set, so a test suite never reports to the real Monitor.

## What it sends

**Handshake.** On the first boot with a key set, the Agent posts its version, the PHP version, the Laravel version, the OS family (`os`) and the number of CPU cores (`cores`) to PingPong. It sends from `app()->terminating()`, after the response has gone out, so no visitor waits on it. A deploy boots the app anyway (`package:discover`, `migrate`), so the handshake usually lands during the deploy. It is sent once per Agent version; upgrading the package sends a new one. A failed handshake is tried again ten minutes later.

**Tick.** `pingpong:ping` is added to the app's schedule by the package itself. It runs every minute (or every `PINGPONG_TICK_MINUTES`) in the foreground with `withoutOverlapping`, and posts a tick. The tick keeps running while the app is down for maintenance (`php artisan down`), and says so in `app.maintenance`. Queue workers pause while the app is down, so the canary of such a tick does not come back; PingPong should read `app.maintenance` before judging the canary. The tick carries when it was built (`sent_at`, by the app's clock), so PingPong can tell a server whose clock is off. It proves the scheduler is alive and carries health signals measured on the server that sent it:

- **Database.** Whether the default connection connects, with a 2 second connect timeout, and answers a `select 1`, and how long the query took.
- **Cache.** Whether the default cache store writes, reads and removes a probe key, and how long that took.
- **Failed jobs.** How many jobs landed in the `failed_jobs` table since the previous tick.
- **Queue.** Unless the default queue runs jobs without a worker (`sync`, `deferred`, `background`, `null`), every tick dispatches a small canary job to it. The worker that runs the canary reports it back to PingPong, so PingPong knows the workers are alive and how long a job waited. This is the only report that goes through the queue. On the `database` driver the tick also counts how many jobs wait per queue and how long the oldest due one has waited.
- **The machine, inside an ECS task only.** Load, memory, CPU, pressure, the disk and the host facts below describe the machine, not the app, so on a machine of its own the [machine agent](machine/README.md) sends them, once for every app on it, and this Agent leaves them out. A container of an ECS task cannot run the machine agent, so there (where `ECS_CONTAINER_METADATA_URI_V4` is set) the tick still carries them. A Kubernetes pod leaves them out as well: its node runs the pods of other apps too, so its load and memory say little about this one.
  - **Load.** The system load average over 1, 5 and 15 minutes.
  - **Memory.** Total and available memory, swap in use, and since boot the OOM kills and pages swapped in and out.
  - **CPU.** CPU time since boot per state (user, system, idle, iowait, steal and so on), so PingPong can tell busy from waiting.
  - **Pressure.** How much of the last minute tasks waited on CPU, memory or IO (Linux pressure stall information). Left out on kernels without it.
  - **Disk.** Free and total bytes, and total and free inodes, of the disk that holds the app.
  - **Host.** How long the machine has been up, whether it waits for a reboot and which packages asked for it (Debian and Ubuntu), and how many package updates and security updates wait (Ubuntu's update-notifier, read in English only, else `apt list --upgradable` on Debian and a minimal Ubuntu). Left out where none of it can be read.
- **App.** The app's environment (`APP_ENV`), and whether it is in maintenance or debug mode.
- **PM2.** Every process PM2 runs for the scheduler's user, with its status, restarts, uptime and memory. Left out when PM2 is not installed. No PM2 command runs while no daemon does, so the Agent never starts one; the list is then empty. The environment PM2 keeps per process is never sent.
- **Metrics.** The app's own numbers, registered with `PingPong::metric()` (see [Metrics](#metrics)). Left out while the app registered none.
- **Flare.** Whether an exception would reach Flare: which client is installed (`spatie/laravel-flare` or `spatie/laravel-ignition`), whether it has a key, whether reporting is on and the exception handler or log stack hands exceptions to it, and whether the Flare daemon answers when the app sends through it. Once an hour, and right away after the key changes, the Agent asks Flare whether it accepts the key by posting an empty report, which Flare drops without creating an error. Only the first 8 characters of a hash of the key are sent. Left out when no Flare client is installed.

These are raw numbers. PingPong decides what counts as a problem. A check that fails, for example because the database is down, is reported in the tick as a fact rather than thrown into the app. A signal the server cannot provide (memory on macOS, queue backlog on Redis) is simply left out.

The signals are cheap: a few syscalls, a few file reads, one `df -iP` with a 2 second timeout, a few small queries, one `pm2 jlist` on a server that runs PM2 and, once an hour on an app with Flare, an empty report to Flare with a 3 second timeout. The backlog count reads at most 10000 jobs, so a large backlog does not make it slower. The database signals share one connection to the default database, opened once per tick with a 2 second connect timeout that Laravel retries once. An unreachable default database costs the tick about 4 seconds, and no canary is dispatched to a `database` queue on it. Not bounded: a `select 1` that hangs after connecting, connections other than the default, and the cache signal and overlap lock when the cache store is `database`. Collecting them costs less than booting the scheduler that runs them.

Inside a container, load, memory, CPU, pressure, host and cores describe the host machine, not the container's limits.

Every request carries the Agent key as a bearer token, the payload `schema`, the hostname of the sending server, its machine id (`/etc/machine-id`), its operating system (`PRETTY_NAME` from `/etc/os-release`) and its kernel release. Requests time out after 5 seconds. Connecting, including DNS resolution, times out after 2 seconds. A DNS failure is retried once within the original 5 second budget, with the same payload. A timeout after connecting is not retried, since PingPong may already have received the report. When PingPong is down, slow or answers with an error, the Agent logs a warning and carries on; it never throws into the app. A `429` means PingPong asked the Agent to slow down, so that tick is skipped rather than retried. The Agent remembers when requests stopped getting through and why (DNS, connect, timeout, TLS, a `5xx` or a `429`), in `storage/framework/pingpong-agent`, and the first tick that gets through tells PingPong. PingPong can then tell a server that lost its network from a task that went missing. A Check-in that does not get through is kept on disk (at most 500, none older than a day) and sent again, unchanged, right after the next tick that does. Every tick tells PingPong how many still wait.

**Check-ins.** Every scheduled task the app defines checks in with PingPong when it starts and when it succeeds, fails or is skipped, straight from the scheduler process. PingPong learns the task's cron expression and timezone from the Check-in, so there is nothing to set up per task. A tick carries a hash of the schedule, and the full task list whenever that hash changes or PingPong asks for it again, so a task removed from the code can be archived in PingPong.

A task can set its own limits where it is scheduled, in minutes:

```php
Schedule::command('backup:run --only-db')
    ->dailyAt('03:00')
    ->pingpong(maxRuntime: 240, grace: 10);
```

A task is known by its command and arguments, or by the name of a closure or job. Closures need a name (`->name('prune-exports')`); without one they are skipped with a log line. Tasks that run more than once a minute are ignored.

**Inventory.** The first tick, and every tick after the PHP version, the Laravel version or `composer.lock` changed, carries the versions and every package the lock pins. PingPong keeps that list per server. When nothing changed, a tick carries only a hash of it.

The payloads are described in [docs/payloads.md](docs/payloads.md).

## Testing

```bash
composer test
composer analyse
composer format
```

## Changelog

Please see [CHANGELOG](CHANGELOG.md) for more information on what has changed recently.

## Credits

- [Kobalt Digital](https://github.com/kobalt-digital)
- [All Contributors](../../contributors)

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
