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

use craft\helpers\DateTimeHelper;
use craft\web\Controller;
use craft\web\Response;

use digitalastronaut\craftbouy\Bouy;
use digitalastronaut\craftbouy\services\ResponseTimeService;

use DateTime;
use DateTimeZone;
use yii\web\UnauthorizedHttpException;

/**
 * Class RequestVolumeController
 *
 * Reachable at `actions/bouy/request-volume` by Harbour only — not a CP
 * page, so it's gated by the shared API key rather than a Craft user
 * permission, same as `ResponseTimesController`.
 *
 * @author      Digitalastronaut
 * @package     Bouy
 * @since       v1.0.0-beta
 */
class RequestVolumeController extends Controller {
    public $defaultAction = 'index';
    protected array|int|bool $allowAnonymous = ['index'];

    /**
     * Same optional `start`/`end` contract as `ResponseTimesController::
     * actionIndex()` — defaults to the last `ResponseTimeService::
     * REPORT_HOURS` when either is omitted, for the same reason: an
     * existing caller that never passes a range keeps seeing the same
     * default window every other range-based endpoint here uses.
     *
     * @return Response
     * @throws UnauthorizedHttpException
     */
    public function actionIndex(): Response {
        if (!Bouy::getInstance()->getApiKey()->isValid($this->_bearerToken())) {
            throw new UnauthorizedHttpException('Invalid or missing API key.');
        }

        $end = $this->_dateParam('end') ?? DateTimeHelper::currentUTCDateTime();
        $start = $this->_dateParam('start') ?? (clone $end)->modify('-' . ResponseTimeService::REPORT_HOURS . ' hours');

        $report = Bouy::getInstance()->getRequestVolume()->getReportForRange($start, $end);

        return $this->asJson([
            'buckets' => $report['points'],
            'resolutionMinutes' => $report['resolutionMinutes'],
        ]);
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
