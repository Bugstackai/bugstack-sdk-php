<?php
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Bugstack;

/**
 * Sends one JSON payload and answers the HTTP status (0 when nothing answered).
 * The SDK's own is HttpTransport; a test can pass its own as the `transport` option.
 */
interface Transport
{
    public function send(string $json): int;
}
