<?php
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Bugstack;

/**
 * Builds events and sends them. A web request's events are sent at shutdown, once
 * the response's final status is known; on the command line they are sent at once.
 * Never throws into the application: every failure is dropped (and logged when
 * `debug` is on).
 *
 * @internal Use the Bugstack facade.
 */
final class Client
{
    public const MAX_STACK = 128000;
    public const MAX_MESSAGE = 16000;
    private const MAX_ATTEMPTS = 2;

    public readonly ?string $apiKey;
    public readonly string $endpoint;
    public readonly string $environment;
    public readonly ?string $release;
    public readonly bool $enabled;
    public readonly bool $debug;
    public readonly bool $captureUnhandled;
    private readonly float $timeout;
    private readonly int $maxQueue;
    private readonly int $dedupWindow;
    /** @var (callable(Event): ?Event)|null */
    private $beforeSend;
    private readonly Transport $transport;
    private readonly string $framework;
    private readonly string $frameworkVersion;
    /** @var callable(): (int|false) */
    private $status;
    private readonly bool $sendAtOnce;

    /** @var list<array{event: Event, onlyIf5xx: bool}> */
    private array $queue = [];
    /** @var array<string, float> */
    private array $lastSent = [];

    /**
     * @param array<string, mixed> $options See README.md; every key has a default.
     * @param array<string, string|false>|null $env For tests; defaults to getenv().
     */
    public function __construct(array $options = [], ?array $env = null)
    {
        $get = static function (string $name) use ($env): ?string {
            $v = $env === null ? \getenv($name) : ($env[$name] ?? false);
            return \is_string($v) && \trim($v) !== '' ? \trim($v) : null;
        };
        $str = static fn ($v): ?string => \is_string($v) && \trim($v) !== '' ? \trim($v) : null;

        $this->apiKey = $str($options['api_key'] ?? null) ?? $get('BUGSTACK_API_KEY');
        $this->endpoint = $str($options['endpoint'] ?? null) ?? $get('BUGSTACK_ENDPOINT') ?? Bugstack::DEFAULT_ENDPOINT;
        $this->environment = $str($options['environment'] ?? null) ?? $get('BUGSTACK_ENVIRONMENT') ?? 'production';
        $this->release = $str($options['release'] ?? null) ?? $get('BUGSTACK_RELEASE');
        $this->enabled = ($options['enabled'] ?? true) !== false && $this->apiKey !== null;
        $this->debug = (bool) ($options['debug'] ?? false);
        $this->captureUnhandled = ($options['capture_unhandled'] ?? true) !== false;
        $this->timeout = (float) ($options['timeout'] ?? 2.0);
        $this->maxQueue = \max(1, (int) ($options['max_queue'] ?? 20));
        $this->dedupWindow = \max(0, (int) ($options['dedup_window'] ?? 60));
        $this->beforeSend = $options['before_send'] ?? null;
        $this->transport = $options['transport'] ?? new HttpTransport($this->endpoint, $this->apiKey ?? '', $this->timeout);
        $this->framework = (string) ($options['framework'] ?? '');
        $this->frameworkVersion = (string) ($options['framework_version'] ?? '');
        $this->status = $options['response_status'] ?? static fn () => \http_response_code();
        $this->sendAtOnce = (bool) ($options['send_at_once'] ?? (\PHP_SAPI === 'cli' || \PHP_SAPI === 'phpdbg'));
    }

    /**
     * Report one error. With `$onlyIf5xx`, it is held until shutdown and sent only if
     * the response then has a 5xx status (or no status is known).
     */
    public function capture(\Throwable $error, ?RequestInfo $request = null, bool $onlyIf5xx = false): bool
    {
        if (!$this->enabled) {
            return false;
        }
        try {
            $type = \get_class($error);
            $key = $type . '|' . $error->getFile() . ':' . $error->getLine();
            $now = \microtime(true);
            if (isset($this->lastSent[$key]) && $now - $this->lastSent[$key] < $this->dedupWindow) {
                $this->log("dropped a repeat of {$type} inside the dedup window");
                return false;
            }
            $message = $error->getMessage() === '' ? $type : $error->getMessage();
            $event = new Event(
                $type,
                self::cap($message, self::MAX_MESSAGE),
                self::cap(self::stackText($error), self::MAX_STACK),
                $request,
                \gmdate('Y-m-d\TH:i:s\Z', (int) $now),
            );
            if ($this->release !== null) {
                $event->metadata['release'] = $this->release;
            }
            if ($this->beforeSend !== null) {
                $event = ($this->beforeSend)($event);
                if ($event === null) {
                    $this->log("before_send dropped {$type}");
                    return false;
                }
            }
            if (\count($this->queue) >= $this->maxQueue) {
                $this->log("queue full ({$this->maxQueue}); dropped {$type}");
                return false;
            }
            $this->lastSent[$key] = $now;
            $this->queue[] = ['event' => $event, 'onlyIf5xx' => $onlyIf5xx];
            if ($this->sendAtOnce && !$onlyIf5xx) {
                $this->flush();
            }
            return true;
        } catch (\Throwable $e) {
            $this->log('could not capture: ' . \get_class($e) . ': ' . $e->getMessage());
            return false;
        }
    }

    /** Send everything queued now. An event held for a 5xx is sent only if the response is one. */
    public function flush(): void
    {
        $queue = $this->queue;
        $this->queue = [];
        foreach ($queue as $item) {
            try {
                $event = $item['event'];
                if ($item['onlyIf5xx']) {
                    $status = ($this->status)();
                    if (\is_int($status) && $status > 0 && $status < 500) {
                        $this->log("not sent: the response answered {$status}");
                        continue;
                    }
                    if (\is_int($status) && $status >= 500 && $event->request !== null) {
                        $event = $this->withStatus($event, $status);
                    }
                }
                $this->send(\json_encode($this->payload($event), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR));
            } catch (\Throwable $e) {
                $this->log('could not send: ' . $e->getMessage());
            }
        }
    }

    /** @return array<string, mixed> */
    public function payload(Event $event): array
    {
        $body = [
            'apiKey' => $this->apiKey,
            'error' => [
                'message' => $event->message,
                'name' => $event->exceptionType,
                'errorType' => $event->exceptionType,
                // No `file` / `function`: ingest turns them into one line-less frame that
                // then stands in for the whole stack. The text names every frame.
                'stackTrace' => $event->stackTrace,
            ],
            'environment' => [
                'language' => 'php',
                'languageVersion' => \PHP_VERSION,
                'framework' => $this->framework,
                'frameworkVersion' => $this->frameworkVersion,
                'os' => \PHP_OS_FAMILY,
                'sdkVersion' => Bugstack::VERSION,
                'environment' => $this->environment,
            ],
            'timestamp' => $event->timestamp,
        ];
        if ($event->request !== null) {
            $r = $event->request;
            $body['request'] = \array_filter(
                ['route' => $r->route, 'method' => $r->method, 'statusCode' => $r->statusCode],
                static fn ($v) => $v !== null,
            );
        }
        if ($event->metadata !== []) {
            $body['metadata'] = $event->metadata;
        }
        return $body;
    }

    private function withStatus(Event $event, int $status): Event
    {
        $copy = new Event(
            $event->exceptionType,
            $event->message,
            $event->stackTrace,
            new RequestInfo($event->request?->route, $event->request?->method, $status),
            $event->timestamp,
        );
        $copy->metadata = $event->metadata;
        return $copy;
    }

    private function send(string $json): void
    {
        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            try {
                $status = $this->transport->send($json);
            } catch (\Throwable $e) {
                $this->log("attempt {$attempt} failed: " . $e->getMessage());
                $status = 0;
            }
            if ($status >= 200 && $status < 300) {
                $this->log("sent ({$status})");
                return;
            }
            if ($status >= 400 && $status < 500 && $status !== 429) {
                // A 4xx is the server refusing this event (a bad key, a bad payload): retrying cannot help.
                $this->log("refused ({$status}); not retried");
                return;
            }
            $this->log("attempt {$attempt} answered {$status}");
            if ($attempt < self::MAX_ATTEMPTS) {
                \usleep(200000);
            }
        }
    }

    /**
     * The exception as PHP prints it, WITHOUT argument values. `(string) $e` includes
     * each frame's arguments unless zend.exception_ignore_args is on (it is off in
     * PHP's development settings and the official Docker images), and arguments
     * carry passwords, tokens and personal data. The layout is PHP's own: the
     * throw site, then `#n file(line): Class->method()`, and each previous
     * exception after it.
     */
    public static function stackText(\Throwable $error): string
    {
        $parts = [];
        $seen = [];
        for ($e = $error; $e !== null && !isset($seen[\spl_object_id($e)]); $e = $e->getPrevious()) {
            $seen[\spl_object_id($e)] = true;
            $lines = [\get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine(), 'Stack trace:'];
            $i = 0;
            foreach ($e->getTrace() as $frame) {
                $where = isset($frame['file']) ? $frame['file'] . '(' . ($frame['line'] ?? 0) . ')' : '[internal function]';
                $fn = ($frame['class'] ?? '') . ($frame['type'] ?? '') . ($frame['function'] ?? '');
                $lines[] = '#' . $i++ . ' ' . $where . ': ' . $fn . '()';
            }
            $lines[] = '#' . $i . ' {main}';
            $parts[] = ($parts === [] ? '' : 'Previous: ') . \implode("\n", $lines);
        }
        return \implode("\n\n", $parts);
    }

    private static function cap(string $s, int $max): string
    {
        return \strlen($s) <= $max ? $s : \substr($s, 0, $max);
    }

    private function log(string $message): void
    {
        if ($this->debug) {
            \error_log('[bugstack] ' . $message);
        }
    }
}
