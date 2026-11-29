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

namespace digitalastronaut\craftbouy\jobs;

use Craft;
use craft\queue\BaseJob;

use digitalastronaut\craftbouy\Bouy;

/**
 * Class RefreshPlatformJob
 *
 * The queued form of `MaintenanceController::actionRefreshPlatform()` —
 * pushed by `HousekeepingService::maybeRun()` once a day's worth of
 * ordinary traffic has gone by, so the endoflife.date/NVD calls in
 * `PlatformService::refresh()` never run inline on a visitor's own
 * request. Left to the queue's normal failure handling (visible/retryable
 * in the CP's queue manager) rather than swallowing errors itself —
 * unlike `NotifyNewIncidentJob`, a failed run here is worth knowing about.
 *
 * @author      Digitalastronaut
 * @package     Bouy
 * @since       v1.0.0-beta
 */
class RefreshPlatformJob extends BaseJob {
    /**
     * @inheritdoc
     */
    public function execute($queue): void {
        Bouy::getInstance()->getPlatform()->refresh();
    }

    /**
     * @inheritdoc
     */
    protected function defaultDescription(): ?string {
        return Craft::t('bouy', 'Auditing PHP/database platform versions');
    }
}
