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

namespace digitalastronaut\craftbouy\console\controllers;

use digitalastronaut\craftbouy\Bouy;

use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Class MaintenanceController
 *
 * No longer the only way these four tasks run — `HousekeepingService::
 * maybeRun()` now triggers all four on its own, keyed off "last ran at"
 * timestamps kept in Craft's cache, piggybacking ordinary site/CP traffic
 * the same way `craft\services\Gc` piggybacks on Craft's own request
 * cycle. This controller stays in place for anyone who'd still rather
 * wire up a conventional cron — e.g. a low-traffic site that can't rely
 * on requests arriving often enough, or just a preference for an
 * explicit, guaranteed cadence — and for `actionRollupRecent()`'s case,
 * manually forcing a run.
 *
 * `actionPrune()` and `actionRollupRecent()` delegate to
 * `HousekeepingService::prune()`/`rollupRecent()` rather than calling the
 * lower-level services directly, so this command and the automatic
 * trigger can never drift apart; `actionRefreshDependencies()`/
 * `actionRefreshPlatform()` call `PackagesService::refresh()`/
 * `PlatformService::refresh()` directly and synchronously (unlike the
 * automatic trigger, which pushes `RefreshDependenciesJob`/
 * `RefreshPlatformJob` to the queue instead) since a cron invocation has
 * no visitor's page load to avoid blocking.
 *
 * `actionPrune()` keeps the incidents table (bounded by distinct bugs
 * already, but stale resolved-by-deploy ones shouldn't accumulate
 * forever), the response-time buckets table, the request buckets table,
 * and the slower two tiers of the incident-occurrence buckets table (all
 * bounded by time, via tiered rollup rather than a hard cutoff — see
 * `ResponseTimeService::rollupRawToHourly()`/`rollupHourlyToDaily()`,
 * `RequestVolumeService`'s own pair, and `IncidentsService::
 * rollupHourlyToDaily()`) from growing without limit.
 *
 * The incident-occurrence buckets' *raw* (minute-wide) tier is handled
 * separately, by `actionRollupRecent()` — see that method for why a daily
 * cadence isn't frequent enough for it.
 *
 * @author      Digitalastronaut
 * @package     Bouy
 * @since       v1.0.0-beta
 */
class MaintenanceController extends Controller {
    public $defaultAction = 'prune';

    /**
     * @return int
     */
    public function actionPrune(): int {
        $counts = Bouy::getInstance()->getHousekeeping()->prune();

        $this->stdout(sprintf("Rolled up %d raw response-time bucket(s) into hourly buckets\n", $counts['responseTimeHourly']));
        $this->stdout(sprintf("Rolled up %d hourly response-time bucket(s) into daily buckets\n", $counts['responseTimeDaily']));
        $this->stdout(sprintf("Rolled up %d raw request bucket(s) into hourly buckets\n", $counts['requestsHourly']));
        $this->stdout(sprintf("Rolled up %d hourly request bucket(s) into daily buckets\n", $counts['requestsDaily']));
        $this->stdout(sprintf("Rolled up %d hourly incident-occurrence bucket(s) into daily buckets\n", $counts['incidentsDaily']));
        $this->stdout(sprintf("Pruned %d old incident(s)\n", $counts['incidentsPruned']));
        $this->stdout(sprintf("Pruned %d old incident-occurrence bucket(s)\n", $counts['occurrenceBucketsPruned']));

        return ExitCode::OK;
    }

    /**
     * Intended for a much more frequent cron than `actionPrune()`'s daily
     * one — e.g. every 5 minutes: `php craft bouy/maintenance/rollup-recent`.
     * Rolls up only the incident-occurrence buckets' raw (minute-wide)
     * tier, which is retained for just `IncidentsService::
     * RAW_RETENTION_MINUTES` (30) minutes — far too short a window for a
     * daily cron to keep bounded, unlike every other tier this plugin
     * rolls up, whose retention is measured in hours/days rather than
     * minutes.
     *
     * @return int
     */
    public function actionRollupRecent(): int {
        $rolledUpHourly = Bouy::getInstance()->getHousekeeping()->rollupRecent();

        $this->stdout(sprintf("Rolled up %d raw incident-occurrence bucket(s) into hourly buckets\n", $rolledUpHourly));

        return ExitCode::OK;
    }

    /**
     * For anyone still wiring up a conventional cron, same cadence as
     * `actionPrune()`: `php craft bouy/maintenance/refresh-dependencies`.
     * Otherwise `PackagesService::refresh()` runs the same way this calls
     * it, just queued (via `RefreshDependenciesJob`) rather than inline —
     * see `HousekeepingService`. Either way, OSV/Packagist/npm are never
     * queried from the request that reads the result back: `getReport()`/
     * `getSummaryCounts()` (read by `actions/bouy/packages` and
     * `StatusService::getReport()` respectively) only ever serve whatever
     * the last run of either path wrote.
     *
     * @return int
     */
    public function actionRefreshDependencies(): int {
        Bouy::getInstance()->getPackages()->refresh();

        $summary = Bouy::getInstance()->getPackages()->getSummaryCounts();

        $this->stdout(sprintf(
            "Refreshed dependency audit: %d vulnerable package(s) (%d critical), %d outdated direct dependency/dependencies\n",
            $summary['vulnerablePackageCount'],
            $summary['criticalVulnerabilityCount'],
            $summary['outdatedDirectCount'],
        ));

        return ExitCode::OK;
    }

    /**
     * For anyone still wiring up a conventional cron, same cadence as
     * `actionRefreshDependencies()`: `php craft bouy/maintenance/refresh-platform`.
     * Otherwise `PlatformService::refresh()` runs the same way this calls
     * it, just queued (via `RefreshPlatformJob`) rather than inline — see
     * `HousekeepingService`. Either way, endoflife.date/NVD are never
     * queried from the request that reads the result back: `getReport()`
     * (read by `actions/bouy/platform`) only ever serves whatever the
     * last run of either path wrote.
     *
     * @return int
     */
    public function actionRefreshPlatform(): int {
        Bouy::getInstance()->getPlatform()->refresh();

        $report = Bouy::getInstance()->getPlatform()->getReport();

        foreach ($report['components'] as $component) {
            $this->stdout(sprintf(
                "%s %s: %s (latest %s), %d known vulnerabilit%s\n",
                $component['label'],
                $component['installedVersion'],
                $component['status'],
                $component['latestVersion'] ?? '?',
                $component['vulnerabilities']['count'],
                $component['vulnerabilities']['count'] === 1 ? 'y' : 'ies',
            ));
        }

        return ExitCode::OK;
    }
}
