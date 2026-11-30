<?php
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Bugstack\Laravel;

use Bugstack\Bugstack;
use Bugstack\RequestInfo;
use Illuminate\Support\ServiceProvider;

/**
 * Laravel (auto-discovered). Starts the SDK from `config('services.bugstack')` or
 * the BUGSTACK_* environment variables, and reports every exception Laravel's own
 * handler reports: what `dontReport` and Laravel's defaults leave out (404s,
 * validation, authentication, ...) is left out here too. A request's error carries
 * the route URI Laravel matched, never the URL.
 */
final class BugstackServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $config = (array) $this->app['config']->get('services.bugstack', []);
        Bugstack::init($config + [
            'framework' => 'laravel',
            'framework_version' => \method_exists($this->app, 'version') ? (string) $this->app->version() : '',
        ]);
        if (!Bugstack::isEnabled()) {
            return;
        }

        $handler = $this->app->make(\Illuminate\Contracts\Debug\ExceptionHandler::class);
        if (\method_exists($handler, 'reportable')) {
            $handler->reportable(function (\Throwable $e): void {
                Bugstack::captureException($e, $this->requestInfo());
            });
        }
    }

    private function requestInfo(): ?RequestInfo
    {
        if ($this->app->runningInConsole() || !$this->app->bound('request')) {
            return null;
        }
        $request = $this->app['request'];
        $route = $request->route();
        $uri = \is_object($route) && \method_exists($route, 'uri') ? (string) $route->uri() : null;
        if ($uri !== null && ($uri === '' || $uri[0] !== '/')) {
            $uri = '/' . $uri;
        }
        return new RequestInfo($uri, $request->getMethod(), 500);
    }
}
