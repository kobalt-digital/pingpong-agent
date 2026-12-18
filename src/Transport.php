<?php

namespace KobaltDigital\PingPong;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use KobaltDigital\PingPong\Delivery\Attempt;
use KobaltDigital\PingPong\Delivery\Connectivity;
use KobaltDigital\PingPong\Delivery\Failure;
use KobaltDigital\PingPong\Delivery\Outcome;
use Psr\Http\Message\RequestInterface;
use Throwable;

class Transport
{
    public const SCHEMA = 1;

    public const TIMEOUT_SECONDS = 5;

    private const CONNECT_TIMEOUT_SECONDS = 2;

    public const MAX_REDIRECTS = 3;

    public function __construct(
        private Application $app,
        private Connectivity $connectivity,
        private Host $host,
    ) {}

    /**
     * The one place that decides whether the Agent talks to Waakr at all:
     * not without a key, not when disabled, and never from the host app's
     * unit tests, which would otherwise report to the real Monitor.
     */
    public function shouldSend(): bool
    {
        if (! config(Configuration::agentPath('enabled'))) {
            return false;
        }

        if (blank(config(Configuration::agentPath('key')))) {
            return false;
        }

        return ! $this->app->runningUnitTests();
    }

    /**
     * Never throws: Waakr being down must not break the host app.
     *
     * @param  array<string, mixed>  $payload
     */
    public function send(string $path, array $payload): bool
    {
        return $this->deliver($path, $payload) !== null;
    }

    /**
     * Like send, but hands back Waakr's answer when it was delivered, for
     * the callers that read it. Null when it was not.
     *
     * @param  array<string, mixed>  $payload
     */
    public function deliver(string $path, array $payload): ?Response
    {
        return $this->attempt($path, $payload)->response;
    }

    /**
     * Like send, but tells a request that may land later (Waakr out of
     * reach, failing or rate limiting) from one it refused. Every request
     * that does not reach Waakr counts towards the next tick's
     * connectivity report.
     *
     * @param  array<string, mixed>  $payload
     */
    public function attempt(string $path, array $payload): Attempt
    {
        if (! $this->shouldSend()) {
            return new Attempt(Outcome::SKIPPED);
        }

        $startedAt = hrtime(true);

        try {
            $endpoint = rtrim(config()->string(Configuration::agentPath('endpoint')), '/');
            $key = config()->string(Configuration::agentPath('key'));

            $response = Http::baseUrl($endpoint)
                ->withToken($key)
                ->acceptJson()
                ->timeout(self::TIMEOUT_SECONDS)
                ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                ->retry(2, 0, fn (Throwable $exception, PendingRequest $request): bool => $this->retryDnsFailure($exception, $request, $startedAt), throw: false)
                ->withOptions(['allow_redirects' => [
                    'max' => self::MAX_REDIRECTS,
                    'strict' => true,
                    'track_redirects' => true,
                ]])
                ->withRequestMiddleware(fn (RequestInterface $request) => $this->keepKeyOnEndpointHost($request, $endpoint, $key))
                ->post($path, [
                    'schema' => self::SCHEMA,
                    'server' => Server::name(),
                    'machine_id' => $this->host->machineId(),
                    'os_name' => $this->host->osName(),
                    'kernel' => $this->host->kernel(),
                    'fleet' => $this->host->fleet(),
                    ...$payload,
                ]);
        } catch (Throwable $exception) {
            Log::warning("Waakr Agent could not reach Waakr at {$path}.", [
                'exception' => $exception->getMessage(),
            ]);

            return $this->undelivered(Failure::fromException($exception));
        }

        $this->warnWhenRedirected($path, $response);

        return $this->judge($path, $response);
    }

    /** Retry resolver failures once within the original request budget. */
    private function retryDnsFailure(Throwable $exception, PendingRequest $request, int $startedAt): bool
    {
        if (! $exception instanceof ConnectionException) {
            return false;
        }

        if (! str_contains($exception->getMessage(), 'cURL error 6:') && ! str_contains($exception->getMessage(), 'Resolving timed out')) {
            return false;
        }

        $remainingSeconds = self::TIMEOUT_SECONDS - (hrtime(true) - $startedAt) / 1_000_000_000;

        if ($remainingSeconds <= 0) {
            return false;
        }

        $request->timeout($remainingSeconds)
            ->connectTimeout(min(self::CONNECT_TIMEOUT_SECONDS, $remainingSeconds));

        return true;
    }

    /**
     * Guzzle drops the key on a cross-origin redirect, and http to https is
     * one. The key goes back on only while the redirect stays on the
     * configured host, so it never follows a redirect elsewhere.
     */
    private function keepKeyOnEndpointHost(RequestInterface $request, string $endpoint, string $key): RequestInterface
    {
        if ($request->hasHeader('Authorization') || $request->getUri()->getHost() !== parse_url($endpoint, PHP_URL_HOST)) {
            return $request;
        }

        return $request->withHeader('Authorization', "Bearer {$key}");
    }

    /**
     * Redirects are followed in strict mode so the POST survives a 301 or 302,
     * but the endpoint is still wrong, so say which URL to configure.
     */
    private function warnWhenRedirected(string $path, Response $response): void
    {
        $history = $response->toPsrResponse()->getHeader('X-Guzzle-Redirect-History');

        if ($history === []) {
            return;
        }

        $finalUrl = end($history);
        $suffix = '/'.ltrim($path, '/');

        if (str_ends_with($finalUrl, $suffix)) {
            $finalUrl = substr($finalUrl, 0, -strlen($suffix));
        }

        Log::warning("Waakr endpoint redirected to {$finalUrl}; set WAAKR_ENDPOINT to that URL (usually https).", [
            'path' => $path,
            'redirects' => count($history),
        ]);
    }

    private function judge(string $path, Response $response): Attempt
    {
        if ($response->status() === 429) {
            Log::info("Waakr Agent was rate limited at {$path}, skipping.", [
                'retry_after' => $response->header('Retry-After'),
            ]);

            return $this->undelivered(Failure::fromResponse($response));
        }

        if ($response->serverError()) {
            Log::warning("Waakr failed to handle the Agent at {$path}.", [
                'status' => $response->status(),
            ]);

            return $this->undelivered(Failure::fromResponse($response));
        }

        if ($response->failed()) {
            Log::warning("Waakr rejected the Agent at {$path}.", [
                'status' => $response->status(),
            ]);

            return new Attempt(Outcome::REJECTED);
        }

        return new Attempt(Outcome::DELIVERED, $response);
    }

    /**
     * An exception from outside the HTTP client, such as a malformed
     * configuration, says nothing about Waakr and will not pass on a
     * second try either.
     */
    private function undelivered(?Failure $failure): Attempt
    {
        if ($failure === null) {
            return new Attempt(Outcome::REJECTED);
        }

        $this->connectivity->recordFailure($failure);

        return new Attempt(Outcome::UNDELIVERED);
    }
}
