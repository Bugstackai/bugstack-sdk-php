# Bugstack PHP SDK

Reports your PHP application's errors to [Bugstack](https://bugstack.ai),
which finds the cause in your repository and opens a pull request with the fix.

```sh
composer require bugstack/bugstack
```

No dependencies; PHP 8.1 or later (tested on 8.2, 8.3 and 8.4). Set
`BUGSTACK_API_KEY` in the environment.

## Laravel

Nothing to add: the service provider is discovered on install. It reports every
exception Laravel's own handler reports, so what Laravel leaves out (404s,
validation, authentication, anything in `dontReport`) is left out too.

Options go in `config/services.php` (each falls back to its environment
variable):

```php
'bugstack' => [
    'api_key' => env('BUGSTACK_API_KEY'),
    'release' => env('GIT_SHA'),
],
```

## Slim, Mezzio and other PSR-15 apps

```php
use Bugstack\Bugstack;
use Bugstack\Psr15\BugstackMiddleware;

Bugstack::init();

$app = AppFactory::create();
$app->add(new BugstackMiddleware());   // inside the error middleware, after routing
$app->addRoutingMiddleware();
$app->addErrorMiddleware(false, true, true);
```

Slim runs the middleware added last first, so adding it before
`addRoutingMiddleware()` puts it after routing (the route is known) and inside
the error middleware (the exception passes through it). A request is reported
at shutdown, and only if its response ended with a 5xx, with the route template
that matched (`/api/orders/{id}`), which Bugstack uses to find the code that
handled it. An exception your error handler answers with a 4xx is not reported.
In Mezzio the route is read from the `RouteResult`; for another framework pass
a callable: `new BugstackMiddleware(fn ($request) => '/api/orders/{id}')`.

## Any PHP application

```php
use Bugstack\Bugstack;
use Bugstack\RequestInfo;

Bugstack::init([
    'api_key' => getenv('BUGSTACK_API_KEY'),
    'release' => getenv('GIT_SHA'),
]);

try {
    handle($request);
} catch (\Throwable $e) {
    // The route TEMPLATE, never the URL: one bug, not one per id.
    Bugstack::captureException($e, new RequestInfo('/api/orders/{id}', 'GET'));
    throw $e;
}
```

Uncaught exceptions and fatal errors are reported on their own once
initialized (an exception handler you had before keeps running).

| Option | Default | |
|---|---|---|
| `api_key` | `BUGSTACK_API_KEY` | Without a key nothing is sent and the app runs as before. |
| `environment` | `BUGSTACK_ENVIRONMENT`, else `production` | |
| `release` | `BUGSTACK_RELEASE` | The deployed version, e.g. a git SHA. |
| `endpoint` | `BUGSTACK_ENDPOINT`, else Bugstack's | |
| `enabled` | `true` | |
| `capture_unhandled` | `true` | Uncaught exceptions and fatal errors. |
| `before_send` | none | `fn (Event $e): ?Event`: change an event, or return null to drop it. |
| `timeout` | `2.0` | Seconds per send. |
| `debug` | `false` | Log what is sent, and why anything is dropped, to the error log. |

## How it sends

A web request's errors are sent when the script ends, after the response's
final status is known; on the command line they are sent at once. Each event
carries the message, the exception's class, the stack trace, and the route,
method and status, POSTed with your key in the `X-BugStack-API-Key` header
(curl when loaded, else PHP's HTTP streams). The stack trace is PHP's own
layout without argument values, which PHP prints by default in development
and in its Docker images and which can carry passwords or personal data. A
5xx, a 429 or a network error is retried once; a 4xx is not. Nothing it does
throws into your application.

## License

Apache-2.0. See [LICENSE](LICENSE) and [NOTICE](NOTICE).
