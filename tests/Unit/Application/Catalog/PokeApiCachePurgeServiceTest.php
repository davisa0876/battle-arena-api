<?php

namespace Tests\Unit\Application\Catalog;

use App\Application\Catalog\PokeApiCachePurgeService;
use Illuminate\Support\Facades\Redis;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PokeApiCachePurgeServiceTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    #[Test]
    public function test_dry_run_counts_pokeapi_keys_without_deleting(): void
    {
        $redis = Mockery::mock();
        $redis->shouldReceive('scan')
            ->once()
            ->andReturn([
                '0',
                [
                    'battle-arena:laravel:cache:pokeapi:pokemon:1',
                    'battle-arena:laravel:cache:session:abc',
                    'battle-arena:laravel:cache:pokeapi:move:Tackle',
                ],
            ]);
        $redis->shouldReceive('command')->never();
        $redis->shouldReceive('del')->never();

        Redis::shouldReceive('connection')->once()->with('cache')->andReturn($redis);

        $result = app(PokeApiCachePurgeService::class)->purge(dryRun: true);

        $this->assertTrue($result['dry_run']);
        $this->assertSame(3, $result['scanned']);
        $this->assertSame(2, $result['matched']);
        $this->assertSame(0, $result['deleted']);
        $this->assertSame('*pokeapi:*', $result['pattern']);
    }

    #[Test]
    public function test_execute_deletes_only_matched_keys_in_batches(): void
    {
        $redis = Mockery::mock();
        $redis->shouldReceive('scan')
            ->once()
            ->andReturn([
                '0',
                [
                    'cache:pokeapi:pokemon:1',
                    'cache:pokeapi:pokemon:2',
                    'cache:rate-limit:x',
                ],
            ]);
        $redis->shouldReceive('command')
            ->once()
            ->with('unlink', ['cache:pokeapi:pokemon:1', 'cache:pokeapi:pokemon:2'])
            ->andReturn(2);

        Redis::shouldReceive('connection')->once()->with('cache')->andReturn($redis);

        $result = app(PokeApiCachePurgeService::class)->purge(
            dryRun: false,
            deleteBatch: 100,
        );

        $this->assertFalse($result['dry_run']);
        $this->assertSame(2, $result['matched']);
        $this->assertSame(2, $result['deleted']);
    }
}
