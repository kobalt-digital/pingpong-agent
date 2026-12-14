<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use KobaltDigital\PingPong\Actions\CollectSignals;
use KobaltDigital\PingPong\Contracts\Collector;
use KobaltDigital\PingPong\Contracts\MachineSignal;
use KobaltDigital\PingPong\Host;

it('reports invalid signal configuration without breaking the tick', function () {
    config()->set('pingpong-agent.signals', 'invalid');
    Log::spy();

    expect(app(CollectSignals::class)->execute())->toBe([]);

    Log::shouldHaveReceived('warning')->once();
});

it('skips invalid collector entries while keeping valid signals', function () {
    config()->set('pingpong-agent.signals', [42, stdClass::class, 'MissingCollector', AlwaysOne::class]);
    Log::spy();

    expect(app(CollectSignals::class)->execute())->toBe(['one' => ['value' => 1]]);

    Log::shouldHaveReceived('warning')->times(3);
});

it('reports an invalid container binding without losing other signals', function () {
    config()->set('pingpong-agent.signals', [AlwaysOne::class, AlwaysNull::class]);
    app()->bind(AlwaysNull::class, fn () => new stdClass);
    Log::spy();

    expect(app(CollectSignals::class)->execute())->toBe(['one' => ['value' => 1]]);

    Log::shouldHaveReceived('warning')->once();
});

it('leaves the machine out on a machine of its own, where the machine agent reads it', function () {
    config()->set('pingpong-agent.signals', [AlwaysOne::class, MachineLoad::class]);

    expect(withEnv([Host::ECS_METADATA_VARIABLE => null], fn () => app(CollectSignals::class)->execute()))
        ->toBe(['one' => ['value' => 1]]);
});

it('still reads the machine inside an ECS task, which cannot run the machine agent', function () {
    config()->set('pingpong-agent.signals', [AlwaysOne::class, MachineLoad::class]);

    expect(withEnv([Host::ECS_METADATA_VARIABLE => 'http://169.254.170.2/v4/abc'], fn () => app(CollectSignals::class)->execute()))
        ->toBe(['one' => ['value' => 1], 'load' => ['1m' => 0.5]]);
});

it('leaves the machine out in a Kubernetes pod, whose node other apps share', function () {
    config()->set('pingpong-agent.signals', [AlwaysOne::class, MachineLoad::class]);

    expect(withEnv([Host::ECS_METADATA_VARIABLE => null, Host::KUBERNETES_VARIABLE => '10.96.0.1'], fn () => app(CollectSignals::class)->execute()))
        ->toBe(['one' => ['value' => 1]]);
});

class MachineLoad implements MachineSignal
{
    public function name(): string
    {
        return 'load';
    }

    public function collect(): ?array
    {
        return ['1m' => 0.5];
    }
}

class AlwaysOne implements Collector
{
    public function name(): string
    {
        return 'one';
    }

    public function collect(): ?array
    {
        return ['value' => 1];
    }
}

class AlwaysNull implements Collector
{
    public function name(): string
    {
        return 'nothing';
    }

    public function collect(): ?array
    {
        return null;
    }
}

class AlwaysThrows implements Collector
{
    public function name(): string
    {
        return 'broken';
    }

    public function collect(): ?array
    {
        throw new RuntimeException('disk on fire');
    }
}

class NameThrows implements Collector
{
    public function name(): string
    {
        throw new RuntimeException('no name');
    }

    public function collect(): ?array
    {
        return ['value' => 1];
    }
}

it('collects every configured collector by name', function () {
    config()->set('pingpong-agent.signals', [AlwaysOne::class]);

    expect(app(CollectSignals::class)->execute())->toBe(['one' => ['value' => 1]]);
});

it('omits a collector that returns null', function () {
    config()->set('pingpong-agent.signals', [AlwaysOne::class, AlwaysNull::class]);

    expect(app(CollectSignals::class)->execute())->toBe(['one' => ['value' => 1]]);
});

it('logs and skips a collector that throws, keeping the others', function () {
    config()->set('pingpong-agent.signals', [AlwaysThrows::class, AlwaysOne::class]);

    Log::shouldReceive('warning')
        ->once()
        ->withArgs(fn (string $message, array $context) => str_contains($message, AlwaysThrows::class)
            && $context['exception'] === 'disk on fire');

    expect(app(CollectSignals::class)->execute())->toBe(['one' => ['value' => 1]]);
});

it('logs and skips a collector whose name throws', function () {
    config()->set('pingpong-agent.signals', [NameThrows::class, AlwaysOne::class]);

    Log::shouldReceive('warning')
        ->once()
        ->withArgs(fn (string $message, array $context) => str_contains($message, NameThrows::class)
            && $context['exception'] === 'no name');

    expect(app(CollectSignals::class)->execute())->toBe(['one' => ['value' => 1]]);
});

it('sends signals as an empty object when nothing was collected', function () {
    config()->set('pingpong-agent.key', 'pp_agent_test');
    config()->set('pingpong-agent.signals', [AlwaysNull::class]);

    Http::fake(['https://pingpong.kobaltdigital.nl/api/agent/tick' => Http::response()]);

    $this->artisan('pingpong:ping')->assertSuccessful();

    Http::assertSent(fn (Request $request) => str_contains($request->body(), '"signals":{}'));
});

it('sends collected signals in the tick', function () {
    config()->set('pingpong-agent.key', 'pp_agent_test');
    config()->set('pingpong-agent.signals', [AlwaysOne::class]);

    Http::fake(['https://pingpong.kobaltdigital.nl/api/agent/tick' => Http::response()]);

    $this->artisan('pingpong:ping')->assertSuccessful();

    Http::assertSent(fn (Request $request) => $request->data()['signals'] === ['one' => ['value' => 1]]);
});
