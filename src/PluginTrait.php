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

namespace digitalastronaut\craftbouy;

use Craft;
use craft\events\ExceptionEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\web\Application;
use craft\web\ErrorHandler;
use craft\web\Request;
use craft\web\Response;
use craft\web\TemplateResponseFormatter;
use craft\web\UrlManager;

use yii\base\Event;

/**
 * Class PluginTrait
 *
 * @author      Digitalastronaut
 * @package     Bouy
 * @since       v1.0.0-beta
 */
trait PluginTrait {
    /**
     * @return void
     */
    protected function registerEvents(): void {
        $this->registerErrorHandling();
        $this->registerResponseTimeTracking();
        $this->maybeRunHousekeeping();

        if (Craft::$app->request->isCpRequest) $this->registerCpEvents();
    }

    /**
     * Gives `HousekeepingService::maybeRun()` a chance to run its four
     * overdue tasks on this request — see that class for why this is a
     * direct, synchronous call made from here (during this plugin's own
     * `init()`) rather than something registered on a later event.
     * Skipped for console requests: `craft\console\Request::
     * getIsConsoleRequest()` only exists so this doesn't needlessly fire
     * on every single invocation of an unrelated console command, not
     * because console traffic wouldn't otherwise be a fine trigger too
     * — `MaintenanceController` remains this plugin's own console
     * entry point for anyone who'd still rather wire up a conventional
     * cron.
     *
     * Also skipped while `!$this->isInstalled`: `craft\services\Plugins::
     * installPlugin()` constructs this plugin (running `init()`, and thus
     * this) *before* calling `Plugin::install()`, so on a brand-new
     * install this would otherwise query `rollupRecent()`'s tables before
     * the install migration has created them.
     *
     * @return void
     */
    protected function maybeRunHousekeeping(): void {
        if (!$this->isInstalled) return;
        if (Craft::$app->getRequest()->getIsConsoleRequest()) return;

        Bouy::getInstance()->getHousekeeping()->maybeRun();
    }

    /**
     * Stamps the outgoing response with a `Server-Timing` header carrying
     * this request's own wall-clock duration, and injects the RUM beacon
     * snippet into the page — gated to real front-end site requests
     * (CP/console traffic isn't "the site's response time" in the sense
     * this is meant to track), and excluding Bouy's own `actions/bouy/*`
     * endpoints so Harbour's polling traffic/the beacon's own ingestion
     * call can't skew real-visitor timing.
     *
     * Used to write straight to the response-time bucket table from
     * here on every request. It doesn't anymore — only the browser
     * beacon (`RumController::actionCollect()`) does, since this PHP-only
     * hook can never fire for a request nginx/a CDN served from cache.
     * What this hook adds instead is exactly what makes the browser-side
     * measurement useful: the `Server-Timing` header lets the beacon
     * read *this* request's backend processing time via `performance.
     * getEntriesByType('navigation')[0].serverTiming` (see the RUM
     * snippet below) — present only on a cache miss, so its absence on a
     * cache hit becomes a free signal of which one happened — and it's
     * the thing that makes sure the beacon snippet itself ends up baked
     * into the page *before* nginx/a CDN caches it, since both effects
     * happen on `Response::EVENT_AFTER_PREPARE`, before Craft hands bytes
     * off to whatever's downstream.
     *
     * Deliberately `EVENT_AFTER_PREPARE`, not the earlier `EVENT_BEFORE_SEND`
     * — Yii's `Response::send()` fires `EVENT_BEFORE_SEND`, *then* calls
     * `prepare()` (which is what actually populates `$response->content`
     * from `$response->data` for a template response), *then* fires
     * `EVENT_AFTER_PREPARE`. Registering on `EVENT_BEFORE_SEND` means
     * `$response->content` is still empty when this runs — the header
     * still gets set (headers aren't touched by `prepare()`), but the
     * snippet injection silently has nothing to inject into.
     *
     * Also where `RequestVolumeService::recordRequest()` gets called,
     * gated by `isDocumentResponse()` — a real atomic DB write per
     * matching request, unlike the header/snippet work above. That's a
     * deliberate difference from response-time tracking's own history
     * (see this method's earlier paragraph): a request count has no RUM
     * equivalent to measure it from instead, and the PHP-side blind spot
     * that made per-request DB writes worth dropping for *timing*
     * (invisible to a cache hit) is exactly the gap this metric is meant
     * to be combined with `cacheHit` to estimate, not hidden from.
     *
     * @return void
     */
    protected function registerResponseTimeTracking(): void {
        $request = Craft::$app->getRequest();

        if (!$request->getIsSiteRequest()) return;
        if (str_starts_with($request->getFullPath(), 'actions/bouy/')) return;

        Event::on(
            Response::class,
            Response::EVENT_AFTER_PREPARE,
            function(Event $event) use ($request) {
                /** @var Response $response */
                $response = $event->sender;
                $durationMs = (int) round((microtime(true) - YII_BEGIN_TIME) * 1000);

                $response->getHeaders()->set('Server-Timing', "app;dur={$durationMs}");

                $this->injectRumSnippet($response);

                if ($this->isDocumentResponse($request, $response)) {
                    Bouy::getInstance()->getRequestVolume()->recordRequest();
                }
            }
        );
    }

    /**
     * A "document" request, for `RequestVolumeService`'s purposes: a
     * real top-level page navigation PHP actually rendered — not an
     * asset, not an `actions/*` call (even one that happens to render
     * HTML, e.g. a Sprig/htmx partial re-render), not a redirect or
     * error response. The same shape of request the RUM beacon's own
     * `window.onload` would fire for, so the resulting count stays
     * comparable to `cacheHit`'s own RUM-sourced ratio rather than
     * mixing in traffic that ratio was never measured over.
     *
     * `TemplateResponseFormatter::FORMAT` (`'template'`), not `Response::
     * FORMAT_HTML` — that's what `craft\web\Response::$format` actually
     * holds for a normal `renderTemplate()` response by the time
     * `EVENT_AFTER_PREPARE` fires; `craft\web\Response` only normalizes
     * it to `FORMAT_HTML` inside its own `redirect()`, which this
     * doesn't go through. `FORMAT_HTML` is kept alongside it for
     * whatever explicitly sets that format directly (e.g. `asRaw()`).
     *
     * @param Request $request
     * @param Response $response
     * @return bool
     */
    private function isDocumentResponse(Request $request, Response $response): bool {
        return $request->getMethod() === 'GET'
            && !$request->getIsActionRequest()
            && \in_array($response->format, [TemplateResponseFormatter::FORMAT, Response::FORMAT_HTML], true)
            && $response->statusCode >= 200 && $response->statusCode < 300;
    }

    /**
     * Inserts the RUM beacon `<script>` immediately before the last
     * `</body>` in an HTML, successful response — skipped for anything
     * that isn't one (a redirect, a JSON/feed response, an error page),
     * and idempotent against being registered twice on the same content.
     *
     * @param Response $response
     * @return void
     */
    private function injectRumSnippet(Response $response): void {
        if ($response->statusCode < 200 || $response->statusCode >= 300) return;

        $content = $response->content;

        if (!\is_string($content) || $content === '' || str_contains($content, 'data-bouy-rum')) return;

        $pos = mb_strripos($content, '</body>');

        if ($pos === false) return;

        $response->content = mb_substr($content, 0, $pos) . $this->rumScriptTag() . mb_substr($content, $pos);
    }

    /**
     * The RUM beacon itself: on `load`, reads the page's one
     * `PerformanceNavigationTiming` entry and `sendBeacon()`s the
     * dns/tcp/tls/ttfb/download/domProcessing/fullLoad breakdown (plus
     * the backend's own `Server-Timing` duration, if present — a cache
     * hit never carries one) to `RumController::actionCollect()`.
     * Deferred one tick past `load` via `setTimeout(…, 0)` — per the
     * Navigation Timing spec, `loadEventEnd` isn't populated until the
     * `load` event's own listeners have all finished running, so reading
     * it synchronously *inside* one of those listeners can still see 0.
     * Wrapped in a try/catch and a `performance`/`sendBeacon` feature
     * check so a browser missing either API just silently sends nothing.
     *
     * @return string
     */
    private function rumScriptTag(): string {
        return <<<HTML
        <script data-bouy-rum>(function(){"use strict";if(!window.performance||typeof performance.getEntriesByType!=="function"||typeof navigator.sendBeacon!=="function")return;window.addEventListener("load",function(){setTimeout(function(){try{var nav=performance.getEntriesByType("navigation")[0];if(!nav)return;var appServerEntry=(nav.serverTiming||[]).find(function(e){return e.name==="app";});var payload={dns:nav.domainLookupEnd-nav.domainLookupStart,tcp:nav.connectEnd-nav.connectStart,tls:nav.secureConnectionStart>0?nav.connectEnd-nav.secureConnectionStart:0,ttfb:nav.responseStart-nav.startTime,download:nav.responseEnd-nav.responseStart,domProcessing:nav.domComplete-nav.domInteractive,fullLoad:nav.loadEventEnd-nav.startTime,appServer:appServerEntry?appServerEntry.duration:null};navigator.sendBeacon("/actions/bouy/rum",JSON.stringify(payload));}catch(e){}},0);});})();</script>
        HTML;
    }

    /**
     * Pings Harbour whenever this site hits an unhandled server error.
     * Registered unconditionally (not gated to site requests) — a CP
     * request can hit a 500 just as easily as a front-end one, and
     * `craft\web\ErrorHandler` covers both (console errors go through a
     * separate handler and aren't covered here).
     *
     * @return void
     */
    protected function registerErrorHandling(): void {
        Event::on(
            ErrorHandler::class,
            ErrorHandler::EVENT_BEFORE_HANDLE_EXCEPTION,
            function(ExceptionEvent $event) {
                Bouy::getInstance()->getAlert()->reportError($event->exception);
            }
        );
    }

    /**
     * @return void
     */
    protected function registerCpEvents(): void {
        $this->registerCpRoutes();
    }

    /**
     * @return void
     */
    protected function registerCpRoutes(): void {
        Event::on(
            UrlManager::class,
            UrlManager::EVENT_REGISTER_CP_URL_RULES,
            function(RegisterUrlRulesEvent $event) {
                $event->rules['bouy/settings'] = 'bouy/settings/index';
            }
        );
    }
}
