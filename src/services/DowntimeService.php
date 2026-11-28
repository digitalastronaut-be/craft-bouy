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
use craft\db\Query;
use craft\helpers\Db;

use digitalastronaut\craftbouy\helpers\Table;

use DateTime;
use DateTimeZone;

/**
 * Class DowntimeService
 *
 * Owns `bouy_downtime` — one row per *completed* outage, written once by
 * Harbour (`DowntimeController::actionReport()`) the moment a poll
 * succeeds again after a failing streak. Bouy never writes here itself:
 * it can't observe its own unreachability (it isn't running while it's
 * down), so every row this ever holds necessarily arrives after the
 * fact, already complete — there's no "open" row with `endedAt` unset to
 * reconcile later.
 *
 * @author      Digitalastronaut
 * @package     Bouy
 * @since       v1.0.0-beta
 */
class DowntimeService extends Component {
    /**
     * @param DateTime $startedAt
     * @param DateTime $endedAt
     * @param string $initialFailureStage One of `DiagnosticsService::STAGE_*`-shaped strings — Harbour owns the enum, Bouy just stores whatever it's given.
     * @param int|null $initialHttpStatus
     * @param string $failureStage The stage right before recovery — almost always the same as `$initialFailureStage`, but kept separate in case the cause shifted mid-outage.
     * @param int|null $httpStatus
     * @param string|null $message
     * @return void
     */
    public function recordDowntime(
        DateTime $startedAt,
        DateTime $endedAt,
        string $initialFailureStage,
        ?int $initialHttpStatus,
        string $failureStage,
        ?int $httpStatus,
        ?string $message,
    ): void {
        Craft::$app->getDb()->createCommand()->insert(Table::BOUY_DOWNTIME, [
            'startedAt' => Db::prepareDateForDb($startedAt),
            'endedAt' => Db::prepareDateForDb($endedAt),
            'initialFailureStage' => $initialFailureStage,
            'initialHttpStatus' => $initialHttpStatus,
            'failureStage' => $failureStage,
            'httpStatus' => $httpStatus,
            'message' => $message !== null ? mb_substr($message, 0, 500) : null,
        ])->execute();
    }

    /**
     * Every outage row whose `[startedAt, endedAt]` overlaps
     * `[$start, $end)` — no bucketing or aggregation, unlike Bouy's other
     * range reports: real outages are rare enough that returning the raw
     * rows and letting Harbour do the overlap/sum math itself (the same
     * way it already does for its own in-flight state) is simpler than
     * building a second aggregation pipeline for something this low-volume.
     *
     * @param DateTime $start
     * @param DateTime $end
     * @return array<int, array{startedAt: string, endedAt: string, initialFailureStage: string, initialHttpStatus: int|null, failureStage: string, httpStatus: int|null, message: string|null}>
     */
    public function getReportForRange(DateTime $start, DateTime $end): array {
        $rows = (new Query())
            ->select(['startedAt', 'endedAt', 'initialFailureStage', 'initialHttpStatus', 'failureStage', 'httpStatus', 'message'])
            ->from([Table::BOUY_DOWNTIME])
            ->where(['<', 'startedAt', Db::prepareDateForDb($end)])
            ->andWhere(['>', 'endedAt', Db::prepareDateForDb($start)])
            ->orderBy(['startedAt' => SORT_ASC])
            ->all();

        foreach ($rows as &$row) {
            $row['initialHttpStatus'] = $row['initialHttpStatus'] !== null ? (int) $row['initialHttpStatus'] : null;
            $row['httpStatus'] = $row['httpStatus'] !== null ? (int) $row['httpStatus'] : null;
        }
        unset($row);

        return $rows;
    }

    /**
     * Uptime percentage over `[$start, $end)` — `100.0` for a zero-width
     * or inverted range, since there's no window to have been down in.
     * Same overlap/sum math Harbour's own `DowntimeService::
     * uptimePercent()` already applies to whatever `getReportForRange()`
     * hands back over HTTP, ported here so it can be folded into the
     * status payload every poll already carries — computed straight off
     * `bouy_downtime` rather than needing a live per-monitor call just
     * for one percentage.
     *
     * @param DateTime $start
     * @param DateTime $end
     * @return float
     */
    public function uptimePercent(DateTime $start, DateTime $end): float {
        $rangeSeconds = $end->getTimestamp() - $start->getTimestamp();

        if ($rangeSeconds <= 0) return 100.0;

        $downtimeSeconds = 0;

        foreach ($this->getReportForRange($start, $end) as $episode) {
            $episodeStart = max(new DateTime($episode['startedAt'], new DateTimeZone('UTC')), $start);
            $episodeEnd = min(new DateTime($episode['endedAt'], new DateTimeZone('UTC')), $end);

            if ($episodeEnd <= $episodeStart) continue;

            $downtimeSeconds += $episodeEnd->getTimestamp() - $episodeStart->getTimestamp();
        }

        $downtimeSeconds = min($downtimeSeconds, $rangeSeconds);

        return (1 - $downtimeSeconds / $rangeSeconds) * 100;
    }
}
