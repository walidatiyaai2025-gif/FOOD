<?php

namespace Tests\Unit;

use App\Services\Arkan\ArkanReferenceSync;
use PHPUnit\Framework\TestCase;

class ArkanReferenceSnapshotGateTest extends TestCase
{
    public function test_exact_complete_source_snapshot_is_accepted(): void
    {
        $this->assertTrue(ArkanReferenceSync::isCompleteSnapshot(5000, 5000, 5000));
        $this->assertTrue(ArkanReferenceSync::isCompleteSnapshot(0, 0, 0));
    }

    public function test_prior_extra_or_deleted_source_rows_cannot_authorize_import(): void
    {
        $this->assertFalse(ArkanReferenceSync::isCompleteSnapshot(100, 100, 101));
        $this->assertFalse(ArkanReferenceSync::isCompleteSnapshot(100, 100, 99));
        $this->assertFalse(ArkanReferenceSync::isCompleteSnapshot(0, 0, 1));
    }

    public function test_partial_scan_never_authorizes_import_even_when_staging_has_prior_rows(): void
    {
        $this->assertFalse(ArkanReferenceSync::isCompleteSnapshot(100, 75, 100));
        $this->assertFalse(ArkanReferenceSync::isCompleteSnapshot(100, 101, 100));
        $this->assertFalse(ArkanReferenceSync::isCompleteSnapshot(-1, -1, -1));
    }
}
