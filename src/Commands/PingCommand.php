<?php

namespace KobaltDigital\PingPong\Commands;

use Illuminate\Console\Command;
use KobaltDigital\PingPong\Actions\SendTick;
use KobaltDigital\PingPong\Transport;

class PingCommand extends Command
{
    protected $signature = 'waakr:ping';

    protected $aliases = ['pingpong:ping'];

    protected $description = 'Tell Waakr that the scheduler of this app is alive';

    /**
     * Always succeeds: a Waakr outage should not show up as a failing task
     * in the host app. Waakr notices the missing tick by itself.
     */
    public function handle(Transport $transport, SendTick $sendTick): int
    {
        if (! $transport->shouldSend()) {
            $this->components->warn('Waakr Agent is off (no key, disabled or running tests), nothing sent.');

            return self::SUCCESS;
        }

        $this->components->info('Sending tick to Waakr...');

        $sendTick->execute()
            ? $this->components->info('Tick delivered.')
            : $this->components->warn('Tick not delivered, see the log.');

        return self::SUCCESS;
    }
}
