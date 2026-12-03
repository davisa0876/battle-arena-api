<?php

namespace Tests\Support;

use Illuminate\Contracts\Redis\Factory;
use Illuminate\Redis\Connections\Connection;
use Mockery;

/**
 * Accepts realtime publications without a Redis server.
 */
trait FakesRealtimeRedis
{
    protected function fakeRedisPublish(): void
    {
        $client = new class
        {
            public function set(string $key, string $value, string $ex, int $ttl, string $nx): string
            {
                return 'OK';
            }

            public function publish(string $channel, string $message): int
            {
                return 1;
            }
        };

        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('client')->andReturn($client);
        $factory = Mockery::mock(Factory::class);
        $factory->shouldReceive('connection')->andReturn($connection);
        $this->app->instance('redis', $factory);
        $this->app->instance(Factory::class, $factory);
    }
}
