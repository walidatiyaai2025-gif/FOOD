<?php

namespace Tests\Unit;

use App\Services\Arkan\ArkanCronFallbackPolicy;
use App\Services\Arkan\ArkanReadinessFingerprint;
use PHPUnit\Framework\TestCase;

class ArkanExecutionPolicyTest extends TestCase
{
    public function test_shared_hosting_policy_supports_bounded_cron_without_redis(): void
    {
        $decision = ArkanCronFallbackPolicy::decide([
            'queue_connection' => 'sync',
            'cache_store' => 'file',
            'redis_available' => false,
            'last_heartbeat_age_seconds' => 60,
        ]);

        $this->assertSame(ArkanCronFallbackPolicy::MODE_BOUNDED_CRON, $decision['mode']);
        $this->assertTrue($decision['can_dispatch']);
        $this->assertTrue($decision['ready']);
        $this->assertSame('file', $decision['atomic_lock_store']);
    }

    public function test_readiness_requires_dispatch_capability(): void
    {
        $environments = [
            ['queue_connection' => 'redis', 'redis_available' => false, 'cache_store' => 'file'],
            ['queue_connection' => 'database', 'jobs_table' => true, 'cache_store' => 'database', 'cache_locks_table' => false],
            ['queue_connection' => 'beanstalkd', 'cache_store' => 'file'],
            ['queue_connection' => 'sync', 'cache_store' => 'file', 'emergency_stop' => true],
        ];

        foreach ($environments as $environment) {
            $decision = ArkanCronFallbackPolicy::decide($environment);
            $this->assertFalse($decision['ready'] && ! $decision['can_dispatch']);
        }

        $stopped = ArkanCronFallbackPolicy::decide($environments[3]);
        $this->assertFalse($stopped['can_dispatch']);
        $this->assertContains('emergency_stop_active', $stopped['reasons']);
    }

    public function test_dispatch_route_matches_production_shared_hosting(): void
    {
        $this->assertNull(ArkanCronFallbackPolicy::route('sync', 90, false, false));
        $this->assertSame(ArkanCronFallbackPolicy::ROUTE_SYNC, ArkanCronFallbackPolicy::route('sync', 90, true, false));
        $this->assertNull(ArkanCronFallbackPolicy::route('redis', 90, false, false));
        $this->assertSame(ArkanCronFallbackPolicy::ROUTE_SYNC, ArkanCronFallbackPolicy::route('redis', 90, true, false));
        $this->assertSame(ArkanCronFallbackPolicy::ROUTE_REDIS, ArkanCronFallbackPolicy::route('redis', 300, false, false));
        $this->assertSame(ArkanCronFallbackPolicy::ROUTE_DATABASE, ArkanCronFallbackPolicy::route('database', 0, true, true));
        $this->assertNull(ArkanCronFallbackPolicy::route('database', 0, false, true));
    }

    public function test_unsupported_queue_connection_fails_closed_for_route_and_policy(): void
    {
        $this->assertNull(ArkanCronFallbackPolicy::route('beanstalkd', 0, true, true));
        $this->assertNull(ArkanCronFallbackPolicy::route('sqs', 900, true, true));

        $decision = ArkanCronFallbackPolicy::decide(['queue_connection' => 'beanstalkd', 'cache_store' => 'file']);
        $this->assertSame(ArkanCronFallbackPolicy::MODE_BLOCKED, $decision['mode']);
        $this->assertFalse($decision['can_dispatch']);
        $this->assertContains('unsupported_queue_connection', $decision['reasons']);
    }

    public function test_stale_heartbeat_blocks_readiness(): void
    {
        $decision = ArkanCronFallbackPolicy::decide([
            'queue_connection' => 'database',
            'jobs_table' => true,
            'cache_store' => 'file',
            'last_heartbeat_age_seconds' => 900,
        ]);

        $this->assertSame(ArkanCronFallbackPolicy::MODE_DATABASE_QUEUE_CRON, $decision['mode']);
        $this->assertSame('stale', $decision['heartbeat']);
        $this->assertFalse($decision['ready']);
    }

    public function test_connection_change_invalidates_readiness(): void
    {
        $settings = ['mode' => 'direct_sql', 'host' => 'sql.example', 'port' => 1433, 'database' => 'Foodex', 'username' => 'reader', 'password' => 'one'];
        $key = 'test-application-key';
        $recorded = ArkanReadinessFingerprint::of($settings, $key);

        $this->assertIsString($recorded);
        $this->assertSame(64, strlen($recorded));
        $this->assertFalse(ArkanReadinessFingerprint::isStale($recorded, $settings, $key));
        $this->assertTrue(ArkanReadinessFingerprint::isStale($recorded, ['host' => 'other.example'] + $settings, $key));
        $this->assertTrue(ArkanReadinessFingerprint::isStale($recorded, ['password' => 'two'] + $settings, $key));
        $this->assertTrue(ArkanReadinessFingerprint::isStale($recorded, ['token' => 'new-token'] + $settings, $key));
        $this->assertTrue(ArkanReadinessFingerprint::isStale($recorded, $settings, 'rotated-application-key'));
        $this->assertTrue(ArkanReadinessFingerprint::isStale($recorded, $settings, ''));
        $this->assertTrue(ArkanReadinessFingerprint::isStale(null, $settings, $key));
    }
}
