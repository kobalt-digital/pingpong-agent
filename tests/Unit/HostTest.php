<?php

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use KobaltDigital\PingPong\Host;

it('parses /proc/meminfo into bytes', function () {
    $contents = <<<'MEMINFO'
    MemTotal:        8051960 kB
    MemFree:          213400 kB
    MemAvailable:    1280000 kB
    Buffers:          102400 kB
    SwapTotal:       2097148 kB
    SwapFree:        1048574 kB
    MEMINFO;

    expect((new Host)->parseMemInfo($contents))->toBe([
        'total_bytes' => 8051960 * 1024,
        'available_bytes' => 1280000 * 1024,
        'swap_used_bytes' => (2097148 - 1048574) * 1024,
    ]);
});

it('gives no memory when /proc/meminfo lacks a key', function () {
    expect((new Host)->parseMemInfo("MemTotal: 8051960 kB\n"))->toBeNull();
});

it('parses /proc/loadavg', function () {
    expect((new Host)->parseLoadAverage("0.81 0.62 0.55 2/512 12345\n"))->toBe([
        '1m' => 0.81,
        '5m' => 0.62,
        '15m' => 0.55,
    ]);
});

it('gives no load when /proc/loadavg is malformed', function () {
    expect((new Host)->parseLoadAverage("garbage\n"))->toBeNull();
});

it('counts processors in /proc/cpuinfo', function () {
    $contents = "processor\t: 0\nmodel name\t: x\n\nprocessor\t: 1\nmodel name\t: x\n";

    expect((new Host)->parseCores($contents))->toBe(2);
});

it('gives no cores when /proc/cpuinfo has no processors', function () {
    expect((new Host)->parseCores("vendor_id\t: x\n"))->toBeNull();
});

it('reads a load average on this machine or gives null', function () {
    $load = (new Host)->loadAverage();

    expect($load === null || array_keys($load) === ['1m', '5m', '15m'])->toBeTrue();
});

it('finds an executable on the PATH without running anything', function () {
    $directory = sys_get_temp_dir().'/pingpong-bin-'.uniqid();
    mkdir($directory);
    touch("{$directory}/pm2");
    chmod("{$directory}/pm2", 0755);

    try {
        expect(withEnv(['PATH' => '/nonexistent'.PATH_SEPARATOR.$directory], fn () => (new Host)->executable('pm2')))
            ->toBe("{$directory}/pm2");
    } finally {
        unlink("{$directory}/pm2");
        rmdir($directory);
    }
})->skipOnWindows();

it('gives no executable when it is not on the PATH', function () {
    expect(withEnv(['PATH' => '/nonexistent'], fn () => (new Host)->executable('pm2')))->toBeNull();
});

it('knows a pid file of a live process runs', function () {
    $path = tempnam(sys_get_temp_dir(), 'pingpong-pid-');
    file_put_contents($path, getmypid()."\n");

    try {
        expect((new Host)->pidFileRuns($path))->toBeTrue();
    } finally {
        unlink($path);
    }
});

it('knows a pid file that outlived its process does not run', function () {
    $path = tempnam(sys_get_temp_dir(), 'pingpong-pid-');
    file_put_contents($path, '99999999');

    try {
        expect((new Host)->pidFileRuns($path))->toBeFalse();
    } finally {
        unlink($path);
    }
})->skip(! is_dir('/proc') && ! function_exists('posix_kill'), 'Without /proc and ext-posix a pid file counts as running');

it('knows a pid file without a pid does not run', function (string $contents) {
    $path = tempnam(sys_get_temp_dir(), 'pingpong-pid-');
    file_put_contents($path, $contents);

    try {
        expect((new Host)->pidFileRuns($path))->toBeFalse();
    } finally {
        unlink($path);
    }
})->with([
    'an empty file' => '',
    'no number' => 'pm2',
]);

it('knows a missing pid file does not run', function () {
    expect((new Host)->pidFileRuns('/nonexistent/pm2.pid'))->toBeFalse();
});

it('parses the counters of /proc/vmstat', function () {
    $contents = <<<'VMSTAT'
    nr_free_pages 213400
    pgpgin 182736451
    pgpgout 349182736
    pswpin 1843
    pswpout 5120
    pgfault 9182736451
    oom_kill 2
    VMSTAT;

    expect((new Host)->parseVmStat($contents))->toBe([
        'oom_kills' => 2,
        'swap_in_pages' => 1843,
        'swap_out_pages' => 5120,
    ]);
});

it('leaves a counter /proc/vmstat lacks unknown', function () {
    expect((new Host)->parseVmStat("nr_free_pages 213400\npswpin 0\npswpout 0\n"))->toBe([
        'oom_kills' => null,
        'swap_in_pages' => 0,
        'swap_out_pages' => 0,
    ]);
});

it('parses the cpu time of all cpus from /proc/stat', function () {
    $contents = <<<'STAT'
    cpu  15595036 4132254 8155061 341748387 347222 0 1950356 1013901 0 0
    cpu0 1949379 516531 1019382 42718548 43402 0 243794 126737 0 0
    cpu1 1950012 516612 1019233 42719001 43399 0 243803 126741 0 0
    intr 1234567890 0 9 0 0 0
    ctxt 9876543210
    btime 1762300000
    STAT;

    expect((new Host)->parseCpuTimes($contents))->toBe([
        'user' => 15595036,
        'nice' => 4132254,
        'system' => 8155061,
        'idle' => 341748387,
        'iowait' => 347222,
        'irq' => 0,
        'softirq' => 1950356,
        'steal' => 1013901,
    ]);
});

it('gives no cpu time when /proc/stat has no total line', function (string $contents) {
    expect((new Host)->parseCpuTimes($contents))->toBeNull();
})->with([
    'only per cpu lines' => "cpu0 1949379 516531 1019382 42718548 43402 0 243794 126737 0 0\n",
    'fewer than eight columns' => "cpu  15595036 4132254 8155061 341748387\n",
]);

it('parses avg60 from a /proc/pressure file', function () {
    $contents = <<<'PRESSURE'
    some avg10=36.48 avg60=24.11 avg300=8.22 total=3333804749
    full avg10=0.00 avg60=0.00 avg300=0.00 total=0
    PRESSURE;

    expect((new Host)->parsePressure($contents))->toBe(['some' => 24.11, 'full' => 0.0]);
});

it('parses a /proc/pressure/cpu file of a kernel that has no full line', function () {
    expect((new Host)->parsePressure("some avg10=1.05 avg60=12.50 avg300=3.40 total=918273645\n"))->toBe(['some' => 12.5]);
});

it('reads pressure on this machine or gives null', function () {
    $pressure = (new Host)->pressure();

    expect($pressure === null || array_keys($pressure) === ['cpu_some', 'memory_some', 'memory_full', 'io_some', 'io_full'])->toBeTrue();
});

it('parses the inodes from df -iP', function () {
    $output = <<<'DF'
    Filesystem       Inodes    IUsed    IFree IUse% Mounted on
    /dev/vda4      41542208 23069182 18473026   56% /
    DF;

    expect((new Host)->parseInodes($output))->toBe(['total' => 41542208, 'free' => 18473026]);
});

it('parses the inodes of a mount point with spaces', function () {
    $output = "Filesystem Inodes IUsed IFree IUse% Mounted on\n/dev/sdb1 655360 12 655348 1% /mnt/app data\n";

    expect((new Host)->parseInodes($output))->toBe(['total' => 655360, 'free' => 655348]);
});

it('gives no inodes when df cannot tell', function (string $output) {
    expect((new Host)->parseInodes($output))->toBeNull();
})->with([
    'btrfs reports none' => "Filesystem Inodes IUsed IFree IUse% Mounted on\n/dev/nvme0n1p2 0 0 0 - /\n",
    'a dash for every column' => "Filesystem Inodes IUsed IFree IUse% Mounted on\noverlay - - - - /\n",
    'blocks before inodes (macOS)' => "Filesystem 512-blocks Used Available Capacity iused ifree %iused Mounted on\n/dev/disk3s1s1 965595304 20406048 482211424 5% 404167 2411057120 0% /\n",
    'no data line' => "Filesystem Inodes IUsed IFree IUse% Mounted on\n",
    'an error' => "df: /nonexistent: No such file or directory\n",
]);

it('runs df on the path without a shell', function () {
    Process::fake(['*' => Process::result("Filesystem Inodes IUsed IFree IUse% Mounted on\n/dev/vda4 41542208 23069182 18473026 56% /\n")]);

    $inodes = withEnv(['PATH' => dirname(dfBinary())], fn () => (new Host)->inodes('/srv/app with space'));

    expect($inodes)->toBe(['total' => 41542208, 'free' => 18473026]);

    Process::assertRan(fn ($process) => $process->command === [dfBinary(), '-iP', '/srv/app with space']
        && $process->environment === ['LC_ALL' => 'C']
        && $process->timeout === Host::DF_TIMEOUT_SECONDS);
})->skip(fn () => dfBinary() === null, 'df is not installed');

it('gives no inodes when df fails', function () {
    Process::fake(['*' => Process::result(errorOutput: 'df: /srv/app: No such file or directory', exitCode: 1)]);

    expect(withEnv(['PATH' => dirname(dfBinary())], fn () => (new Host)->inodes('/srv/app')))->toBeNull();
})->skip(fn () => dfBinary() === null, 'df is not installed');

it('gives no inodes and runs nothing when df is not on the PATH', function () {
    Process::fake();

    expect(withEnv(['PATH' => '/nonexistent'], fn () => (new Host)->inodes('/srv/app')))->toBeNull();

    Process::assertNothingRan();
});

it('parses a machine id', function () {
    expect((new Host)->parseMachineId("D66E4F3DD9E04E13B9B2ABEEE6709354\n"))->toBe('d66e4f3dd9e04e13b9b2abeee6709354');
});

it('gives no machine id for anything but 32 hex characters', function (string $contents) {
    expect((new Host)->parseMachineId($contents))->toBeNull();
})->with([
    'empty' => '',
    'not yet set on first boot' => "uninitialized\n",
    'too short' => "d66e4f3dd9e04e13b9b2abeee670935\n",
    'a uuid with dashes' => "d66e4f3d-d9e0-4e13-b9b2-abeee6709354\n",
]);

it('reads a machine id on this machine or gives null', function () {
    $machineId = (new Host)->machineId();

    expect($machineId === null || preg_match('/^[0-9a-f]{32}$/', $machineId) === 1)->toBeTrue();
});

it('parses the os name', function (string $contents, string $osName) {
    expect((new Host)->parseOsName($contents))->toBe($osName);
})->with([
    'double quoted' => ["NAME=\"Ubuntu\"\nPRETTY_NAME=\"Ubuntu 24.04.1 LTS\"\nVERSION_ID=\"24.04\"\n", 'Ubuntu 24.04.1 LTS'],
    'single quoted' => ["PRETTY_NAME='Debian GNU/Linux 12 (bookworm)'\n", 'Debian GNU/Linux 12 (bookworm)'],
    'bare' => ["ID=alpine\nPRETTY_NAME=Alpine\n", 'Alpine'],
    'escaped quote' => ["PRETTY_NAME=\"Acme \\\"Edge\\\" 1.0\"\n", 'Acme "Edge" 1.0'],
    'padded, with a carriage return' => ["PRETTY_NAME=\"  Rocky Linux 9.4 (Blue Onyx)  \"\r\n", 'Rocky Linux 9.4 (Blue Onyx)'],
]);

it('cuts the os name to 100 characters', function () {
    $osName = (new Host)->parseOsName('PRETTY_NAME="'.str_repeat('a', 150).'"');

    expect($osName)->toBe(str_repeat('a', Host::MAX_NAME_LENGTH));
});

it('gives no os name without a pretty name', function (string $contents) {
    expect((new Host)->parseOsName($contents))->toBeNull();
})->with([
    'empty file' => '',
    'missing PRETTY_NAME' => "NAME=\"Ubuntu\"\nVERSION_ID=\"24.04\"\n",
    'empty PRETTY_NAME' => "PRETTY_NAME=\"\"\n",
    'only in a comment' => "# PRETTY_NAME=\"Ubuntu\"\n",
]);

it('reads the os name on this machine or gives null', function () {
    $osName = (new Host)->osName();

    expect($osName === null || ($osName !== '' && mb_strlen($osName) <= Host::MAX_NAME_LENGTH))->toBeTrue();
});

it('reads the kernel release of this machine', function () {
    expect((new Host)->kernel())->toBe(php_uname('r') === '' ? null : mb_substr(php_uname('r'), 0, Host::MAX_NAME_LENGTH));
});

function dfBinary(): ?string
{
    return (new Host)->executable('df');
}

it('parses the uptime in whole seconds', function (string $contents, ?int $uptime) {
    expect((new Host)->parseUptime($contents))->toBe($uptime);
})->with([
    'with fractions' => ["3542791.87 13987654.12\n", 3542791],
    'just booted' => ["0.42 1.37\n", 0],
    'whole seconds' => ['350 700', 350],
    'empty' => ['', null],
    'not a number' => ["uptime\n", null],
]);

it('reads the uptime of this machine or gives null', function () {
    $uptime = (new Host)->uptime();

    expect($uptime === null || $uptime >= 0)->toBeTrue();
});

it('tells whether a debian like system waits for a reboot', function (bool $markerExists) {
    $osRelease = "PRETTY_NAME=\"Ubuntu 24.04.1 LTS\"\nID=ubuntu\nID_LIKE=debian\n";

    expect((new Host)->parseRebootRequired($osRelease, true, $markerExists))->toBe($markerExists);
})->with([
    'marker present' => true,
    'marker absent' => false,
]);

it('does not know about a reboot when /var/run cannot be read', function () {
    expect((new Host)->parseRebootRequired("ID=debian\n", false, false))->toBeNull();
});

it('does not know about a reboot on a system unlike debian', function (string $osRelease) {
    expect((new Host)->parseRebootRequired($osRelease, true, false))->toBeNull()
        ->and((new Host)->parseRebootRequired($osRelease, true, true))->toBeNull();
})->with([
    'fedora' => "ID=fedora\nPRETTY_NAME=\"Fedora Linux 40\"\n",
    'rocky, like rhel' => "ID=\"rocky\"\nID_LIKE=\"rhel centos fedora\"\n",
    'no os-release (macOS)' => '',
    'debian only in the name' => "NAME=\"Debian GNU/Linux\"\nID=notdebian\n",
]);

it('recognises systems like debian', function (string $osRelease) {
    expect((new Host)->isDebianLike($osRelease))->toBeTrue();
})->with([
    'debian' => "ID=debian\n",
    'ubuntu' => "ID=ubuntu\nID_LIKE=debian\n",
    'mint, quoted list' => "ID=linuxmint\nID_LIKE=\"ubuntu debian\"\n",
    'raspbian' => "ID=raspbian\nID_LIKE=debian\n",
    'single quoted' => "ID='pop'\nID_LIKE='ubuntu debian'\n",
]);

it('lists the packages that asked for a reboot once each', function () {
    $contents = "linux-image-6.8.0-49-generic\nlibc6\n  libc6  \n\nlinux-base\r\nlinux-image-6.8.0-49-generic\n";

    expect((new Host)->parseRebootPackages($contents))->toBe(['linux-image-6.8.0-49-generic', 'libc6', 'linux-base']);
});

it('keeps at most 50 packages of at most 100 characters', function () {
    $lines = array_map(fn (int $number): string => "package-{$number}", range(1, 80));
    $lines[0] = str_repeat('a', 150);

    $packages = (new Host)->parseRebootPackages(implode("\n", $lines));

    expect($packages)->toHaveCount(Host::MAX_REBOOT_PACKAGES)
        ->and($packages[0])->toBe(str_repeat('a', Host::MAX_NAME_LENGTH))
        ->and($packages[49])->toBe('package-50');
});

it('counts packages that differ only past 100 characters once', function () {
    $prefix = str_repeat('a', 100);

    expect((new Host)->parseRebootPackages("{$prefix}-one\n{$prefix}-two\n"))->toBe([$prefix]);
});

it('gives an empty list for an empty package file', function () {
    expect((new Host)->parseRebootPackages(''))->toBe([]);
});

it('parses the updates update-notifier counted', function (string $contents, array $updates) {
    expect((new Host)->parseUpdates($contents))->toBe($updates);
})->with([
    'ubuntu 22.04 and later' => [<<<'TEXT'

        Expanded Security Maintenance for Applications is not enabled.

        14 updates can be applied immediately.
        6 of these updates are standard security updates.
        To see these additional updates run: apt list --upgradable

        5 additional security updates can be applied with ESM Apps.
        Learn more about enabling ESM Apps service at https://ubuntu.com/esm

        TEXT, ['pending' => 14, 'security' => 6]],
    'before ubuntu 22.04' => [<<<'TEXT'

        14 packages can be updated.
        6 updates are security updates.

        TEXT, ['pending' => 14, 'security' => 6]],
    'one of each' => [<<<'TEXT'
        1 update can be applied immediately.
        1 of these updates is a standard security update.
        TEXT, ['pending' => 1, 'security' => 1]],
    'ubuntu 20.04' => ["0 updates can be installed immediately.\n0 of these updates are security updates.\n", ['pending' => 0, 'security' => 0]],
    'ubuntu pro, one line per source' => [<<<'TEXT'

        14 updates can be applied immediately.
        3 of these updates are ESM Infra security updates.
        2 of these updates are ESM Apps security updates.
        1 of these updates is a standard security update.

        TEXT, ['pending' => 14, 'security' => 6]],
    'esm upsell before ubuntu 22.04' => ["4 packages can be updated.\n1 update is a security update.\n\nEnable UA Infra: ESM to receive 18 additional security updates.\n", ['pending' => 4, 'security' => 1]],
    'only the pending line' => ["\n3 updates can be applied immediately.\nTo see these additional updates run: apt list --upgradable\n", ['pending' => 3, 'security' => 0]],
    'only esm updates' => ["0 updates can be applied immediately.\n\n2 additional security updates can be applied with ESM Infra.\n", ['pending' => 0, 'security' => 0]],
]);

it('gives no update counts for text it cannot read', function (string $contents) {
    expect((new Host)->parseUpdates($contents))->toBeNull();
})->with([
    'empty' => '',
    'german' => "\n14 Aktualisierungen können sofort angewendet werden.\n6 dieser Aktualisierungen sind Standard-Sicherheitsaktualisierungen.\n",
    'only a security line' => "6 updates are security updates.\n",
]);

it('reads the upgradable packages apt lists, marking those from a security pocket', function () {
    $output = <<<'TXT'
        WARNING: apt does not have a stable CLI interface. Use with caution in scripts.

        Listing...
        libssl3t64/noble-updates,noble-security 3.0.13-0ubuntu3.5 amd64 [upgradable from: 3.0.13-0ubuntu3.4]
        nginx/noble-updates 1.24.0-2ubuntu7.2 all [upgradable from: 1.24.0-2ubuntu7.1]
        TXT;

    expect((new Host)->parseUpgradable($output))->toBe([
        ['name' => 'libssl3t64', 'version' => '3.0.13-0ubuntu3.5', 'security' => true],
        ['name' => 'nginx', 'version' => '1.24.0-2ubuntu7.2', 'security' => false],
    ]);
});

it('counts every upgradable package apt lists, Debian\'s security suite too, and names at most 500', function () {
    $lines = ['Listing...', 'libssl3t64/stable-security 3.5.1-1+deb13u1 amd64 [upgradable from: 3.5.1-1]'];

    for ($i = 1; $i <= Host::MAX_UPDATE_PACKAGES; $i++) {
        $lines[] = "package-{$i}/stable 1.0-{$i} amd64 [upgradable from: 1.0-0]";
    }

    $summary = (new Host)->parseUpgradableSummary(implode("\n", $lines));

    expect($summary['pending'])->toBe(Host::MAX_UPDATE_PACKAGES + 1)
        ->and($summary['security'])->toBe(1)
        ->and($summary['packages'])->toHaveCount(Host::MAX_UPDATE_PACKAGES)
        ->and($summary['packages'][0])->toBe(['name' => 'libssl3t64', 'version' => '3.5.1-1+deb13u1', 'security' => true]);
});

it('names an ECS task\'s fleet by its cluster and service, else its task family', function () {
    $host = new Host;

    expect($host->parseEcsTask(['Cluster' => 'arn:aws:ecs:eu-west-1:123456789012:cluster/prod', 'ServiceName' => 'sproutmoney-web', 'Family' => 'sproutmoney']))->toBe('ecs:prod/sproutmoney-web')
        ->and($host->parseEcsTask(['Cluster' => 'prod', 'Family' => 'sproutmoney-migrate']))->toBe('ecs:prod/sproutmoney-migrate')
        ->and($host->parseEcsTask(['Family' => 'sproutmoney']))->toBeNull();
});

it('asks the ECS task metadata endpoint for the fleet, and is no fleet off ECS', function () {
    Http::fake(['http://169.254.170.2/v4/abc/task' => Http::response(['Cluster' => 'arn:aws:ecs:eu-west-1:1:cluster/prod', 'ServiceName' => 'web', 'Family' => 'app'])]);

    expect(withEnv([Host::ECS_METADATA_VARIABLE => null], fn () => (new Host)->fleet()))->toBeNull()
        ->and(withEnv([Host::ECS_METADATA_VARIABLE => 'http://169.254.170.2/v4/abc'], fn () => (new Host)->fleet()))->toBe('ecs:prod/web');
});

it('names a Kubernetes pod\'s fleet by its namespace and Deployment, so every new pod is the same server', function () {
    $host = new Host;

    expect($host->parseKubernetesPod('app-bm4d8k6z-shockapp-cron-58bb9784cb-fxgbk', "bm4d8k6z\n"))->toBe('k8s:bm4d8k6z/app-bm4d8k6z-shockapp-cron')
        ->and($host->parseKubernetesPod('app-bm4d8k6z-shockapp-cron-7799747f4b-crbcz', 'bm4d8k6z'))->toBe('k8s:bm4d8k6z/app-bm4d8k6z-shockapp-cron')
        ->and($host->parseKubernetesPod('app-bm4d8k6z-shockapp-6945c7bd54-94dkv', 'bm4d8k6z'))->toBe('k8s:bm4d8k6z/app-bm4d8k6z-shockapp')
        ->and($host->parseKubernetesPod('web-5d8f7b9c6-x2k4p', null))->toBe('k8s:web');
});

it('names the fleet of a pod whose generated name Kubernetes cut to 63 characters', function () {
    expect((new Host)->parseKubernetesPod('app-bm4d8k6z-shockapp-daemon-horizon-worker-regular-5775f95d8w2', 'app-bm4d8k6z'))
        ->toBe('k8s:app-bm4d8k6z/app-bm4d8k6z-shockapp-daemon-horizon-worker-regular')
        ->and((new Host)->parseKubernetesPod('app-bm4d8k6z-shockapp-daemon-horizon-worker-regular-5775f9x2k4p', 'app-bm4d8k6z'))
        ->toBe('k8s:app-bm4d8k6z/app-bm4d8k6z-shockapp-daemon-horizon-worker-regular')
        // Cut right after the whole ten character hash: its dash went, so the last segment is 15 long.
        ->and((new Host)->parseKubernetesPod('app-bm4d8k6z-shockapp-daemon-horizon-worker-ocr-5b9f4c7ff8cj2cn', 'app-bm4d8k6z'))
        ->toBe('k8s:app-bm4d8k6z/app-bm4d8k6z-shockapp-daemon-horizon-worker-ocr');
});

it('leaves a pod whose name is stable or chosen by hand out of any fleet', function (string $hostname) {
    expect((new Host)->parseKubernetesPod($hostname, 'shop'))->toBeNull();
})->with([
    'a StatefulSet pod' => 'web-0',
    'a pod named by hand' => 'debug-shell',
    'a word where the hash goes' => 'shop-web-images-x2k4p',
    'a long name not cut by Kubernetes' => 'shop-web-images-and-a-very-long-name-of-a-pod-made-by-hand-x2kp',
    'a long word where the hash goes' => 'app-bm4d8k6z-shockapp-daemon-horizon-worker-regular-everythings',
]);

it('knows it runs in Kubernetes by the variable every pod gets', function () {
    $outsideKubernetes = @is_file(Host::KUBERNETES_NAMESPACE_FILE);

    expect(withEnv([Host::KUBERNETES_VARIABLE => '10.96.0.1'], fn () => (new Host)->inKubernetes()))->toBeTrue()
        ->and(withEnv([Host::KUBERNETES_VARIABLE => null], fn () => (new Host)->inKubernetes()))->toBe($outsideKubernetes);
});

it('takes the fleet the app sets over the one it finds', function () {
    config()->set('pingpong-agent.fleet', '  swarm:shop_web  ');

    expect(withEnv([Host::ECS_METADATA_VARIABLE => 'http://169.254.170.2/v4/abc'], fn () => (new Host)->fleet()))->toBe('swarm:shop_web');

    Http::assertNothingSent();
});

it('knows whether it may write to a socket, and when there is none', function () {
    $path = tempnam(sys_get_temp_dir(), 'pingpong-sock-');

    try {
        chmod($path, 0600);

        expect((new Host)->socketWritable($path))->toBeTrue()
            ->and((new Host)->socketWritable('/nonexistent/supervisor.sock'))->toBeNull();
    } finally {
        unlink($path);
    }
});

it('reads files matching a pattern, sorted', function () {
    $directory = sys_get_temp_dir().'/pingpong-conf-'.uniqid();
    mkdir($directory);
    file_put_contents("{$directory}/b.conf", '[program:b]');
    file_put_contents("{$directory}/a.conf", '[program:a]');
    file_put_contents("{$directory}/c.ini", '');

    try {
        expect((new Host)->files("{$directory}/*.conf"))->toBe(["{$directory}/a.conf", "{$directory}/b.conf"])
            ->and((new Host)->contents("{$directory}/a.conf"))->toBe('[program:a]')
            ->and((new Host)->contents("{$directory}/missing.conf"))->toBeNull()
            ->and((new Host)->files('/nonexistent/*.conf'))->toBe([]);
    } finally {
        array_map(unlink(...), glob("{$directory}/*"));
        rmdir($directory);
    }
});

it('resolves a path, or gives null when it does not exist', function () {
    expect((new Host)->realpath(sys_get_temp_dir().'/.'))->toBe(realpath(sys_get_temp_dir()))
        ->and((new Host)->realpath('/nonexistent/app'))->toBeNull();
});
