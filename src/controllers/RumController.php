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

use craft\helpers\Json;
use craft\web\Controller;
use craft\web\Response;

use digitalastronaut\craftbouy\Bouy;

/**
 * Class RumController
 *
 * Reachable at `actions/bouy/rum` — unlike every other controller here,
 * this one is meant to be hit by the public: it's where the browser-side
 * RUM snippet `PluginTrait::rumScriptTag()` injects into every page
 * sends its `navigator.sendBeacon()` payload. No bearer token (there's
 * no way to keep one secret in page-embedded JS) and no CSRF validation
 * (`sendBeacon()` can't carry Craft's token) — the only real "auth" here
 * is that nothing this endpoint does is sensitive: it only ever appends
 * bounded aggregate timing data, never reads or returns anything.
 *
 * @author      Digitalastronaut
 * @package     Bouy
 * @since       v1.0.0-beta
 */
class RumController extends Controller {
    public $defaultAction = 'collect';
    public $enableCsrfValidation = false;
    protected array|int|bool $allowAnonymous = ['collect'];

    /**
     * Legs the beacon may report directly — `appServer`/`cacheHit` are
     * handled separately below since they're derived from the same
     * payload rather than read from it verbatim.
     */
    private const DIRECT_LEGS = ['dns', 'tcp', 'tls', 'ttfb', 'download', 'domProcessing', 'fullLoad'];

    /**
     * Any leg value outside this range is dropped rather than recorded —
     * guards against clock skew, a stalled tab reporting a multi-hour
     * "load", or a tampered beacon skewing the aggregates every other
     * real visitor's sample lands in.
     */
    private const MIN_MS = 0;
    private const MAX_MS = 300_000;

    /**
     * @return Response
     */
    public function actionCollect(): Response {
        $payload = Json::decode($this->request->getRawBody());
        $payload = \is_array($payload) ? $payload : [];

        $responseTime = Bouy::getInstance()->getResponseTime();

        foreach (self::DIRECT_LEGS as $leg) {
            $value = $this->validatedMs($payload[$leg] ?? null);

            if ($value !== null) $responseTime->recordLeg($leg, 'rum', $value);
        }

        $appServerMs = $this->validatedMs($payload['appServer'] ?? null);

        if ($appServerMs !== null) $responseTime->recordLeg('appServer', 'rum', $appServerMs);

        // `appServer` only ever has a value when `PluginTrait::
        // registerResponseTimeTracking()`'s `Server-Timing` header was
        // present on this page view, which only happens on a cache miss
        // — its absence is this page view's cache hit, recorded as a
        // leg of its own so `avgMs` on `cacheHit`'s bucket comes out as
        // the hit ratio directly (see `ResponseTimeService::
        // LEG_BIN_EDGES_MS`).
        $responseTime->recordLeg('cacheHit', 'rum', $appServerMs !== null ? 0 : 1);

        return $this->asRaw('')->setStatusCode(204);
    }

    /**
     * @param mixed $value
     * @return int|null
     */
    private function validatedMs(mixed $value): ?int {
        if (!\is_int($value) && !\is_float($value)) return null;

        $ms = (int) round($value);

        if ($ms < self::MIN_MS || $ms > self::MAX_MS) return null;

        return $ms;
    }
}
