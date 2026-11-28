<?php
/**
 * Bouy plugin for Craft CMS
 *
 * Small monitoring client exposing a credentialed endpoint that reports
 * version numbers, error logs, and response times to a central Harbour
 * installation.
 *
 * @link      https://digitalastronaut.be
 * @copyright Copyright (c) 2026 Digitalastronaut
 */

namespace digitalastronaut\craftbouy\services;

use Craft;
use craft\base\Component;
use craft\helpers\Db;
use craft\helpers\DateTimeHelper;

use digitalastronaut\craftbouy\helpers\Table;
use digitalastronaut\craftbouy\records\ResponseTimeBucket;

use DateTime;
use DateTimeZone;
use InvalidArgumentException;
use yii\db\Expression;

/**
 * Class ResponseTimeService
 *
 * Aggregates timing samples into fixed-width time buckets rather than
 * storing one row per request — the structural fix for this data being
 * able to "get really out of hand": a bucket's row count is bounded by
 * *time* (one row per `BUCKET_MINUTES` window, per leg, per source),
 * regardless of how much traffic lands in it.
 *
 * A single page view now reports a whole breakdown rather than one
 * opaque duration — see {@see LEG_BIN_EDGES_MS} for what each `leg`
 * means — and the same bucket shape carries both real-visitor samples
 * (`source = 'rum'`, from the browser beacon `RumController` collects)
 * and Harbour's own synthetic probe samples (`source = 'synthetic'`).
 * `source = 'serverSide'` is frozen history only — the PHP-side
 * `Application::EVENT_AFTER_REQUEST` hook that used to write here
 * directly now only stamps a `Server-Timing` response header instead
 * (see `PluginTrait::registerResponseTimeTracking()`), so nothing writes
 * that source going forward.
 *
 * @author      Digitalastronaut
 * @package     Bouy
 * @since       v1.0.0-beta
 */
class ResponseTimeService extends Component {
    public const BUCKET_MINUTES = 5;

    /**
     * Fixed bin-column width every leg's histogram shares
     * (`bin0Count`..`bin{N-1}Count`) — see `LEG_BIN_EDGES_MS`, each of
     * which has exactly `BIN_COUNT - 1` edges.
     */
    public const BIN_COUNT = 9;

    /**
     * Upper bound (ms, exclusive) of each histogram bin except the last,
     * which is open-ended, keyed by `leg` — e.g. with `ttfb`'s edges, bin
     * 0 is "<50ms", bin 1 is "50-99ms", ..., and the final bin is
     * ">=5000ms". DNS/TCP/TLS live in a much faster range than a full
     * page load, so each leg gets its own edges rather than sharing one
     * scale that would leave the fast legs with no useful resolution.
     * `appServer` keeps the exact edges the old single-metric
     * `BIN_EDGES_MS` used, since it's the same measurement (PHP wall-clock
     * time) under a new name. `cacheHit` isn't really a duration — bin 0
     * ("<1") is a cache miss, bin 1 ("1-1") is a cache hit, the rest are
     * never populated — but it reuses the same fixed-width machinery so
     * `avgMs` on that leg's bucket (a 0/1 average) comes out as the cache
     * hit *ratio* for free.
     *
     * Fixed and shared with Harbour's interpretation of
     * `getReportForRange()`'s `histogram` arrays, so don't resize any of
     * these without also widening/narrowing `BIN_COUNT` and the matching
     * `binXCount` columns on Bouy's bucket table.
     *
     * @var array<string, int[]>
     */
    public const LEG_BIN_EDGES_MS = [
        'dns' => [5, 10, 20, 50, 100, 200, 500, 1000],
        'tcp' => [5, 10, 20, 50, 100, 200, 500, 1000],
        'tls' => [5, 10, 20, 50, 100, 200, 500, 1000],
        'ttfb' => [50, 100, 200, 300, 500, 1000, 2000, 5000],
        'download' => [10, 25, 50, 100, 250, 500, 1000, 2500],
        'domProcessing' => [50, 100, 250, 500, 1000, 2000, 4000, 8000],
        'fullLoad' => [50, 100, 200, 300, 500, 1000, 2000, 5000],
        'appServer' => [50, 100, 200, 300, 500, 1000, 2000, 5000],
        'cacheHit' => [1, 2, 3, 4, 5, 6, 7, 8],
    ];

    /**
     * Default leg/source `ResponseTimesController` reports on when the
     * caller doesn't specify its own — `fullLoad`/`rum` is the closest
     * thing to what the old single-metric endpoint reported (a whole
     * page view's duration), just sourced from real visitors instead of
     * only PHP's own wall-clock time.
     */
    public const DEFAULT_LEG = 'fullLoad';
    public const DEFAULT_SOURCE = 'rum';

    /**
     * Default window `ResponseTimesController` reports over when the
     * caller doesn't specify its own `start`/`end`.
     */
    public const REPORT_HOURS = 24;

    private const HOURLY_RESOLUTION_MINUTES = 60;
    private const DAILY_RESOLUTION_MINUTES = 1440;
    private const RAW_RETENTION_HOURS = 48;
    private const HOURLY_RETENTION_DAYS = 14;

    /**
     * @param string $leg One of `LEG_BIN_EDGES_MS`'s keys.
     * @param string $source `'rum'`, `'synthetic'`, or (historical only) `'serverSide'`.
     * @param int $durationMs
     * @return void
     */
    public function recordLeg(string $leg, string $source, int $durationMs): void {
        if (!isset(self::LEG_BIN_EDGES_MS[$leg])) {
            throw new InvalidArgumentException("Unknown response-time leg: {$leg}");
        }

        $bucketStart = Db::prepareDateForDb($this->floorToResolution(DateTimeHelper::currentUTCDateTime(), self::BUCKET_MINUTES));
        $binIndex = $this->binIndexFor($leg, $durationMs);
        $binColumn = "bin{$binIndex}Count";

        $insert = [
            'bucketStart' => $bucketStart,
            'resolutionMinutes' => self::BUCKET_MINUTES,
            'leg' => $leg,
            'source' => $source,
            'sampleCount' => 1,
            'totalMs' => $durationMs,
            'minMs' => $durationMs,
            'maxMs' => $durationMs,
        ];

        foreach (range(0, self::BIN_COUNT - 1) as $i) {
            $insert["bin{$i}Count"] = 0;
        }
        $insert[$binColumn] = 1;

        Craft::$app->getDb()->createCommand()->upsert(
            Table::BOUY_RESPONSE_TIME_BUCKETS,
            $insert,
            [
                'sampleCount' => new Expression('[[sampleCount]] + 1'),
                'totalMs' => new Expression('[[totalMs]] + :durationMs', [':durationMs' => $durationMs]),
                'minMs' => new Expression('LEAST([[minMs]], :durationMsMin)', [':durationMsMin' => $durationMs]),
                'maxMs' => new Expression('GREATEST([[maxMs]], :durationMsMax)', [':durationMsMax' => $durationMs]),
                $binColumn => new Expression("[[{$binColumn}]] + 1"),
            ],
        )->execute();
    }

    /**
     * Reports over an arbitrary `[$start, $end)` window for one
     * `$leg`/`$source` pair — the display resolution is picked
     * automatically from how old `$start` is, using the exact same
     * cutoffs storage already rolls up at (`RAW_RETENTION_HOURS`/
     * `HOURLY_RETENTION_DAYS`), so a caller never has to know which tier
     * a given range actually lives in. Rows at finer resolutions than the
     * chosen one are merged on the fly — the same arithmetic `rollup()`
     * persists, just not written back — and every window in range gets a
     * zero-filled point even where no sample ever landed, so a chart
     * never has to treat "no data" as a missing point.
     *
     * @param string $leg
     * @param string $source
     * @param DateTime $start
     * @param DateTime $end
     * @return array{resolutionMinutes: int, binEdgesMs: int[], points: array<int, array{bucketStart: string, sampleCount: int, avgMs: int, minMs: int, maxMs: int, histogram: int[]}>}
     */
    public function getReportForRange(string $leg, string $source, DateTime $start, DateTime $end): array {
        if (!isset(self::LEG_BIN_EDGES_MS[$leg])) {
            throw new InvalidArgumentException("Unknown response-time leg: {$leg}");
        }

        $resolution = $this->resolutionFor($start);

        $rows = ResponseTimeBucket::find()
            ->where(['leg' => $leg, 'source' => $source])
            ->andWhere(['>=', 'bucketStart', Db::prepareDateForDb($start)])
            ->andWhere(['<', 'bucketStart', Db::prepareDateForDb($end)])
            ->all();

        $rowsByWindow = [];
        foreach ($rows as $row) {
            $rowsByWindow[$this->windowStartForRow($row, $resolution)][] = $row;
        }

        $points = [];
        foreach ($this->windowsBetween($start, $end, $resolution) as $windowStart) {
            $merged = $this->mergeRows($rowsByWindow[$windowStart] ?? []);

            $points[] = [
                'bucketStart' => $windowStart,
                'sampleCount' => $merged['sampleCount'],
                'avgMs' => $merged['sampleCount'] > 0 ? (int) round($merged['totalMs'] / $merged['sampleCount']) : 0,
                'minMs' => $merged['minMs'],
                'maxMs' => $merged['maxMs'],
                'histogram' => array_map(
                    static fn(int $i): int => $merged["bin{$i}Count"],
                    range(0, self::BIN_COUNT - 1),
                ),
            ];
        }

        return ['resolutionMinutes' => $resolution, 'binEdgesMs' => self::LEG_BIN_EDGES_MS[$leg], 'points' => $points];
    }

    /**
     * One merged summary over `[$start, $end)` for one `$leg`/`$source`
     * pair — average plus three percentile estimates, collapsed to a
     * single window rather than `getReportForRange()`'s own time series.
     * Cheap enough (one indexed query plus an in-PHP merge, no outbound
     * calls) to fold into `StatusService::getReport()`'s own payload on
     * every poll, so Harbour's element-index "Average response time"
     * column never has to make a live per-row call just to show it.
     *
     * Percentiles are estimated by linear interpolation across
     * `LEG_BIN_EDGES_MS[$leg]`'s fixed bins (see `percentile()`) — no raw
     * per-request duration is ever stored, only these bucketed counts, so
     * an exact percentile doesn't exist to compute. Close enough for a
     * glance-able summary, not meant for anything needing an exact value.
     *
     * Assumes the whole range lives at one resolution tier — true by
     * construction for any range entirely within `RAW_RETENTION_HOURS`
     * (or entirely past it), the same assumption `getReportForRange()`
     * already makes; nothing here guards against a range straddling a
     * rollup boundary, since nothing calls this with one.
     *
     * @param string $leg
     * @param string $source
     * @param DateTime $start
     * @param DateTime $end
     * @return array{sampleCount: int, avgMs: int, p50Ms: int, p90Ms: int, p99Ms: int}
     */
    public function summaryForRange(string $leg, string $source, DateTime $start, DateTime $end): array {
        if (!isset(self::LEG_BIN_EDGES_MS[$leg])) {
            throw new InvalidArgumentException("Unknown response-time leg: {$leg}");
        }

        $rows = ResponseTimeBucket::find()
            ->where(['leg' => $leg, 'source' => $source, 'resolutionMinutes' => $this->resolutionFor($start)])
            ->andWhere(['>=', 'bucketStart', Db::prepareDateForDb($start)])
            ->andWhere(['<', 'bucketStart', Db::prepareDateForDb($end)])
            ->all();

        $merged = $this->mergeRows($rows);
        $binEdges = self::LEG_BIN_EDGES_MS[$leg];
        $histogram = array_map(static fn(int $i): int => $merged["bin{$i}Count"], range(0, self::BIN_COUNT - 1));

        return [
            'sampleCount' => $merged['sampleCount'],
            'avgMs' => $merged['sampleCount'] > 0 ? (int) round($merged['totalMs'] / $merged['sampleCount']) : 0,
            'p50Ms' => $this->percentile($binEdges, $histogram, $merged['sampleCount'], 0.5),
            'p90Ms' => $this->percentile($binEdges, $histogram, $merged['sampleCount'], 0.9),
            'p99Ms' => $this->percentile($binEdges, $histogram, $merged['sampleCount'], 0.99),
        ];
    }

    /**
     * Linear-interpolated percentile estimate from a fixed-width
     * histogram — walks `$histogram` until the cumulative count first
     * reaches the target rank, then interpolates within that bin's own
     * edges. The last bin is open-ended (no upper edge — see
     * `LEG_BIN_EDGES_MS`), so a percentile landing there reports that
     * bin's lower edge as a floor estimate rather than guessing how far
     * past it the real value sits.
     *
     * @param int[] $binEdgesMs Upper bound (ms) of every bin except the last — `BIN_COUNT - 1` edges.
     * @param int[] $histogram `BIN_COUNT` per-bin counts, same order as `$binEdgesMs` plus one open-ended bin.
     * @param int $totalCount
     * @param float $p Between 0 and 1.
     * @return int
     */
    private function percentile(array $binEdgesMs, array $histogram, int $totalCount, float $p): int {
        if ($totalCount === 0) return 0;

        $target = $p * $totalCount;
        $cumulative = 0;
        $lowerEdge = 0;

        foreach ($histogram as $i => $count) {
            $upperEdge = $binEdgesMs[$i] ?? null;

            if ($cumulative + $count >= $target) {
                if ($count === 0 || $upperEdge === null) return $lowerEdge;

                $fraction = ($target - $cumulative) / $count;

                return (int) round($lowerEdge + $fraction * ($upperEdge - $lowerEdge));
            }

            $cumulative += $count;
            $lowerEdge = $upperEdge ?? $lowerEdge;
        }

        return $lowerEdge;
    }

    /**
     * Picks the coarsest resolution storage still guarantees is available
     * for a range starting at `$start` — raw if it's within
     * `RAW_RETENTION_HOURS`, hourly if within `HOURLY_RETENTION_DAYS`,
     * daily otherwise. Daily is kept forever, so it's always a safe
     * fallback.
     *
     * @param DateTime $start
     * @return int
     */
    private function resolutionFor(DateTime $start): int {
        $rawCutoff = DateTimeHelper::currentUTCDateTime()->modify('-' . self::RAW_RETENTION_HOURS . ' hours');
        $hourlyCutoff = DateTimeHelper::currentUTCDateTime()->modify('-' . self::HOURLY_RETENTION_DAYS . ' days');

        return match (true) {
            $start >= $rawCutoff => self::BUCKET_MINUTES,
            $start >= $hourlyCutoff => self::HOURLY_RESOLUTION_MINUTES,
            default => self::DAILY_RESOLUTION_MINUTES,
        };
    }

    /**
     * Every `$resolutionMinutes`-wide window start covering
     * `[$start, $end)`, as DB-formatted strings — the zero-filled shape
     * `getReportForRange()` plots against, so a quiet window still gets
     * a point rather than a gap.
     *
     * @param DateTime $start
     * @param DateTime $end
     * @param int $resolutionMinutes
     * @return string[]
     */
    private function windowsBetween(DateTime $start, DateTime $end, int $resolutionMinutes): array {
        $cursor = $this->floorToResolution($start, $resolutionMinutes);
        $windows = [];

        while ($cursor < $end) {
            $windows[] = Db::prepareDateForDb($cursor);
            $cursor = $cursor->modify("+{$resolutionMinutes} minutes");
        }

        return $windows;
    }

    /**
     * Merges raw (`BUCKET_MINUTES`-wide) buckets older than
     * `RAW_RETENTION_HOURS` into hourly buckets, one per enclosing hour
     * per (leg, source) pair.
     *
     * @return int Number of raw rows consumed.
     */
    public function rollupRawToHourly(): int {
        $cutoff = Db::prepareDateForDb(
            DateTimeHelper::currentUTCDateTime()->modify('-' . self::RAW_RETENTION_HOURS . ' hours')
        );

        return $this->rollup(self::BUCKET_MINUTES, self::HOURLY_RESOLUTION_MINUTES, $cutoff);
    }

    /**
     * Merges hourly buckets older than `HOURLY_RETENTION_DAYS` into daily
     * buckets, one per enclosing UTC day per (leg, source) pair. Daily
     * buckets are never rolled up further or pruned — one row per
     * day/leg/source is negligible even after years of history.
     *
     * @return int Number of hourly rows consumed.
     */
    public function rollupHourlyToDaily(): int {
        $cutoff = Db::prepareDateForDb(
            DateTimeHelper::currentUTCDateTime()->modify('-' . self::HOURLY_RETENTION_DAYS . ' days')
        );

        return $this->rollup(self::HOURLY_RESOLUTION_MINUTES, self::DAILY_RESOLUTION_MINUTES, $cutoff);
    }

    /**
     * Merges every `$fromResolution` row older than `$cutoff` into
     * coarser `$toResolution` rows, grouped by their enclosing
     * `$toResolution`-wide window *and* by (leg, source) — rows for
     * different legs or sources must never be merged into one another.
     * One transaction per (window, leg, source), so an interrupted run
     * just leaves the remaining ones for next time rather than losing or
     * double-counting anything.
     *
     * @param int $fromResolution
     * @param int $toResolution
     * @param string $cutoff
     * @return int Number of `$fromResolution` rows consumed.
     */
    private function rollup(int $fromResolution, int $toResolution, string $cutoff): int {
        $rows = ResponseTimeBucket::find()
            ->where(['resolutionMinutes' => $fromResolution])
            ->andWhere(['<', 'bucketStart', $cutoff])
            ->all();

        $rowsByGroup = [];
        foreach ($rows as $row) {
            $windowStart = $this->windowStartForRow($row, $toResolution);
            $rowsByGroup[$windowStart][$row->leg][$row->source][] = $row;
        }

        $consumed = 0;

        foreach ($rowsByGroup as $windowStart => $byLeg) {
            foreach ($byLeg as $leg => $bySource) {
                foreach ($bySource as $source => $windowRows) {
                    Craft::$app->getDb()->transaction(function() use ($windowStart, $toResolution, $leg, $source, $windowRows): void {
                        $this->mergeIntoBucket($windowStart, $toResolution, $leg, $source, $windowRows);

                        ResponseTimeBucket::deleteAll(['id' => array_map(static fn(ResponseTimeBucket $row): int => $row->id, $windowRows)]);
                    });

                    $consumed += \count($windowRows);
                }
            }
        }

        return $consumed;
    }

    /**
     * Upserts the merge of `$rows` as a single `$resolutionMinutes` row
     * starting at `$bucketStart` for `$leg`/`$source` — adding into
     * whatever's already there for that window rather than overwriting
     * it, the same read-modify-write-free shape `recordLeg()` uses.
     *
     * @param string $bucketStart
     * @param int $resolutionMinutes
     * @param string $leg
     * @param string $source
     * @param ResponseTimeBucket[] $rows
     * @return void
     */
    private function mergeIntoBucket(string $bucketStart, int $resolutionMinutes, string $leg, string $source, array $rows): void {
        $merged = $this->mergeRows($rows);

        $update = [
            'sampleCount' => new Expression('[[sampleCount]] + :sampleCount', [':sampleCount' => $merged['sampleCount']]),
            'totalMs' => new Expression('[[totalMs]] + :totalMs', [':totalMs' => $merged['totalMs']]),
            'minMs' => new Expression('LEAST([[minMs]], :minMs)', [':minMs' => $merged['minMs']]),
            'maxMs' => new Expression('GREATEST([[maxMs]], :maxMs)', [':maxMs' => $merged['maxMs']]),
        ];

        foreach (range(0, self::BIN_COUNT - 1) as $i) {
            $update["bin{$i}Count"] = new Expression("[[bin{$i}Count]] + :bin{$i}Count", [":bin{$i}Count" => $merged["bin{$i}Count"]]);
        }

        Craft::$app->getDb()->createCommand()->upsert(
            Table::BOUY_RESPONSE_TIME_BUCKETS,
            array_merge([
                'bucketStart' => $bucketStart,
                'resolutionMinutes' => $resolutionMinutes,
                'leg' => $leg,
                'source' => $source,
            ], $merged),
            $update,
        )->execute();
    }

    /**
     * Sums/min/max-merges a set of bucket rows into one attribute array —
     * the arithmetic both a persisted rollup (`mergeIntoBucket()`) and a
     * read-only range report (`getReportForRange()`) need, kept in one
     * place so they can never drift apart. An empty `$rows` (a window
     * with no data at all) merges to a clean zero-filled result rather
     * than leaving the `min`/`max` sentinels used during accumulation.
     *
     * @param ResponseTimeBucket[] $rows
     * @return array{sampleCount: int, totalMs: int, minMs: int, maxMs: int}
     */
    private function mergeRows(array $rows): array {
        $merged = [
            'sampleCount' => 0,
            'totalMs' => 0,
            'minMs' => PHP_INT_MAX,
            'maxMs' => PHP_INT_MIN,
        ];

        foreach (range(0, self::BIN_COUNT - 1) as $i) {
            $merged["bin{$i}Count"] = 0;
        }

        foreach ($rows as $row) {
            $merged['sampleCount'] += $row->sampleCount;
            $merged['totalMs'] += $row->totalMs;
            $merged['minMs'] = min($merged['minMs'], $row->minMs);
            $merged['maxMs'] = max($merged['maxMs'], $row->maxMs);

            foreach (range(0, self::BIN_COUNT - 1) as $i) {
                $merged["bin{$i}Count"] += (int) $row->getAttribute("bin{$i}Count");
            }
        }

        if ($merged['sampleCount'] === 0) {
            $merged['minMs'] = 0;
            $merged['maxMs'] = 0;
        }

        return $merged;
    }

    /**
     * Floors `$row`'s `bucketStart` down to the start of its enclosing
     * `$toResolution`-wide window. Parsed with an explicit UTC timezone
     * (never `DateTimeHelper::toDateTime()`, which defaults to converting
     * into the system timezone) — `bucketStart` is always stored in UTC,
     * so this never risks shifting a row into the wrong window.
     *
     * @param ResponseTimeBucket $row
     * @param int $toResolution
     * @return string
     */
    private function windowStartForRow(ResponseTimeBucket $row, int $toResolution): string {
        $bucketStart = new DateTime($row->bucketStart, new DateTimeZone('UTC'));

        return Db::prepareDateForDb($this->floorToResolution($bucketStart, $toResolution));
    }

    /**
     * Floors `$dateTime` down to the start of its enclosing
     * `$resolutionMinutes`-wide window, e.g. 13:07 -> 13:05 for 5-minute
     * buckets, 13:07 -> 13:00 for hourly, 13:07 -> 00:00 for daily — one
     * piece of modulo arithmetic on minutes-since-midnight covers every
     * resolution this service uses.
     *
     * @param DateTime $dateTime
     * @param int $resolutionMinutes
     * @return DateTime
     */
    private function floorToResolution(DateTime $dateTime, int $resolutionMinutes): DateTime {
        $floored = clone $dateTime;
        $minutesSinceMidnight = ((int) $floored->format('H')) * 60 + (int) $floored->format('i');
        $flooredMinutes = $minutesSinceMidnight - ($minutesSinceMidnight % $resolutionMinutes);

        $floored->setTime(0, 0, 0)->modify("+{$flooredMinutes} minutes");

        return $floored;
    }

    /**
     * @param string $leg
     * @param int $durationMs
     * @return int Index into `LEG_BIN_EDGES_MS[$leg]` (plus one for the
     *             open-ended final bin) that `$durationMs` falls into.
     */
    private function binIndexFor(string $leg, int $durationMs): int {
        foreach (self::LEG_BIN_EDGES_MS[$leg] as $i => $edge) {
            if ($durationMs < $edge) return $i;
        }

        return self::BIN_COUNT - 1;
    }
}
