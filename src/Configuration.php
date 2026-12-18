<?php

namespace KobaltDigital\PingPong;

use InvalidArgumentException;

class Configuration
{
    /**
     * Both names start with the same settings. If the host app changes one at
     * runtime, read that value. A Waakr override wins when it changes both.
     */
    public static function agentPath(string $option): string
    {
        $current = "waakr-agent.{$option}";
        $original = "pingpong-agent.{$option}";
        $initial = config("waakr-agent-initial.{$option}");

        return config($current) === $initial && config($original) !== $initial ? $original : $current;
    }

    public static function nullableString(string $key): ?string
    {
        $value = config($key);

        if ($value !== null && ! is_string($value)) {
            throw new InvalidArgumentException("Configuration value for key [{$key}] must be a string or null.");
        }

        return $value;
    }
}
