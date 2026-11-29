<?php

use digitalastronaut\craftbouy\records\Incident;
use digitalastronaut\craftbouy\services\IncidentsService;

/**
 * Covers the pure classification/hashing logic -- everything that touches
 * `Craft::$app->getDb()` or `IncidentOccurrenceBucket::find()` (`recordOccurrence()`,
 * `occurrenceTrends()`, the rollup/prune methods, ...) belongs in an
 * integration suite instead.
 */
function invokeIncidentsMethod(string $method, array $args) {
    return (new ReflectionMethod(IncidentsService::class, $method))->invokeArgs(new IncidentsService(), $args);
}

function fingerprint(Throwable $exception): string {
    return invokeIncidentsMethod('fingerprint', [$exception]);
}

function statusFor(Incident $incident, int $recentCount, array $trend): string {
    return invokeIncidentsMethod('statusFor', [$incident, $recentCount, $trend]);
}

function isWithinHours(?string $dateTime, int $hours): bool {
    return invokeIncidentsMethod('isWithin', [$dateTime, $hours]);
}

function baselineRatePerWindow(array $trend): float {
    return invokeIncidentsMethod('baselineRatePerWindow', [$trend]);
}

function incidentsFloorToResolution(DateTime $dateTime, int $resolutionMinutes): DateTime {
    return invokeIncidentsMethod('floorToResolution', [$dateTime, $resolutionMinutes]);
}

function hoursAgo(float $hours): string {
    return (new DateTime('now', new DateTimeZone('UTC')))->modify(sprintf('-%d minutes', (int) round($hours * 60)))->format(DateTime::ATOM);
}

/**
 * A trend whose 7 complete baseline days (`IncidentsService::BASELINE_WINDOW_DAYS`)
 * each had `$dailyCount` occurrences -- `baselineRatePerWindow()` only ever reads
 * the last `BASELINE_WINDOW_DAYS` entries of `array_slice($trend, 0, -1)`, so a
 * minimal 8-entry trend (7 complete days + 1 "today", excluded) is enough.
 */
function trendWithDailyCount(int $dailyCount): array {
    $trend = [];
    for ($i = 0; $i < 7; $i++) {
        $trend[] = ['date' => "2026-01-0{$i}", 'count' => $dailyCount];
    }
    $trend[] = ['date' => '2026-01-08', 'count' => 0]; // "today", excluded from the baseline.

    return $trend;
}

function incident(string $firstOccurredAt, string $lastOccurredAt): Incident {
    $incident = new Incident();
    setRawAttributes($incident, ['firstOccurredAt' => $firstOccurredAt, 'lastOccurredAt' => $lastOccurredAt]);

    return $incident;
}

// =========================================================================
// fingerprint()
// =========================================================================

it('is a 40-character sha1 hex digest', function () {
    expect(fingerprint(new Exception('boom')))->toMatch('/^[a-f0-9]{40}$/');
});

it('is deterministic for the exact same exception instance', function () {
    $exception = new Exception('boom');

    expect(fingerprint($exception))->toBe(fingerprint($exception));
});

it('differs for exceptions thrown from different source locations', function () {
    $first = new Exception('boom');
    $second = new RuntimeException('boom'); // different ::class and, being a separate `new`, a different line.

    expect(fingerprint($first))->not->toBe(fingerprint($second));
});

// =========================================================================
// isWithin()
// =========================================================================

it('treats null as never within any window', function () {
    expect(isWithinHours(null, 24))->toBeFalse();
});

it('treats a timestamp inside the window as within it', function () {
    expect(isWithinHours(hoursAgo(1), 24))->toBeTrue();
});

it('treats a timestamp older than the window as not within it', function () {
    expect(isWithinHours(hoursAgo(25), 24))->toBeFalse();
});

// =========================================================================
// baselineRatePerWindow()
// =========================================================================

it('scales the trailing complete-day average down to a 15-minute rate', function () {
    // 96/day average -> 96 / (24*60) * 15 = 1.0 exactly.
    expect(baselineRatePerWindow(trendWithDailyCount(96)))->toBe(1.0);
});

it('is zero when there are no complete baseline days at all', function () {
    expect(baselineRatePerWindow([['date' => '2026-01-08', 'count' => 5]]))->toBe(0.0);
});

// =========================================================================
// statusFor()
// =========================================================================

it('is New when the incident first occurred within NEW_WITHIN_HOURS, regardless of its trend', function () {
    $recentIncident = incident(hoursAgo(1), hoursAgo(1));

    expect(statusFor($recentIncident, recentCount: 999, trend: trendWithDailyCount(0)))->toBe(IncidentsService::STATUS_NEW);
});

it('is Escalating when the recent count clears both the minimum and the multiplier over baseline', function () {
    $incident = incident(hoursAgo(240), hoursAgo(1)); // first seen 10 days ago, still active.

    // Baseline rate is 1.0/window (see the baselineRatePerWindow test above);
    // a recent count of 10 clears both ESCALATION_MIN_COUNT (5) and
    // baseline * ESCALATION_MULTIPLIER (3.0).
    expect(statusFor($incident, recentCount: 10, trend: trendWithDailyCount(96)))->toBe(IncidentsService::STATUS_ESCALATING);
});

it('is Quiet when nothing has occurred within QUIET_AFTER_HOURS, even with no recent activity to otherwise escalate', function () {
    $incident = incident(hoursAgo(240), hoursAgo(72)); // last seen 72h ago, past the 48h quiet threshold.

    expect(statusFor($incident, recentCount: 0, trend: trendWithDailyCount(0)))->toBe(IncidentsService::STATUS_QUIET);
});

it('is Declining when still active but the recent count has dropped to a third of baseline or below', function () {
    $incident = incident(hoursAgo(240), hoursAgo(1));

    // Baseline rate 1.0/window; a recent count of 0 is <= 1.0 * DECLINE_RATIO (1/3).
    expect(statusFor($incident, recentCount: 0, trend: trendWithDailyCount(96)))->toBe(IncidentsService::STATUS_DECLINING);
});

it('is Ongoing when ticking along near its own baseline -- the fallback', function () {
    $incident = incident(hoursAgo(240), hoursAgo(1));

    // recentCount 2 is below ESCALATION_MIN_COUNT (5) and above baseline * DECLINE_RATIO (≈0.33).
    expect(statusFor($incident, recentCount: 2, trend: trendWithDailyCount(96)))->toBe(IncidentsService::STATUS_ONGOING);
});

// =========================================================================
// floorToResolution()
// =========================================================================

it('floors a time down to the start of its daily window', function () {
    $time = new DateTime('2026-01-15 14:37:00', new DateTimeZone('UTC'));

    expect(incidentsFloorToResolution($time, IncidentsService::DAILY_RESOLUTION_MINUTES)->format('Y-m-d H:i:s'))->toBe('2026-01-15 00:00:00');
});
