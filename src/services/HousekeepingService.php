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

use digitalastronaut\craftbouy\Bouy;
use digitalastronaut\craftbouy\jobs\RefreshDependenciesJob;
use digitalastronaut\craftbouy\jobs\RefreshPlatformJob;

/**
 * Class HousekeepingService
 *
 * Makes `MaintenanceController`'s four cron actions optional rather than
 * required, by piggybacking the same "run occasionally, triggered by
 * ordinary traffic" trick Craft core itself uses for garbage collection
 * (`craft\services\Gc::run()`, called unconditionally from every app
 * bootstrap in `ApplicationTrait::_postInit()`, gated internally by a
 * random-chance check) — except keyed off an actual elapsed-time check
 * rather than a fixed probability, since this plugin's four tasks have
 * wildly different required cadences (5 minutes vs. a day): a fixed
 * per-request probability tuned loosely enough to let the daily tasks
 * go unrun indefinitely on a quiet site would fire far too rarely for
 * `rollupRecent()`'s own 5-minute requirement, and one tuned for
 * `rollupRecent()` would run the daily tasks needlessly often on a busy
 * one.
 *
 * `maybeRun()` is called synchronously from `PluginTrait::registerEvents()`
 * — i.e. during this plugin's own `init()`, before Craft has handled the
 * request at all — never from a deferred event. That timing matters for
 * the two tasks this pushes to the queue (`refreshDependencies`/
 * `refreshPlatform`): `craft\queue\Queue::push()` only arranges for Craft's
 * own automatic queue runner to fire if it still gets a chance to attach
 * its listener to `Response::EVENT_AFTER_PREPARE` before that event fires
 * during `Response::send()` — running this any later (e.g. from
 * `Response::EVENT_AFTER_PREPARE` itself, same as
 * `PluginTrait::registerResponseTimeTracking()` uses for everything else)
 * would risk missing that window.
 *
 * Each task's "last ran at" timestamp lives in Craft's own data cache
 * (`Craft::$app->getCache()`) rather than a database row — exactly the
 * kind of best-effort, okay-to-lose-on-a-flush value that cache (as
 * opposed to persistent storage) is for. Losing it just means the
 * next request to come along treats the task as overdue and runs it
 * again a little early; nothing worse than that.
 *
 * Not responsible for actually *doing* any of the four tasks' work
 * beyond that — `prune()`/`rollupRecent()` just call straight into the
 * same lower-level services `MaintenanceController` already calls (so
 * the console commands and this class can never drift apart), and
 * `refreshDependencies`/`refreshPlatform` are deliberately pushed to the
 * queue rather than run inline, since those two make outbound HTTP calls
 * (OSV/Packagist/npm, endoflife.date/NVD) that have no business running
 * on a visitor's own request.
 *
 * @author      Digitalastronaut
 * @package     Bouy
 * @since       v1.0.0-beta
 */
class HousekeepingService extends Component {
    private const CACHE_KEY_PREFIX = 'bouy.housekeeping.lastRanAt.';

    /**
     * Minimum seconds between runs of each task, keyed identically to
     * `run()`'s own `match`. `rollupRecent` mirrors
     * `MaintenanceController::actionRollupRecent()`'s own docblock on why
     * it needs a far tighter cadence than the other three: the incident-
     * occurrence buckets' raw tier is retained for only
     * `IncidentsService::RAW_RETENTION_MINUTES` (30) minutes.
     *
     * @var array<string, int>
     */
    private const INTERVALS_SECONDS = [
        'prune' => 86400,
        'rollupRecent' => 300,
        'refreshDependencies' => 86400,
        'refreshPlatform' => 86400,
    ];

    /**
     * Runs whichever of the four tasks are currently overdue, if any —
     * a no-op, cache-reads-only call the overwhelming majority of the
     * time it's invoked.
     *
     * @return void
     */
    public function maybeRun(): void {
        foreach (self::INTERVALS_SECONDS as $task => $intervalSeconds) {
            if (!$this->isDue($task, $intervalSeconds)) continue;

            // Marked ran *before* actually running it: a slow refresh
            // shouldn't leave the task looking overdue to the next
            // request that happens to land while this one's still working.
            $this->markRanNow($task);
            $this->run($task);
        }
    }

    /**
     * @param string $task
     * @param int $intervalSeconds
     * @return bool
     */
    private function isDue(string $task, int $intervalSeconds): bool {
        $lastRanAt = Craft::$app->getCache()->get(self::CACHE_KEY_PREFIX . $task);

        return $lastRanAt === false || (time() - $lastRanAt) >= $intervalSeconds;
    }

    /**
     * @param string $task
     * @return void
     */
    private function markRanNow(string $task): void {
        // No expiry: this is a timestamp to compare against, not a
        // cache-hit/miss flag, so letting the backend evict it early
        // under memory pressure would just make the task look overdue
        // sooner than it is — harmless, but there's no reason to invite it.
        Craft::$app->getCache()->set(self::CACHE_KEY_PREFIX . $task, time(), 0);
    }

    /**
     * @param string $task One of `INTERVALS_SECONDS`'s keys.
     * @return void
     */
    private function run(string $task): void {
        match ($task) {
            'prune' => $this->prune(),
            'rollupRecent' => $this->rollupRecent(),
            'refreshDependencies' => Craft::$app->getQueue()->push(new RefreshDependenciesJob()),
            'refreshPlatform' => Craft::$app->getQueue()->push(new RefreshPlatformJob()),
        };
    }

    /**
     * Same seven calls, same order, as `MaintenanceController::
     * actionPrune()` used to make directly — extracted here so that
     * command and this service share one implementation instead of two
     * that could drift apart.
     *
     * @return array{responseTimeHourly: int, responseTimeDaily: int, requestsHourly: int, requestsDaily: int, incidentsDaily: int, incidentsPruned: int, occurrenceBucketsPruned: int}
     */
    public function prune(): array {
        return [
            'responseTimeHourly' => Bouy::getInstance()->getResponseTime()->rollupRawToHourly(),
            'responseTimeDaily' => Bouy::getInstance()->getResponseTime()->rollupHourlyToDaily(),
            'requestsHourly' => Bouy::getInstance()->getRequestVolume()->rollupRawToHourly(),
            'requestsDaily' => Bouy::getInstance()->getRequestVolume()->rollupHourlyToDaily(),
            'incidentsDaily' => Bouy::getInstance()->getIncidents()->rollupHourlyToDaily(),
            'incidentsPruned' => Bouy::getInstance()->getIncidents()->pruneOld(),
            'occurrenceBucketsPruned' => Bouy::getInstance()->getIncidents()->pruneOldOccurrenceBuckets(),
        ];
    }

    /**
     * Same call `MaintenanceController::actionRollupRecent()` used to
     * make directly.
     *
     * @return int
     */
    public function rollupRecent(): int {
        return Bouy::getInstance()->getIncidents()->rollupMinuteToHourly();
    }
}
