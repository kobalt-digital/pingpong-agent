<?php

use KobaltDigital\PingPong\Machine\Agent;
use Symfony\Component\Process\Process;

/*
 * The phar install.sh and self-update download is the one committed in
 * machine/dist, so it has to hold the code as it is now. Rebuild it with
 * `php -d phar.readonly=0 machine/build.php`.
 */

$root = dirname(__DIR__, 3);
$phar = "{$root}/machine/dist/pingpong-machine.phar";

it('holds the current machine agent', function () use ($root, $phar) {
    $sources = ['src/Host.php' => "{$root}/src/Host.php"];

    foreach (glob("{$root}/machine/src/*.php") as $file) {
        $sources['machine/'.basename($file)] = $file;
    }

    $archive = new Phar($phar);

    foreach ($sources as $name => $file) {
        expect(isset($archive[$name]))->toBeTrue("{$name} is missing from the phar; rebuild it.")
            ->and(file_get_contents($archive[$name]->getPathname()))->toBe(file_get_contents($file), "{$name} in the phar is out of date; rebuild it.");
    }

    expect(trim(explode(' ', file_get_contents("{$phar}.sha256"))[0]))->toBe(hash_file('sha256', $phar));
});

it('runs on its own, without Composer', function () use ($phar) {
    exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($phar).' version', $output, $exit);

    expect($exit)->toBe(0)
        ->and($output)->toBe([Agent::VERSION]);
});

it('installs once per user and keeps an existing installation on its original paths', function (bool $existing) use ($root): void {
    $home = storage_path('installer');
    $name = $existing ? 'pingpong-machine' : 'waakr-machine';
    $file = "{$home}/.config/{$name}/config.json";
    $dist = "{$home}/dist";
    mkdir($dist, 0700, true);
    if ($existing) {
        mkdir(dirname($file), 0700, true);
        file_put_contents($file, '{}');
    }

    $binary = "{$name}.phar";
    file_put_contents("{$dist}/{$binary}", '<?php if ($argv[1] === "version") { echo "1.13.0"; }');
    file_put_contents("{$dist}/{$binary}.sha256", hash_file('sha256', "{$dist}/{$binary}")."  {$binary}\n");
    file_put_contents("{$home}/cron", "@daily backup\n");

    $install = <<<'BASH'
        id() { echo 1000; }
        curl() { cp "${2#file://}" "$4"; }
        crontab() {
            if [ "$1" = -l ]; then cat "$HOME/cron"; else cat > "$HOME/cron.new"; mv "$HOME/cron.new" "$HOME/cron"; fi
        }
        source "$0"
        BASH;

    $prefix = $existing ? 'PINGPONG' : 'WAAKR';
    $process = new Process([
        'env', '-i', 'PATH=/usr/bin:/bin', "HOME={$home}",
        "{$prefix}_DIST=file://{$dist}",
        "{$prefix}_PHP=".PHP_BINARY,
        "{$prefix}_URL=https://api.example",
        "{$prefix}_KEY=test-key",
        'bash', '-c', $install, "{$root}/machine/install.sh",
    ]);
    $process->mustRun();
    $process->mustRun();

    $cron = file_get_contents("{$home}/cron");
    expect(json_decode(file_get_contents($file), true))->toBe(['url' => 'https://api.example', 'key' => 'test-key'])
        ->and($cron)->toContain('@daily backup', "{$name}.phar tick", "{$name}.phar self-update")
        ->and(substr_count($cron, '.phar tick'))->toBe(1)
        ->and(substr_count($cron, '.phar self-update'))->toBe(1);
})->with(['new' => false, 'existing' => true]);
