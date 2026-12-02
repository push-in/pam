<?php

declare(strict_types=1);

namespace Tests;

final class ApplicationTest extends TestCase
{
    public function test_ping_endpoint(): void
    {
        $this->getJson('/api/ping')
            ->assertOk()
            ->assertJsonPath('message', 'pong');
    }
}
