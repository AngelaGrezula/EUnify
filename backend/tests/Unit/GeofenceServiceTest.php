<?php
namespace Tests\Unit;

use App\Services\GeofenceService;
use PHPUnit\Framework\TestCase;

/**
 * WHITE-BOX unit tests for the Haversine calculation.
 * These are the tests the manuscript's testing objective commits to.
 * They need no database and no HTTP request - that is exactly why the
 * business rule lives in a service class rather than a controller.
 */
class GeofenceServiceTest extends TestCase
{
    private GeofenceService $geo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->geo = new GeofenceService();
    }

    public function test_distance_between_identical_points_is_zero(): void
    {
        $this->assertEqualsWithDelta(
            0.0, $this->geo->haversineMeters(13.9314, 121.6173, 13.9314, 121.6173), 0.01
        );
    }

    /** One degree of latitude is about 111 km anywhere on Earth. */
    public function test_one_degree_of_latitude_is_about_111km(): void
    {
        $d = $this->geo->haversineMeters(13.0, 121.0, 14.0, 121.0);
        $this->assertEqualsWithDelta(111_195, $d, 500);
    }

    /** Known short distance: ~100 m north of a fixed point. */
    public function test_short_distance_is_accurate(): void
    {
        // 0.0008993 degrees of latitude is approximately 100 metres.
        $d = $this->geo->haversineMeters(13.9314, 121.6173, 13.9322993, 121.6173);
        $this->assertEqualsWithDelta(100, $d, 2);
    }

    public function test_within_radius_passes(): void
    {
        $this->assertTrue($this->geo->isWithin(40.0, 75.0));
    }

    public function test_exactly_at_boundary_passes(): void
    {
        // Boundary is inclusive: standing exactly on the line counts as inside.
        $this->assertTrue($this->geo->isWithin(75.0, 75.0));
    }

    public function test_outside_radius_fails(): void
    {
        $this->assertFalse($this->geo->isWithin(75.01, 75.0));
    }

    /**
     * The tolerance exists because consumer GPS drifts 15-25 m.
     * Someone 60 m away with a 50 m radius still passes once the default
     * 25 m tolerance is added (effective radius 75 m).
     */
    public function test_gps_tolerance_admits_realistic_drift(): void
    {
        $radius = 50; $tolerance = 25;
        $this->assertTrue($this->geo->isWithin(60.0, $radius + $tolerance));
        $this->assertFalse($this->geo->isWithin(90.0, $radius + $tolerance));
    }
}
