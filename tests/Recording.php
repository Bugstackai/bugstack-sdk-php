<?php

declare(strict_types=1);

namespace Bugstack\Tests;

use Bugstack\Transport;

final class Recording implements Transport
{
    /** @var list<string> */
    public array $sent = [];
    public int $calls = 0;

    /** @param list<int> $statuses */
    public function __construct(public array $statuses = [202])
    {
    }

    public function send(string $json): int
    {
        $n = $this->calls++;
        $this->sent[] = $json;
        return $this->statuses[\min($n, \count($this->statuses) - 1)];
    }

    /** @return array<string, mixed> */
    public function last(): array
    {
        return \json_decode($this->sent[\count($this->sent) - 1], true, 512, JSON_THROW_ON_ERROR);
    }
}
