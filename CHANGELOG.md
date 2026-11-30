# Changelog

## 1.0.0

First release.

- `Bugstack::init`, `captureException` (with an optional request: route
  template, method, status), `captureRequestException`, `flush`, `close`;
  uncaught exceptions and fatal errors; `before_send`; dedup of the same error;
  a web request's errors sent at shutdown, the command line's at once; one
  retry on 5xx, 429 and network errors. No dependencies; PHP 8.1 or later.
- The stack trace is formatted without argument values.
- `Bugstack\Psr15\BugstackMiddleware` for Slim, Mezzio and any PSR-15 app:
  reports a request only if it ends in a 5xx, with the matched route template.
- Laravel: an auto-discovered service provider that reports what Laravel's
  exception handler reports.

Replaces the unreleased 0.1.0 work (`BugStack`), which is kept in this
repository's history.
