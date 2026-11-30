<?php
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Bugstack;

/**
 * The SDK's entry point.
 *
 *     Bugstack::init(['api_key' => getenv('BUGSTACK_API_KEY')]);
 *     try { risky(); } catch (\Throwable $e) { Bugstack::captureException($e); throw $e; }
 *
 * Uncaught exceptions and fatal errors are reported on their own once initialized.
 * Every method is safe to call before init() or without an API key: it does nothing.
 */
final class Bugstack
{
    public const VERSION = '1.0.0';
    public const DEFAULT_ENDPOINT = 'https://dashboard.bugstack.ai/api/ingest/sdk';

    private static ?Client $client = null;
    private static bool $hooked = false;

    /** @param array<string, mixed> $options See README.md. Calling it again replaces the earlier settings. */
    public static function init(array $options = []): void
    {
        self::$client?->flush();
        self::$client = new Client($options);
        if (self::$client->enabled && !self::$hooked) {
            self::$hooked = true;
            self::hook();
        }
    }

    /** Report an error. True when it was queued (or, on the command line, sent). */
    public static function captureException(\Throwable $error, ?RequestInfo $request = null): bool
    {
        return self::$client !== null && self::$client->capture($error, $request);
    }

    /**
     * Report an error raised while handling a request, but only if the response ends
     * with a 5xx: an exception the application answers with a 4xx is not a bug report.
     * Integrations call this; it is sent at shutdown.
     */
    public static function captureRequestException(\Throwable $error, ?string $route, ?string $method): bool
    {
        return self::$client !== null && self::$client->capture($error, new RequestInfo($route, $method, 500), true);
    }

    /** Send what is queued now (it is sent at shutdown in any case). */
    public static function flush(): void
    {
        self::$client?->flush();
    }

    /** Send what is queued and stop. */
    public static function close(): void
    {
        self::$client?->flush();
        self::$client = null;
    }

    public static function isEnabled(): bool
    {
        return self::$client !== null && self::$client->enabled;
    }

    /** @internal For tests. */
    public static function client(): ?Client
    {
        return self::$client;
    }

    private static function hook(): void
    {
        $previous = \set_exception_handler(null);
        \set_exception_handler(static function (\Throwable $e) use ($previous): void {
            try {
                $c = self::$client;
                if ($c !== null && $c->captureUnhandled) {
                    $c->capture($e, null);
                    $c->flush();
                }
            } catch (\Throwable) {
                // Reporting must never change how the script ends.
            }
            if ($previous !== null) {
                $previous($e);
                return;
            }
            // What PHP does when no handler is set.
            if (!\headers_sent()) {
                \http_response_code(500);
            }
            \error_log('PHP Fatal error:  Uncaught ' . $e);
        });

        \register_shutdown_function(static function (): void {
            try {
                $c = self::$client;
                if ($c === null) {
                    return;
                }
                $last = \error_get_last();
                $fatal = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR;
                if ($c->captureUnhandled && $last !== null && ($last['type'] & $fatal) !== 0 && !\str_starts_with($last['message'], 'Uncaught ')) {
                    $c->capture(new \ErrorException($last['message'], 0, $last['type'], $last['file'], $last['line']), null);
                }
                $c->flush();
            } catch (\Throwable) {
                // Reporting must never change how the script ends.
            }
        });
    }
}
