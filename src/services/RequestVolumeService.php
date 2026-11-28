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
use digitalastronaut\craftbouy\records\RequestBucket;

use DateTime;
use DateTimeZone;
use yii\db\Expression;

/**
 * Class RequestVolumeService
 *
 * Counts document requests — real page navigations, not assets, APIs,
 * or partial re-renders — into the same fixed-width bucket shape
 * `ResponseTimeService` uses for timing, so a bucket's row count stays
 * bounded by *time* rather than traffic. `PluginTrait::
 * registerResponseTimeTracking()` is the only writer, via a single
 * atomic upsert per qualifying request — deliberately scoped to
 * documents only (not every request PHP handles) so this count lines
 * up with the population `ResponseTimeService`'s `cacheHit` leg is
 * itself measured over, letting a caller estimate total traffic
 * (including whatever an edge cache served without PHP ever running)
 * as `requestsPerMinute / (1 - cacheHitPercent / 100)` without mixing
 * two different populations together.
 *
 * Deliberately *not* folded into `ResponseTimeBucket` as another
 * `leg` — a request either happened or didn't, there's no duration or
 * histogram to bucket, so the extra columns that shape would carry
 * (`totalMs`, `minMs`, `maxMs`, nine `binXCount`s) would all be dead
 * weight here.
 *
 * @author      Digitalastronaut
 * @package     Bouy
 * @since       v1.0.0-beta
 */
class RequestVolumeService extends Component {
    public const BUCKET_MINUTES = 5;

    private const HOURLY_RESOLUTION_MINUTES = 60;
    private const DAILY_RESOLUTION_MINUTES = 1440;
    private const RAW_RETENTION_HOURS = 48;
    private const HOURLY_RETENTION_DAYS = 14;

    /**
     * One atomic upsert per qualifying request — same mechanism
     * `ResponseTimeService::recordLeg()` already uses for `sampleCount`,
     * so this carries no cost profile the codebase doesn't already pay
     * elsewhere on every request.
     *
     * @return void
     */
    public function recordRequest(): void {
        $bucketStart = Db::prepareDateForDb($this->floorToResolution(DateTimeHelper::currentUTCDateTime(), self::BUCKET_MINUTES));

        Craft::$app->getDb()->createCommand()->upsert(
            Table::BOUY_REQUEST_BUCKETS,
            [
                'bucketStart' => $bucketStart,
                'resolutionMinutes' => self::BUCKET_MINUTES,
                'requestCount' => 1,
            ],
            ['requestCount' => new Expression('[[requestCount]] + 1')],
        )->execute();
    }

    /**
     * Same display-resolution logic as `ResponseTimeService::
     * getReportForRange()` — raw if `$start` is recent enough, hourly,
     * then daily, zero-filled so a quiet window still gets a point.
     * `requestsPerMinute` is the rate a chart actually wants to plot,
     * computed fresh per point rather than stored, so it stays correct
     * regardless of which resolution tier a given point landed in.
     *
     * @param DateTime $start
     * @param DateTime $end
     * @return array{resolutionMinutes: int, points: array<int, array{bucketStart: string, requestCount: int, requestsPerMinute: float}>}
     */
    public function getReportForRange(DateTime $start, DateTime $end): array {
        $resolution = $this->resolutionFor($start);

        $rows = RequestBucket::find()
            ->andWhere(['>=', 'bucketStart', Db::prepareDateForDb($start)])
            ->andWhere(['<', 'bucketStart', Db::prepareDateForDb($end)])
            ->all();

        $countByWindow = [];
        foreach ($rows as $row) {
            $windowStart = $this->windowStartForRow($row, $resolution);
            $countByWindow[$windowStart] = ($countByWindow[$windowStart] ?? 0) + $row->requestCount;
        }

        $points = [];
        foreach ($this->windowsBetween($start, $end, $resolution) as $windowStart) {
            $requestCount = $countByWindow[$windowStart] ?? 0;

            $points[] = [
                'bucketStart' => $windowStart,
                'requestCount' => $requestCount,
                'requestsPerMinute' => round($requestCount / $resolution, 2),
            ];
        }

        return ['resolutionMinutes' => $resolution, 'points' => $points];
    }

    /**
     * Merges raw buckets older than `RAW_RETENTION_HOURS` into hourly
     * ones — same cadence and reasoning as `ResponseTimeService::
     * rollupRawToHourly()`.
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
     * Merges hourly buckets older than `HOURLY_RETENTION_DAYS` into
     * daily ones, kept forever — same cadence and reasoning as
     * `ResponseTimeService::rollupHourlyToDaily()`.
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
     * @param int $fromResolution
     * @param int $toResolution
     * @param string $cutoff
     * @return int Number of `$fromResolution` rows consumed.
     */
    private function rollup(int $fromResolution, int $toResolution, string $cutoff): int {
        $rows = RequestBucket::find()
            ->where(['resolutionMinutes' => $fromResolution])
            ->andWhere(['<', 'bucketStart', $cutoff])
            ->all();

        $rowsByWindow = [];
        foreach ($rows as $row) {
            $rowsByWindow[$this->windowStartForRow($row, $toResolution)][] = $row;
        }

        $consumed = 0;

        foreach ($rowsByWindow as $windowStart => $windowRows) {
            Craft::$app->getDb()->transaction(function() use ($windowStart, $toResolution, $windowRows): void {
                $requestCount = array_sum(array_map(static fn(RequestBucket $row): int => $row->requestCount, $windowRows));

                Craft::$app->getDb()->createCommand()->upsert(
                    Table::BOUY_REQUEST_BUCKETS,
                    ['bucketStart' => $windowStart, 'resolutionMinutes' => $toResolution, 'requestCount' => $requestCount],
                    ['requestCount' => new Expression('[[requestCount]] + :requestCount', [':requestCount' => $requestCount])],
                )->execute();

                RequestBucket::deleteAll(['id' => array_map(static fn(RequestBucket $row): int => $row->id, $windowRows)]);
            });

            $consumed += \count($windowRows);
        }

        return $consumed;
    }

    /**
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
     * @param RequestBucket $row
     * @param int $toResolution
     * @return string
     */
    private function windowStartForRow(RequestBucket $row, int $toResolution): string {
        $bucketStart = new DateTime($row->bucketStart, new DateTimeZone('UTC'));

        return Db::prepareDateForDb($this->floorToResolution($bucketStart, $toResolution));
    }

    /**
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
}
