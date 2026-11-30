<?php
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Bugstack;

/**
 * One error as it will be sent. A `beforeSend` hook receives it and may change the
 * message or metadata, or return null to drop it.
 */
final class Event
{
    /** @var array<string, mixed> Extra key/value pairs sent with the event. */
    public array $metadata = [];

    /**
     * @param string $exceptionType The exception's class, e.g. `TypeError`.
     * @param string $stackTrace The exception as PHP prints it (`(string) $e`), previous exceptions included.
     */
    public function __construct(
        public readonly string $exceptionType,
        public string $message,
        public readonly string $stackTrace,
        public readonly ?RequestInfo $request,
        public readonly string $timestamp,
    ) {
    }
}
