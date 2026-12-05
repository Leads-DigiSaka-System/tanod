<?php

namespace Tests\Unit;

use App\Services\TractorServiceAreaEstimator;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TractorServiceAreaEstimatorTest extends TestCase
{
    #[Test]
    public function continuous_field_passes_count_each_quarter_hectare_cell_once(): void
    {
        $points = $this->track($this->fieldPasses());
        $secondVisit = $this->track($this->fieldPasses(), offset: 3600, segment: 1);
        $estimate = (new TractorServiceAreaEstimator)->estimate([...$points, ...$secondVisit]);

        $this->assertTrue($estimate['available']);
        $this->assertSame(0.5, $estimate['hectares']);
        $this->assertSame(0.25, $estimate['cellHectares']);
        $this->assertCount(2, $estimate['cells']);

        $bounds = array_column($estimate['cells'], 'bounds');
        $this->assertLessThan(14.49975, min(array_column($bounds, 'south')));
        $this->assertGreaterThan(14.50017, max(array_column($bounds, 'north')));
        $this->assertLessThan(120.99975, min(array_column($bounds, 'west')));
        $this->assertGreaterThan(121.00000, max(array_column($bounds, 'east')));
    }

    #[Test]
    public function short_narrow_field_passes_can_populate_one_quarter_hectare_cell(): void
    {
        $path = [[0, 0], [0, 16], [3.5, 16], [3.5, 0], [7, 0], [7, 16]];

        $estimate = (new TractorServiceAreaEstimator)->estimate($this->track($path));

        $this->assertSame(0.25, $estimate['hectares']);
        $this->assertCount(1, $estimate['cells']);
    }

    #[Test]
    public function densely_sampled_movement_still_counts_when_single_steps_are_small(): void
    {
        $points = $this->track($this->fieldPasses(), sampleMetres: 2);

        $this->assertSame(0.5, (new TractorServiceAreaEstimator)->estimate($points)['hectares']);
    }

    #[Test]
    public function slightly_curved_and_staggered_passes_can_count(): void
    {
        $path = [
            [0, 0], [-2, 22], [1, 39], [4, 56],
            [13, 58], [11, 43], [10, 22], [9, 8],
            [21, 11], [19, 24], [19, 39], [22, 57],
        ];

        $this->assertSame(0.5, (new TractorServiceAreaEstimator)->estimate($this->track($path))['hectares']);
    }

    #[Test]
    public function connecting_travel_between_two_worked_patches_does_not_add_cells(): void
    {
        $path = [
            [0, -160],
            ...$this->fieldPasses(),
            ...$this->fieldPasses(east: 330),
        ];
        $estimate = (new TractorServiceAreaEstimator)->estimate($this->track($path));

        $this->assertSame(1.0, $estimate['hectares']);
        $columns = array_unique(array_column(array_column($estimate['cells'], 'bounds'), 'west'));
        $this->assertCount(2, $columns);
        $this->assertGreaterThan(0.002, max($columns) - min($columns));
    }

    #[Test]
    public function passes_can_cross_cell_boundaries_without_breaking_field_work(): void
    {
        $estimator = new TractorServiceAreaEstimator;
        $crossing = $estimator->estimate($this->track($this->fieldPasses(length: 140)));
        $smallOverlap = $estimator->estimate($this->track($this->fieldPasses(length: 85)));

        $this->assertSame(1.0, $crossing['hectares']);
        $this->assertSame(0.5, $smallOverlap['hectares']);
    }

    #[Test]
    public function parked_drift_road_bends_retraces_and_a_single_turnaround_do_not_count(): void
    {
        $paths = [
            'parked jitter' => [[0, 0], [5, 5], [0, 9], [8, 2], [0, 0], [6, 8], [0, 0]],
            'road bend' => [[0, 0], [0, 55], [52, 55], [53, 0]],
            'two-lane retrace' => [[0, 0], [0, 54], [9, 54], [9, 0], [0, 0], [0, 54], [9, 54], [9, 0]],
            'single U-turn' => array_slice($this->fieldPasses(), 0, 4),
        ];
        $estimator = new TractorServiceAreaEstimator;

        foreach ($paths as $description => $path) {
            $estimate = $estimator->estimate($this->track($path));
            $this->assertTrue($estimate['available'], $description);
            $this->assertSame(0.0, $estimate['hectares'], $description);
        }

        $fast = array_map(fn (array $point): array => [...$point, 'speed' => 18], $this->track($this->fieldPasses()));
        $this->assertSame(0.0, $estimator->estimate($fast)['hectares']);
    }

    #[Test]
    public function passes_do_not_combine_across_reporting_gaps_or_track_segments(): void
    {
        $points = $this->track($this->fieldPasses(), sampleMetres: 60);
        $splitSegments = array_map(fn (array $point, int $index): array => [
            ...$point, 'segment' => $index < 4 ? 0 : 1,
        ], $points, array_keys($points));
        $reportingGap = array_map(fn (array $point, int $index): array => [
            ...$point, 'gpsTime' => gmdate(DATE_ATOM, strtotime($point['gpsTime']) + ($index < 4 ? 0 : 180)),
        ], $points, array_keys($points));
        $estimator = new TractorServiceAreaEstimator;

        $this->assertSame(0.0, $estimator->estimate($splitSegments)['hectares']);
        $this->assertSame(0.0, $estimator->estimate($reportingGap)['hectares']);
    }

    #[Test]
    public function low_accuracy_positions_and_long_sampling_intervals_are_not_work_evidence(): void
    {
        $points = $this->track($this->fieldPasses());
        $lbs = array_map(fn (array $point): array => [...$point, 'positionType' => '2'], $points);
        $sparse = array_map(fn (array $point, int $index): array => [
            ...$point, 'gpsTime' => gmdate(DATE_ATOM, strtotime($point['gpsTime']) + $index * 180),
        ], $points, array_keys($points));
        $estimator = new TractorServiceAreaEstimator;

        $this->assertSame(['available' => false, 'hectares' => 0.0, 'cellHectares' => 0.25, 'cells' => []], $estimator->estimate($lbs));
        $this->assertSame(['available' => false, 'hectares' => 0.0, 'cellHectares' => 0.25, 'cells' => []], $estimator->estimate($sparse));
    }

    #[Test]
    public function the_rice_mask_counts_moving_fixes_inside_mapped_cells_without_a_speed_gate(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'tanod-rice-');
        file_put_contents($path, gzdecode(file_get_contents(base_path('staging/rice-mask.sqlite.gz'))));
        config(['jimi.service_area.rice_mask' => $path]);

        try {
            $points = array_map(fn (int $step): array => [
                'lat' => 12.13830,
                'lng' => 123.28260 + 0.00007 * $step,
                'gpsTime' => gmdate(DATE_ATOM, 1700000000 + 2 * $step),
                'positionType' => 'GPS',
                'segment' => 0,
                'speed' => 18,
            ], [0, 1, 2]);
            $estimator = new TractorServiceAreaEstimator;
            $estimate = $estimator->estimate($points);

            $this->assertTrue($estimate['riceMaskApplied']);
            $this->assertTrue($estimate['available']);
            $this->assertGreaterThan(0.20, $estimate['hectares']);
            $this->assertCount(1, $estimate['cells']);

            $outside = array_map(fn (array $point): array => [...$point, 'lng' => $point['lng'] + 10], $points);
            $parked = array_map(fn (array $point): array => [...$point, 'lng' => $points[0]['lng']], $points);
            $interrupted = $points;
            $interrupted[2]['gpsTime'] = gmdate(DATE_ATOM, 1700000300);

            $this->assertSame(0.0, $estimator->estimate($outside)['hectares']);
            $this->assertSame(0.0, $estimator->estimate($parked)['hectares']);
            $this->assertSame(0.0, $estimator->estimate($interrupted)['hectares']);
        } finally {
            unset($estimator);
            unlink($path);
        }
    }

    private function fieldPasses(int $east = 0, int $length = 54): array
    {
        return [
            [$east, 0], [$east, $length],
            [$east + 9, $length], [$east + 9, 0],
            [$east + 18, 0], [$east + 18, $length],
            [$east + 27, $length], [$east + 27, 0],
        ];
    }

    private function track(array $path, int $sampleMetres = 18, int $offset = 0, int $segment = 0): array
    {
        $time = strtotime('2026-07-22 00:00:00 UTC') + $offset;
        [$east, $north] = $path[0];
        $points = [$this->trackPoint($east, $north, $time, $segment)];

        foreach (array_slice($path, 1) as [$nextEast, $nextNorth]) {
            $distance = hypot($nextEast - $east, $nextNorth - $north);
            $steps = max(1, (int) ceil($distance / $sampleMetres));

            for ($step = 1; $step <= $steps; $step++) {
                $time += max(1, (int) round($distance / $steps));
                $fraction = $step / $steps;
                $points[] = $this->trackPoint(
                    $east + ($nextEast - $east) * $fraction,
                    $north + ($nextNorth - $north) * $fraction,
                    $time,
                    $segment,
                );
            }

            $east = $nextEast;
            $north = $nextNorth;
        }

        return $points;
    }

    private function trackPoint(float $east, float $north, int $time, int $segment): array
    {
        return [
            'lat' => 14.49975 + $north / 110660,
            'lng' => 120.99975 + $east / 107800,
            'speed' => 3.6,
            'gpsTime' => gmdate(DATE_ATOM, $time),
            'positionType' => '1',
            'segment' => $segment,
        ];
    }
}
