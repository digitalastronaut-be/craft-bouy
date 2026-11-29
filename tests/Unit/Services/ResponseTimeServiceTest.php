<?php

use craft\helpers\DateTimeHelper;
use digitalastronaut\craftbouy\records\ResponseTimeBucket;
use digitalastronaut\craftbouy\services\ResponseTimeService;

/**
 * Every method tested here is private and reached via `ReflectionMethod` --
 * same technique core-seo-geo's own `RedirectsServiceTest` uses for
 * `RedirectsService::_isNoiseUri()`/`_bucketStart()`. All five are pure given
 * their arguments; everything else on this service touches `ResponseTimeBucket::find()`
 * or `Craft::$app->getDb()` and belongs in an integration suite instead.
 */
function invokeResponseTimeMethod(string $method, array $args) {
    return (new ReflectionMethod(ResponseTimeService::class, $method))->invokeArgs(new ResponseTimeService(), $args);
}

function percentile(array $binEdgesMs, array $histogram, int $totalCount, float $p): int {
    return invokeResponseTimeMethod('percentile', [$binEdgesMs, $histogram, $totalCount, $p]);
}

function resolutionFor(DateTime $start): int {
    return invokeResponseTimeMethod('resolutionFor', [$start]);
}

function windowsBetween(DateTime $start, DateTime $end, int $resolutionMinutes): array {
    return invokeResponseTimeMethod('windowsBetween', [$start, $end, $resolutionMinutes]);
}

function binIndexFor(string $leg, int $durationMs): int {
    return invokeResponseTimeMethod('binIndexFor', [$leg, $durationMs]);
}

function mergeResponseTimeRows(array $rows): array {
    return invokeResponseTimeMethod('mergeRows', [$rows]);
}

function responseTimeBucket(array $attributes): ResponseTimeBucket {
    $bucket = new ResponseTimeBucket();
    setRawAttributes($bucket, $attributes);

    return $bucket;
}

// =========================================================================
// percentile()
// =========================================================================

it('returns 0 when there are no samples', function () {
    expect(percentile([100, 300, 600, 1000], [0, 0, 0, 0, 0], 0, 0.5))->toBe(0);
});

it('interpolates within the bin the target rank falls into', function () {
    // 10 samples total: 4 in bin0 (<100ms), 6 in bin1 (100-299ms). The p50
    // rank (5) falls 1/6 of the way into bin1, which spans [100, 300) --
    // linear interpolation puts that at 100 + (1/6)*(300-100) ≈ 133.
    $binEdges = [100, 300, 600];
    $histogram = [4, 6, 0, 0];

    expect(percentile($binEdges, $histogram, 10, 0.5))->toBe(133);
});

it('interpolates to exactly the upper edge when the target rank is the very last sample in a bin', function () {
    $binEdges = [100, 300, 600];
    $histogram = [4, 0, 0, 0];

    // p100 of 4 samples, all in bin0 ([0, 100)) -- the interpolation
    // fraction is 4/4 = 1.0, landing exactly on bin0's own upper edge.
    expect(percentile($binEdges, $histogram, 4, 1.0))->toBe(100);
});

it('reports the open-ended final bin\'s lower edge as a floor, not an upper bound', function () {
    $binEdges = [100, 300]; // 2 edges -> 3 bins, the last one open-ended.
    $histogram = [0, 0, 5];

    expect(percentile($binEdges, $histogram, 5, 0.99))->toBe(300);
});

// =========================================================================
// resolutionFor()
// =========================================================================

it('picks raw (5-minute) resolution for a start within the raw retention window', function () {
    expect(resolutionFor(DateTimeHelper::currentUTCDateTime()->modify('-1 hour')))->toBe(ResponseTimeService::BUCKET_MINUTES);
});

it('picks hourly resolution for a start past raw retention but within hourly retention', function () {
    expect(resolutionFor(DateTimeHelper::currentUTCDateTime()->modify('-5 days')))->toBe(60);
});

it('picks daily resolution for a start past hourly retention', function () {
    expect(resolutionFor(DateTimeHelper::currentUTCDateTime()->modify('-30 days')))->toBe(1440);
});

// =========================================================================
// windowsBetween()
// =========================================================================

it('produces one window per resolution-wide slice of the range, floored to the start', function () {
    $start = new DateTime('2026-01-15 10:07:00', new DateTimeZone('UTC'));
    $end = new DateTime('2026-01-15 10:22:00', new DateTimeZone('UTC'));

    $windows = windowsBetween($start, $end, 5);

    expect($windows)->toBe(['2026-01-15 10:05:00', '2026-01-15 10:10:00', '2026-01-15 10:15:00', '2026-01-15 10:20:00']);
});

it('returns an empty list when the range is zero-width', function () {
    $start = new DateTime('2026-01-15 10:00:00', new DateTimeZone('UTC'));

    expect(windowsBetween($start, clone $start, 5))->toBe([]);
});

// =========================================================================
// binIndexFor()
// =========================================================================

it('bins a duration into the first edge it falls under', function () {
    // 'dns' edges: [5, 10, 20, 50, 100, 200, 500, 1000]
    expect(binIndexFor('dns', 3))->toBe(0);
    expect(binIndexFor('dns', 7))->toBe(1);
    expect(binIndexFor('dns', 999))->toBe(7);
});

it('falls into the open-ended final bin once a duration exceeds every edge', function () {
    expect(binIndexFor('dns', 5000))->toBe(ResponseTimeService::BIN_COUNT - 1);
});

// =========================================================================
// mergeRows()
// =========================================================================

it('sums sample/total counts and takes the overall min/max across rows', function () {
    $rows = [
        responseTimeBucket(['sampleCount' => 3, 'totalMs' => 300, 'minMs' => 80, 'maxMs' => 150, 'bin0Count' => 1, 'bin1Count' => 2]),
        responseTimeBucket(['sampleCount' => 2, 'totalMs' => 500, 'minMs' => 50, 'maxMs' => 400, 'bin0Count' => 0, 'bin1Count' => 2]),
    ];

    $merged = mergeResponseTimeRows($rows);

    expect($merged['sampleCount'])->toBe(5);
    expect($merged['totalMs'])->toBe(800);
    expect($merged['minMs'])->toBe(50);
    expect($merged['maxMs'])->toBe(400);
    expect($merged['bin0Count'])->toBe(1);
    expect($merged['bin1Count'])->toBe(4);
});

it('merges to a clean zero-filled result for an empty set of rows, not the min/max sentinels', function () {
    $merged = mergeResponseTimeRows([]);

    expect($merged['sampleCount'])->toBe(0);
    expect($merged['minMs'])->toBe(0);
    expect($merged['maxMs'])->toBe(0);
});
