<?php
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Bugstack\Psr15;

use Bugstack\Bugstack;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Reports a request that fails, for Slim, Mezzio and any PSR-15 application.
 *
 * Add it INSIDE your error handling and after routing, so the exception passes
 * through it and the matched route is known. In Slim, add it before
 * `addRoutingMiddleware()` (Slim runs the middleware added last first):
 *
 *     $app->add(new BugstackMiddleware());
 *     $app->addRoutingMiddleware();
 *     $app->addErrorMiddleware(...);
 *
 * The exception goes on to your error handler unchanged. It is sent at shutdown,
 * and only if the response ended with a 5xx.
 */
final class BugstackMiddleware implements MiddlewareInterface
{
    /** @var (callable(ServerRequestInterface): ?string)|null */
    private $routeOf;

    /**
     * @param (callable(ServerRequestInterface): ?string)|null $routeOf The route template for a
     *        request, for a framework this middleware does not know (it knows Slim and Mezzio).
     */
    public function __construct(?callable $routeOf = null)
    {
        $this->routeOf = $routeOf;
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        try {
            return $handler->handle($request);
        } catch (\Throwable $e) {
            try {
                Bugstack::captureRequestException($e, $this->route($request), $request->getMethod());
            } catch (\Throwable) {
                // Reporting must never change the response.
            }
            throw $e;
        }
    }

    private function route(ServerRequestInterface $request): ?string
    {
        if ($this->routeOf !== null) {
            return ($this->routeOf)($request);
        }
        // Slim 4: the RouteContext attribute holds the matched Route.
        $slim = $request->getAttribute('__route__');
        if (\is_object($slim) && \method_exists($slim, 'getPattern')) {
            return self::slash((string) $slim->getPattern());
        }
        // Mezzio: a RouteResult with the matched Route.
        $mezzio = $request->getAttribute('Mezzio\Router\RouteResult');
        if (\is_object($mezzio) && \method_exists($mezzio, 'getMatchedRoute')) {
            $route = $mezzio->getMatchedRoute();
            if (\is_object($route) && \method_exists($route, 'getPath')) {
                return self::slash((string) $route->getPath());
            }
        }
        return null;
    }

    private static function slash(string $route): string
    {
        return $route !== '' && $route[0] !== '/' ? '/' . $route : $route;
    }
}
