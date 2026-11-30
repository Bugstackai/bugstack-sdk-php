<?php
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Bugstack;

/**
 * The request an error happened in. `route` is the route TEMPLATE the framework
 * matched (`/api/orders/{id}`), never the URL: Bugstack uses it to find the code
 * that handled the request, and a URL with ids in it would split one bug into many.
 */
final class RequestInfo
{
    public function __construct(
        public readonly ?string $route,
        public readonly ?string $method,
        public readonly ?int $statusCode = null,
    ) {
    }
}
