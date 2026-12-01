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
use craft\helpers\App;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\Json;

use digitalastronaut\craftbouy\helpers\Table;

use Throwable;
use yii\db\JsonExpression;

/**
 * Class PlatformService
 *
 * Audits this site's PHP version and whichever database engine it
 * actually runs against two free, non-package-manager sources neither
 * `PackagesService` (Composer/npm, via OSV/Packagist/npm) nor Craft's own
 * `Updates` service (Craft/plugins) can reach: endoflife.date (latest
 * version + end-of-life status) and the NVD CVE API (known
 * vulnerabilities, matched by CPE). All the outbound work happens in
 * `refresh()`, run from a daily cron (`MaintenanceController::
 * actionRefreshPlatform()`); `getReport()` only ever reads back what that
 * last wrote — the same split every other audited-data service in this
 * plugin already keeps.
 *
 * @author      Digitalastronaut
 * @package     Bouy
 * @since       v1.0.0-beta
 */
class PlatformService extends Component {
    /**
     * The fixed set of products this plugin knows how to audit — PHP
     * plus every database engine `Craft::$app->getDb()->getDriverLabel()`
     * can report (`MySQL`/`MariaDB`/`PostgreSQL`), keyed by that same
     * label so `refresh()` can pick the one row relevant to *this* site
     * with a single lookup. `endOfLifeSlug` is endoflife.date's own
     * product identifier (`endoflife.date/api/{slug}.json`); `cpeVendor`/
     * `cpeProduct` build the NVD CPE name (`cpe:2.3:a:{vendor}:{product}:
     * {version}:*:*:*:*:*:*:*`) — confirmed against NVD's own CPE
     * dictionary that MySQL's vendor is `oracle`, not the seemingly
     * obvious `mysql` (Oracle owns and ships MySQL under its own vendor
     * namespace there); the other three are the expected `vendor ===
     * product` pairing.
     */
    private const PRODUCTS = [
        'PHP' => ['label' => 'PHP', 'endOfLifeSlug' => 'php', 'cpeVendor' => 'php', 'cpeProduct' => 'php'],
        'MySQL' => ['label' => 'MySQL', 'endOfLifeSlug' => 'mysql', 'cpeVendor' => 'oracle', 'cpeProduct' => 'mysql'],
        'MariaDB' => ['label' => 'MariaDB', 'endOfLifeSlug' => 'mariadb', 'cpeVendor' => 'mariadb', 'cpeProduct' => 'mariadb'],
        'PostgreSQL' => ['label' => 'PostgreSQL', 'endOfLifeSlug' => 'postgresql', 'cpeVendor' => 'postgresql', 'cpeProduct' => 'postgresql'],
    ];

    /**
     * A product's EOL cycle counts as "ending soon" once its `eol` date
     * falls within this many days — long enough to actually plan a
     * database/PHP upgrade around, short enough that "ending soon" still
     * means something.
     */
    private const ENDING_SOON_DAYS = 90;

    /**
     * The only place this plugin makes outbound calls to endoflife.date/
     * NVD — audits exactly two products every run (PHP, always; the one
     * database engine this site's own `Craft::$app->getDb()` reports),
     * never all four `PRODUCTS` entries at once. Intended for a daily
     * cron (`MaintenanceController::actionRefreshPlatform()`), never a
     * web request — NVD in particular is rate-limited (5 req/30s
     * unauthenticated), and nothing here needs poll-time freshness.
     *
     * @return void
     */
    public function refresh(): void {
        $components = [
            $this->auditComponent(self::PRODUCTS['PHP'], PHP_VERSION),
            $this->auditComponent(self::PRODUCTS[Craft::$app->getDb()->getDriverLabel()], Craft::$app->getDb()->getSchema()->getServerVersion()),
        ];

        $report = ['components' => $components];
        $refreshedAt = Db::prepareDateForDb(DateTimeHelper::currentUTCDateTime());
        // Wrapped explicitly for the same `upsert()`-vs-`insert()` JSON-
        // typecast reason `PackagesService::refresh()`'s own call already
        // documents.
        $reportParam = new JsonExpression($report);

        Craft::$app->getDb()->createCommand()->upsert(
            Table::BOUY_PLATFORM_REPORTS,
            ['id' => 1, 'report' => $reportParam, 'refreshedAt' => $refreshedAt],
            ['report' => $reportParam, 'refreshedAt' => $refreshedAt],
        )->execute();
    }

    /**
     * Reads back whatever `refresh()` last wrote — never makes an
     * outbound call itself, same split `PackagesService::getReport()`
     * already keeps.
     *
     * @return array{components: array<int, array{product: string, label: string, installedVersion: string, latestVersion: string|null, latestPatchVersion: string|null, cycle: string|null, eol: string|false|null, status: string, vulnerabilities: array{count: int, criticalCount: int, highCount: int, mediumCount: int, lowCount: int, unknownCount: int, items: array<int, array{id: string, description: string|null, severity: string|null, score: float|null, url: string}>}}>}
     */
    public function getReport(): array {
        $row = (new Query())
            ->select(['report'])
            ->from([Table::BOUY_PLATFORM_REPORTS])
            ->where(['id' => 1])
            ->scalar();

        // Same `Query`/`one()` Yii2 "false means nothing matched" quirk
        // `PackagesService::getReport()`'s own `one()` call already works
        // around, just the scalar-column version of it.
        if ($row === false || $row === null) return ['components' => []];

        return ['components' => Json::decode($row)['components'] ?? []];
    }

    /**
     * @param array{label: string, endOfLifeSlug: string, cpeVendor: string, cpeProduct: string} $product One of `PRODUCTS`' entries.
     * @param string $rawVersion `PHP_VERSION`, or the database's own raw (pre-`App::normalizeVersion()`) server version string.
     * @return array{product: string, label: string, installedVersion: string, latestVersion: string|null, latestPatchVersion: string|null, cycle: string|null, eol: string|false|null, status: string, vulnerabilities: array{count: int, criticalCount: int, highCount: int, mediumCount: int, lowCount: int, unknownCount: int, items: array<int, array{id: string, description: string|null, severity: string|null, score: float|null, url: string}>}}
     */
    private function auditComponent(array $product, string $rawVersion): array {
        $version = $this->extractBaseVersion($rawVersion);
        $endOfLife = $this->endOfLifeInfo($product['endOfLifeSlug'], $version);

        return [
            'product' => $product['endOfLifeSlug'],
            'label' => $product['label'],
            'installedVersion' => $version,
            'latestVersion' => $endOfLife['latestVersion'] ?? null,
            'latestPatchVersion' => $endOfLife['latestPatchVersion'] ?? null,
            'cycle' => $endOfLife['cycle'] ?? null,
            'eol' => $endOfLife['eol'] ?? null,
            'status' => $endOfLife['status'] ?? 'unknown',
            'vulnerabilities' => $this->vulnerabilitySummary($product['cpeVendor'], $product['cpeProduct'], $version),
        ];
    }

    /**
     * Extracts just the leading `major[.minor[.patch]]` run from a raw
     * version string — deliberately *not* `App::normalizeVersion()`,
     * which picks "the highest version-like substring found anywhere" in
     * the string and so mis-parses a vendor build suffix like Percona
     * Server for MySQL's `-37` (verified: `normalizeVersion('8.0.46-37')`
     * returns `'37'`, treating the bare build number as a bigger version
     * than the real `8.0.46` — PHP's own `version_compare()` has no
     * notion of what a trailing `-NN` means, so the "pick the highest"
     * heuristic just picks wrong). Anchored at the start and stops at the
     * first non-digit/non-dot character instead, so anything after a
     * `-`/`+`/space is simply ignored rather than considered a second
     * candidate version.
     *
     * @param string $version
     * @return string
     */
    private function extractBaseVersion(string $version): string {
        return preg_match('/^\D*(\d+(?:\.\d+){0,2})/', $version, $matches) ? $matches[1] : $version;
    }

    /**
     * Finds `$version`'s own release cycle on endoflife.date — used for
     * `eol`/`status`, since "is my current line still supported" is
     * inherently about the line installed, never the newest one — and
     * separately resolves `latestVersion` to the newest version of this
     * product *overall*, across every cycle, not just the installed
     * one's own. Tries the `{major}.{minor}` cycle first when matching
     * `$version`'s own line, then falls back to `{major}` alone —
     * confirmed this covers both schemes endoflife.date actually uses
     * across these four products: PHP/MySQL/MariaDB cycle by
     * major.minor (e.g. `8.3`, `8.0`, `10.11`), PostgreSQL cycles by
     * major alone (e.g. `17`, `18`).
     *
     * @param string $slug One of `PRODUCTS`' `endOfLifeSlug` values.
     * @param string $version As returned by `extractBaseVersion()`.
     * @return array{cycle: string, latestVersion: string, latestPatchVersion: string, eol: string|false, status: string}|null `null` if the product couldn't be fetched, or no matching cycle was found.
     */
    private function endOfLifeInfo(string $slug, string $version): ?array {
        try {
            $response = Craft::createGuzzleClient()->get("https://endoflife.date/api/{$slug}.json", ['timeout' => 15]);
            $cycles = Json::decode((string) $response->getBody());
        } catch (Throwable $e) {
            Craft::warning("Couldn't fetch endoflife.date data for {$slug}: {$e->getMessage()}", __METHOD__);

            return null;
        }

        if (!is_array($cycles) || empty($cycles)) return null;

        $parts = explode('.', $version);
        $candidates = isset($parts[1]) ? ["{$parts[0]}.{$parts[1]}", $parts[0]] : [$parts[0]];

        $cycle = null;
        foreach ($candidates as $candidate) {
            $cycle = current(array_filter($cycles, static fn(array $c): bool => ($c['cycle'] ?? null) === $candidate)) ?: null;
            if ($cycle !== null) break;
        }

        if ($cycle === null) return null;

        // endoflife.date uses the literal JSON boolean `false` (not a
        // date string) for "no end-of-life date has been set yet" — kept
        // as-is (not coerced to null) so that distinction survives into
        // the stored report, same as the source data represents it.
        $eol = $cycle['eol'] ?? false;

        // endoflife.date's own array is newest-cycle-first (confirmed
        // across all four products this plugin tracks) — the first
        // entry's own `latest` is therefore the newest version of this
        // product overall, which may belong to an entirely different
        // (newer) cycle than `$cycle` itself, e.g. PHP 8.4.18 installed
        // while 8.6.0 is already out. Deliberately *not* `$cycle['latest']`
        // here, which would only ever report a same-line patch bump and
        // silently hide a newer major/minor line existing at all —
        // `MonitorsController::platformUpdateHtml()` (Harbour) is what
        // actually surfaces that distinction, by comparing the installed
        // version against this same overall-latest value.
        $latestVersion = $cycles[0]['latest'] ?? $version;

        return [
            'cycle' => $cycle['cycle'],
            'latestVersion' => $latestVersion,
            // Unlike `$latestVersion` above, this *is* `$cycle['latest']`
            // — the newest release within the installed cycle only, e.g.
            // 8.3.18 while 8.3.14 is installed and 8.4.2 is already out.
            // Exists for Harbour's own per-component version-tracking
            // setting (`phpVersionTracking`/`mysqlVersionTracking`):
            // "patch" mode diffs against this field instead of
            // `latestVersion`, so a newer major/minor line most hosting
            // providers won't offer yet never shows as "needs an update"
            // — only an actual same-line patch does.
            'latestPatchVersion' => $cycle['latest'] ?? $version,
            'eol' => $eol,
            'status' => $this->eolStatus($eol),
        ];
    }

    /**
     * @param string|false $eol
     * @return string `eol`, `endingSoon`, or `supported`.
     */
    private function eolStatus(string|false $eol): string {
        if ($eol === false) return 'supported';

        $eolDate = DateTimeHelper::toDateTime($eol);

        // `toDateTime()` returns `false` for anything it can't parse —
        // treat that the same as "no EOL date set" rather than letting a
        // malformed date silently compare as truthy below.
        if ($eolDate === false) return 'supported';

        $now = DateTimeHelper::currentUTCDateTime();

        if ($eolDate <= $now) return 'eol';

        // `DateTime::modify()` mutates in place — `$now` isn't read
        // again afterward, so reusing it here rather than cloning first
        // is safe, but doing the clamp as its own statement (not inline
        // in the comparison above) keeps that not being an accident.
        $endingSoonThreshold = (clone $now)->modify('+' . self::ENDING_SOON_DAYS . ' days');

        return $eolDate <= $endingSoonThreshold ? 'endingSoon' : 'supported';
    }

    /**
     * How many individual CVEs {@see vulnerabilitySummary()} keeps in its
     * `items` list, most severe first — same cap, same reasoning,
     * `Bouy\IncidentsService::LIMIT` already applies to its own report:
     * a single CPE can carry 50+ historical entries (see this method's
     * own docblock), far more than anyone's actually going to read one
     * by one.
     */
    private const int VULNERABILITY_LIST_LIMIT = 50;

    /**
     * Queries NVD's CVE API for every CVE on file against this exact
     * CPE (`cpe:2.3:a:{vendor}:{product}:{version}:*:*:*:*:*:*:*`) —
     * confirmed a single version's CPE can carry 50+ historical entries
     * (NVD matches by version range, not "introduced in this exact
     * version", so this includes everything ever filed against the whole
     * minor/major line that was still open as of this version). Reduces
     * to severity counts for the bulk of them, but also keeps the
     * `VULNERABILITY_LIST_LIMIT` most severe as individual `items` —
     * Harbour's "Vulnerabilities" column slideout reads those, the
     * element-index column itself only ever reads the counts. Degrades
     * to an all-zero summary on any request failure, same `try/catch` +
     * `Craft::warning()` fallback `PackagesService::
     * queryVulnerabilities()` already uses for OSV.
     *
     * An `NVD_API_KEY` env var, if set, is sent as the `apiKey` header
     * for the higher authenticated rate limit (50 req/30s vs. 5) — purely
     * optional, since this only ever makes 2 calls per daily run either
     * way.
     *
     * @param string $cpeVendor
     * @param string $cpeProduct
     * @param string $version
     * @return array{count: int, criticalCount: int, highCount: int, mediumCount: int, lowCount: int, unknownCount: int, items: array<int, array{id: string, description: string|null, severity: string|null, score: float|null, url: string}>}
     */
    private function vulnerabilitySummary(string $cpeVendor, string $cpeProduct, string $version): array {
        $counts = ['count' => 0, 'criticalCount' => 0, 'highCount' => 0, 'mediumCount' => 0, 'lowCount' => 0, 'unknownCount' => 0];
        $items = [];

        $apiKey = App::env('NVD_API_KEY');
        $headers = $apiKey ? ['apiKey' => $apiKey] : [];

        try {
            $cpeName = "cpe:2.3:a:{$cpeVendor}:{$cpeProduct}:{$version}:*:*:*:*:*:*:*";

            $response = Craft::createGuzzleClient()->get('https://services.nvd.nist.gov/rest/json/cves/2.0', [
                'query' => ['cpeName' => $cpeName],
                'headers' => $headers,
                'timeout' => 20,
            ]);

            $vulnerabilities = Json::decode((string) $response->getBody())['vulnerabilities'] ?? [];
        } catch (Throwable $e) {
            Craft::warning("Couldn't query NVD for {$cpeVendor}:{$cpeProduct} {$version}: {$e->getMessage()}", __METHOD__);

            return [...$counts, 'items' => $items];
        }

        foreach ($vulnerabilities as $vulnerability) {
            $counts['count']++;

            $cve = $vulnerability['cve'];
            ['severity' => $severity, 'score' => $score] = $this->nvdMetrics($cve['metrics'] ?? []);

            match ($severity) {
                'CRITICAL' => $counts['criticalCount']++,
                'HIGH' => $counts['highCount']++,
                'MEDIUM' => $counts['mediumCount']++,
                'LOW' => $counts['lowCount']++,
                default => $counts['unknownCount']++,
            };

            $items[] = [
                'id' => $cve['id'],
                'description' => $this->nvdDescription($cve['descriptions'] ?? []),
                'severity' => $severity !== null ? strtolower($severity) : null,
                'score' => $score,
                'url' => "https://nvd.nist.gov/vuln/detail/{$cve['id']}",
            ];
        }

        return [...$counts, 'items' => $this->topVulnerabilityItems($items)];
    }

    /**
     * NVD carries up to three CVSS metric versions per CVE
     * (`cvssMetricV31`/`cvssMetricV30`/`cvssMetricV2`, newest first) —
     * newer CVEs often lack the older ones and vice versa, so this tries
     * each in turn and uses the first one present, same "don't assume
     * every record has the newest shape" reasoning `PackagesService::
     * severityFor()` already applies to OSV's own inconsistent severity
     * reporting. Returns `severity` and `score` together (not two
     * separate lookups) since both live on the exact same matched
     * metric object — `vulnerabilitySummary()` needs both per CVE now
     * (counts by severity, `items` entries carry the score too), and
     * re-walking the three metric versions twice to get them separately
     * would just repeat this same search.
     *
     * The two shapes also nest `baseSeverity`/`baseScore` at different
     * depths — verified against a real response: a v3.x entry carries
     * them inside its own `cvssData`
     * (`metrics.cvssMetricV31[0].cvssData.baseSeverity`/`baseScore`),
     * while a v2 entry carries them one level up, directly on the metric
     * itself (`metrics.cvssMetricV2[0].baseSeverity`/`baseScore`, no
     * `cvssData` nesting) — missing this the first time through silently
     * sent every v3.1-only CVE to `unknownCount` instead of its real
     * severity, so both paths are checked here rather than just one.
     *
     * @param array $metrics A CVE's own `metrics` object.
     * @return array{severity: string|null, score: float|null} `severity` is `CRITICAL`/`HIGH`/`MEDIUM`/`LOW`, or `null` if none of the three metric versions are present (in which case `score` is `null` too).
     */
    private function nvdMetrics(array $metrics): array {
        foreach (['cvssMetricV31', 'cvssMetricV30', 'cvssMetricV2'] as $metricVersion) {
            $metric = $metrics[$metricVersion][0] ?? null;

            if ($metric === null) continue;

            $data = $metric['cvssData'] ?? $metric;

            return ['severity' => $data['baseSeverity'] ?? null, 'score' => $data['baseScore'] ?? null];
        }

        return ['severity' => null, 'score' => null];
    }

    /**
     * The English-language entry from a CVE's own `descriptions` array —
     * NVD carries one per supported language, English always included.
     *
     * @param array<int, array{lang: string, value: string}> $descriptions
     * @return string|null `null` if `$descriptions` is empty or carries no English entry.
     */
    private function nvdDescription(array $descriptions): ?string {
        foreach ($descriptions as $description) {
            if (($description['lang'] ?? null) === 'en') return $description['value'] ?? null;
        }

        return null;
    }

    /**
     * Sorts `$items` most severe first (ties broken by NVD's own
     * response order) and caps at `VULNERABILITY_LIST_LIMIT` — the full
     * severity *counts* already cover every CVE on file regardless of
     * how many that is; this is just which individual ones are worth
     * listing one by one.
     *
     * @param array<int, array{severity: string|null}> $items
     * @return array
     */
    private function topVulnerabilityItems(array $items): array {
        $rank = ['critical' => 0, 'high' => 1, 'medium' => 2, 'low' => 3];

        usort($items, static fn(array $a, array $b): int => ($rank[$a['severity']] ?? 4) <=> ($rank[$b['severity']] ?? 4));

        return array_slice($items, 0, self::VULNERABILITY_LIST_LIMIT);
    }
}
