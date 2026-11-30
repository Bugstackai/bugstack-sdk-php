<?php

declare(strict_types=1);

namespace Bugstack\Tests;

use Bugstack\Bugstack;
use Bugstack\Psr15\BugstackMiddleware;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpNotFoundException;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

final class SlimMiddlewareTest extends TestCase
{
    private Recording $sent;
    private int $finalStatus = 0;

    protected function setUp(): void
    {
        $this->sent = new Recording();
        $status = &$this->finalStatus;
        Bugstack::init([
            'api_key' => 'bsk_test',
            'transport' => $this->sent,
            'send_at_once' => false,
            'capture_unhandled' => false,
            'framework' => 'slim',
            // The status the server sent; here, the response the app answered.
            'response_status' => static function () use (&$status) {
                return $status;
            },
        ]);
    }

    protected function tearDown(): void
    {
        Bugstack::close();
    }

    private function handle(string $path): ResponseInterface
    {
        $app = AppFactory::create();
        $app->get('/api/orders/{id}/total', static function () {
            $order = null;
            return $order->total();
        });
        $app->get('/api/orders/{id}/missing', static function (ServerRequestInterface $request) {
            throw new HttpNotFoundException($request, 'no such order');
        });
        $app->add(new BugstackMiddleware());
        $app->addRoutingMiddleware();
        $app->addErrorMiddleware(false, false, false);
        $response = $app->handle((new ServerRequestFactory())->createServerRequest('GET', $path));
        $this->finalStatus = $response->getStatusCode();
        return $response;
    }

    public function testReportsAFailedRequestWithTheRouteTemplate(): void
    {
        self::assertSame(500, $this->handle('/api/orders/A-17/total')->getStatusCode());
        Bugstack::flush();
        self::assertCount(1, $this->sent->sent);
        $p = $this->sent->last();
        self::assertSame('Error', $p['error']['name']);
        self::assertSame('/api/orders/{id}/total', $p['request']['route']);
        self::assertSame('GET', $p['request']['method']);
        self::assertSame(500, $p['request']['statusCode']);
        self::assertSame('slim', $p['environment']['framework']);
        self::assertStringNotContainsString('A-17', $this->sent->sent[0]);
    }

    public function testDoesNotReportWhatTheAppAnsweredWithA4xx(): void
    {
        self::assertSame(404, $this->handle('/api/orders/7/missing')->getStatusCode());
        self::assertSame(404, $this->handle('/no/such/route')->getStatusCode());
        Bugstack::flush();
        self::assertSame([], $this->sent->sent);
    }
}
