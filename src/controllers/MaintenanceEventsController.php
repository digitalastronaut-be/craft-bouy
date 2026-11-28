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

namespace digitalastronaut\craftbouy\controllers;

use craft\web\Controller;
use craft\web\Response;

use digitalastronaut\craftbouy\Bouy;

use DateTime;
use DateTimeZone;
use yii\web\BadRequestHttpException;
use yii\web\UnauthorizedHttpException;

/**
 * Class MaintenanceEventsController
 *
 * Reachable at `actions/bouy/maintenance-events` by Harbour only — not a
 * CP page, so it's gated by the shared API key rather than a Craft user
 * permission, same as `StatusController`/`DowntimeController`. Read-only:
 * every event this ever serves was already written by `StatusService::
 * getReport()`/`PackagesService::refresh()` via `MaintenanceEventsService::
 * recordIfChanged()`, not by anything Harbour posts here.
 *
 * @author      Digitalastronaut
 * @package     Bouy
 * @since       v1.0.0-beta
 */
class MaintenanceEventsController extends Controller {
    public $defaultAction = 'index';
    protected array|int|bool $allowAnonymous = ['index'];

    /**
     * Accepts `start`/`end` (ISO 8601, assumed UTC if no offset is given)
     * query params, same convention as `DowntimeController::actionIndex()`.
     *
     * @return Response
     * @throws UnauthorizedHttpException
     * @throws BadRequestHttpException
     */
    public function actionIndex(): Response {
        if (!Bouy::getInstance()->getApiKey()->isValid($this->_bearerToken())) {
            throw new UnauthorizedHttpException('Invalid or missing API key.');
        }

        $start = $this->_dateParam('start');
        $end = $this->_dateParam('end');

        if ($start === null || $end === null) {
            throw new BadRequestHttpException('Both start and end are required.');
        }

        return $this->asJson(['events' => Bouy::getInstance()->getMaintenanceEvents()->getReportForRange($start, $end)]);
    }

    /**
     * @param string $name
     * @return DateTime|null
     */
    private function _dateParam(string $name): ?DateTime {
        $value = $this->request->getQueryParam($name);

        return $value !== null ? new DateTime($value, new DateTimeZone('UTC')) : null;
    }

    /**
     * @return string|null
     */
    private function _bearerToken(): ?string {
        $header = $this->request->getHeaders()->get('Authorization');

        if ($header === null || !str_starts_with($header, 'Bearer ')) return null;

        return substr($header, 7);
    }
}
