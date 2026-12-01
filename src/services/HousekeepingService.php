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

use Throwable;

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
 * `refreshDependencies`/`refreshPlatform` are additionally keyed off a
 * cheap fingerprint of what each actually audits (see
 * {@see currentFingerprint()}) — a changed fingerprint makes `isDue()`
 * treat the task as overdue regardless of how little time has passed
 * since it last ran. Without that, a `composer update`/`npm install`
 * (or a PHP/database engine upgrade) deployed mid-interval would sit
 * invisible to Harbour for up to a full day: Harbour reads Bouy's
 * reports live (see `PackagesService`/`PlatformService`'s own
 * docblocks), but those are themselves only ever as fresh as this
 * task's last run. Deploys are exactly the moment this data is most
 * worth seeing promptly, so the next request after one now triggers a
 * real refresh instead of waiting out the rest of the interval.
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
     * Keyed identically to `CACHE_KEY_PREFIX`, just the fingerprint this
     * task's inputs had as of its last run rather than when that run
     * happened — see {@see currentFingerprint()}.
     */
    private const CACHE_KEY_FINGERPRINT_PREFIX = 'bouy.housekeeping.lastFingerprint.';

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
     * Due once the elapsed-time check says so, same as before, or as soon
     * as this task carries a fingerprint ({@see currentFingerprint()})
     * that's changed since its last run, regardless of how little time
     * has passed since then — see this class's own docblock for why.
     *
     * @param string $task
     * @param int $intervalSeconds
     * @return bool
     */
    private function isDue(string $task, int $intervalSeconds): bool {
        $lastRanAt = Craft::$app->getCache()->get(self::CACHE_KEY_PREFIX . $task);

        if ($lastRanAt === false || (time() - $lastRanAt) >= $intervalSeconds) {
            return true;
        }

        return $this->fingerprintChanged($task);
    }

    /**
     * Whether `$task`'s current fingerprint differs from the one it had
     * as of its last run — always `false` for a task `currentFingerprint()`
     * doesn't track (`prune`/`rollupRecent`, both purely time-based) and
     * for the first run of a tracked one (nothing to differ from yet;
     * `isDue()` already returns `true` for that case via `$lastRanAt ===
     * false` before this is even reached).
     *
     * @param string $task
     * @return bool
     */
    private function fingerprintChanged(string $task): bool {
        $fingerprint = $this->currentFingerprint($task);

        if ($fingerprint === null) return false;

        $lastFingerprint = Craft::$app->getCache()->get(self::CACHE_KEY_FINGERPRINT_PREFIX . $task);

        return $lastFingerprint !== $fingerprint;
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

        $fingerprint = $this->currentFingerprint($task);

        // Only written for a task `currentFingerprint()` actually tracks —
        // leaving the other two's fingerprint cache key untouched (it's
        // never read for them either, via `fingerprintChanged()`'s own
        // null check) rather than storing a meaningless placeholder value.
        if ($fingerprint !== null) {
            Craft::$app->getCache()->set(self::CACHE_KEY_FINGERPRINT_PREFIX . $task, $fingerprint, 0);
        }
    }

    /**
     * The cheap, no-outbound-call signal that `$task`'s next run would
     * actually find something new to report, computed from exactly the
     * same inputs that run reads: `refreshDependencies` audits
     * `composer.lock`/`package-lock.json` (`PackagesService::
     * parseComposerLock()`/`parseNpmLock()`), `refreshPlatform` audits
     * `PHP_VERSION` and the installed database engine/version
     * (`PlatformService::refresh()`). `null` for `prune`/`rollupRecent`,
     * which have no such "did the input change" signal worth computing —
     * both just roll up whatever's accumulated since last time regardless
     * of what changed, so they stay purely time-based.
     *
     * @param string $task
     * @return string|null
     */
    private function currentFingerprint(string $task): ?string {
        return match ($task) {
            'refreshDependencies' => $this->lockfileFingerprint(),
            'refreshPlatform' => $this->platformFingerprint(),
            default => null,
        };
    }

    /**
     * `mtime:size` for `composer.lock` and `package-lock.json`, whichever
     * of the two exist — a deploy that changes either lockfile's content
     * changes its mtime (a fresh checkout/extract, same as any other
     * changed file) and almost always its size too, and neither stat
     * needs the file's content actually read, unlike hashing it would.
     * `'absent'` stands in for a lockfile that doesn't exist, so a site
     * with no npm lockfile at all doesn't read as "unchanged" forever by
     * comparing against a previous `0:0`-shaped false reading.
     *
     * @return string
     */
    private function lockfileFingerprint(): string {
        return implode('|', [
            $this->fileFingerprint(Craft::getAlias('@root') . '/composer.lock'),
            $this->fileFingerprint(Craft::getAlias('@root') . '/package-lock.json'),
        ]);
    }

    /**
     * @param string $path
     * @return string
     */
    private function fileFingerprint(string $path): string {
        if (!is_file($path)) return 'absent';

        return filemtime($path) . ':' . filesize($path);
    }

    /**
     * `PHP_VERSION` plus the installed database engine's own label and
     * server version, the exact two values `PlatformService::refresh()`
     * audits. Wrapped in its own try/catch (unlike `lockfileFingerprint()`,
     * which can't throw) since this runs during this plugin's own
     * `init()` on every request — `getServerVersion()` reads back a PDO
     * attribute Craft's connection has already cached by then, not a new
     * round trip, but there's no reason to let a request where that
     * assumption somehow doesn't hold fail the whole bootstrap over a
     * housekeeping check. Falls back to `'unknown'` rather than `null`,
     * so a transient failure here reads as "unchanged" (not fingerprint-
     * tracked) rather than forcing a refresh.
     *
     * @return string
     */
    private function platformFingerprint(): string {
        try {
            $db = Craft::$app->getDb();

            return PHP_VERSION . '|' . $db->getDriverLabel() . '|' . $db->getSchema()->getServerVersion();
        } catch (Throwable $e) {
            Craft::warning("Couldn't compute platform fingerprint: {$e->getMessage()}", __METHOD__);

            return 'unknown';
        }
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
