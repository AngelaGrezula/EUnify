<?php
namespace App\Services;

/**
 * Server-side distance computation.
 *
 * The client sends raw coordinates ONLY. It never computes or reports a
 * distance, because a modified client could simply claim "I am 12 m away".
 */
class GeofenceService
{
    private const EARTH_RADIUS_METERS = 6_371_000;

    /**
     * Great-circle distance between two points, in metres.
     *
     * Straight-line (Euclidean) distance is wrong on a sphere, so we use the
     * haversine formula:
     *   a = sin^2(dLat/2) + cos(lat1)*cos(lat2)*sin^2(dLon/2)
     *   c = 2 * atan2(sqrt(a), sqrt(1-a))
     *   d = R * c
     */
    public function haversineMeters(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $phi1 = deg2rad($lat1);
        $phi2 = deg2rad($lat2);
        $dPhi = deg2rad($lat2 - $lat1);
        $dLam = deg2rad($lon2 - $lon1);

        $a = sin($dPhi / 2) ** 2 + cos($phi1) * cos($phi2) * sin($dLam / 2) ** 2;
        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

        return self::EARTH_RADIUS_METERS * $c;
    }

    /** Pass when distance is within radius + GPS drift tolerance. */
    public function isWithin(float $distanceMeters, float $effectiveRadiusMeters): bool
    {
        return $distanceMeters <= $effectiveRadiusMeters;
    }
}
