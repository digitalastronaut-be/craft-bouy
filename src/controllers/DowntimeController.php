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
 * Class DowntimeController
 *
 * Reachable at `actions/bouy/downtime` by Harbour only — not a CP page,
 * so it's gated by the shared API key rather than a Craft user
 * permission, same as `StatusController`/`ResponseTimesController`.
 * `actionReport()` is the one exception to this plugin's otherwise
 * read-only relationship with Harbour for this data — see
 * `DowntimeService`'s own docblock for why Bouy can only ever learn
 * about an outage after the fact, from Harbour, never observe one live
 * itself.
 *
 * @author      Digitalastronaut
 * @package     Bouy
 * @since       v1.0.0-beta
 */
class DowntimeController extends Controller {
    public $defaultAction = 'index';
    protected array|int|bool $allowAnonymous = ['index', 'report'];

    /**
     * Accepts `start`/`end` (ISO 8601, assumed UTC if no offset is
     * given) query params, same convention as `ResponseTimesController::
     * actionIndex()`.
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

        return $this->asJson(['downtime' => Bouy::getInstance()->getDowntime()->getReportForRange($start, $end)]);
    }

    /**
     * Called by Harbour's `PollingService::poll()` the moment a poll
     * succeeds again after a failing streak — the completed outage
     * window is handed over whole, never opened and closed as two
     * separate calls (Bouy has no way to hear about the first half while
     * it's the one that's down).
     *
     * @return Response
     * @throws UnauthorizedHttpException
     * @throws BadRequestHttpException
     */
    public function actionReport(): Response {
        if (!Bouy::getInstance()->getApiKey()->isValid($this->_bearerToken())) {
            throw new UnauthorizedHttpException('Invalid or missing API key.');
        }

        $this->requirePostRequest();

        $startedAt = $this->_dateParam('startedAt');
        $endedAt = $this->_dateParam('endedAt');

        if ($startedAt === null || $endedAt === null) {
            throw new BadRequestHttpException('Both startedAt and endedAt are required.');
        }

        Bouy::getInstance()->getDowntime()->recordDowntime(
            $startedAt,
            $endedAt,
            (string) $this->request->getRequiredBodyParam('initialFailureStage'),
            $this->request->getBodyParam('initialHttpStatus'),
            (string) $this->request->getRequiredBodyParam('failureStage'),
            $this->request->getBodyParam('httpStatus'),
            $this->request->getBodyParam('message'),
        );

        return $this->asJson(['success' => true]);
    }

    /**
     * @param string $name
     * @return DateTime|null
     */
    private function _dateParam(string $name): ?DateTime {
        $value = $this->request->getQueryParam($name) ?? $this->request->getBodyParam($name);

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
