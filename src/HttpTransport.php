<?php
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Bugstack;

/** POSTs a payload to the ingest endpoint with the project's API key: curl when loaded, else PHP's HTTP streams. */
final class HttpTransport implements Transport
{
    public function __construct(
        private readonly string $endpoint,
        private readonly string $apiKey,
        private readonly float $timeout,
    ) {
    }

    public function send(string $json): int
    {
        $headers = [
            'Content-Type: application/json',
            'X-BugStack-API-Key: ' . $this->apiKey,
            'X-BugStack-SDK-Version: ' . Bugstack::VERSION,
            'User-Agent: bugstack-php/' . Bugstack::VERSION,
        ];
        if (\extension_loaded('curl')) {
            $ch = \curl_init($this->endpoint);
            \curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $json,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT_MS => (int) ($this->timeout * 1000),
                CURLOPT_TIMEOUT_MS => (int) ($this->timeout * 1000),
            ]);
            \curl_exec($ch);
            $status = (int) \curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            \curl_close($ch);
            return $status;
        }
        $context = \stream_context_create(['http' => [
            'method' => 'POST',
            'header' => \implode("\r\n", $headers),
            'content' => $json,
            'timeout' => $this->timeout,
            'ignore_errors' => true,
        ]]);
        $http_response_header = [];
        @\file_get_contents($this->endpoint, false, $context);
        foreach ($http_response_header as $line) {
            if (\preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                $status = (int) $m[1];
            }
        }
        return $status ?? 0;
    }
}
