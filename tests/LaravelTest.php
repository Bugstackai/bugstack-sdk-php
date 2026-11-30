<?php

declare(strict_types=1);

namespace Bugstack\Tests;

use Bugstack\Bugstack;
use Bugstack\Laravel\BugstackServiceProvider;
use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\TestCase;

final class LaravelTest extends TestCase
{
    private static Recording $sent;

    protected function getPackageProviders($app): array
    {
        return [BugstackServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        self::$sent = new Recording();
        $app['config']->set('services.bugstack', [
            'api_key' => 'bsk_test',
            'transport' => self::$sent,
            'send_at_once' => false,
            'capture_unhandled' => false,
            'environment' => 'test',
        ]);
    }

    protected function defineRoutes($router): void
    {
        Route::get('/api/orders/{id}/total', static function (string $id) {
            $order = null;
            return $order->total();
        });
        Route::get('/api/orders/{id}/missing', static function (string $id) {
            abort(404, 'no order ' . $id);
        });
    }

    protected function tearDown(): void
    {
        Bugstack::close();
        parent::tearDown();
    }

    public function testReportsWhatLaravelReportsWithTheFrameworkAndEnvironment(): void
    {
        $this->get('/api/orders/A-17/total')->assertStatus(500);
        Bugstack::flush();
        self::assertCount(1, self::$sent->sent);
        $p = self::$sent->last();
        self::assertSame('Error', $p['error']['name']);
        self::assertSame('laravel', $p['environment']['framework']);
        self::assertSame('test', $p['environment']['environment']);
        self::assertStringContainsString('Call to a member function total() on null', $p['error']['message']);
        self::assertStringNotContainsString('A-17', self::$sent->sent[0]);
    }

    public function testDoesNotReportWhatLaravelLeavesOut(): void
    {
        $this->get('/api/orders/7/missing')->assertStatus(404);
        $this->get('/no/such/route')->assertStatus(404);
        Bugstack::flush();
        self::assertSame([], self::$sent->sent);
    }
}
