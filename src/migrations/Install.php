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

namespace digitalastronaut\craftbouy\migrations;

use craft\db\Migration;

use digitalastronaut\craftbouy\helpers\Table;
use digitalastronaut\craftbouy\services\IncidentsService;
use digitalastronaut\craftbouy\services\RequestVolumeService;
use digitalastronaut\craftbouy\services\ResponseTimeService;

/**
 * Class Install
 *
 * Squashes what used to be twelve incremental migrations
 * (`m261124_140000_add_incidents` through
 * `m261126_120000_add_dependency_reports`) into the schema they'd built
 * up to by the end — this plugin predates any real install base to stay
 * backwards-compatible with, so there's no value in replaying that
 * history on every fresh install. A brand-new install only ever needs
 * today's schema; `Plugin::install()` runs this once, then marks every
 * *other* file still in `migrations/` as already applied without
 * running them — which is exactly how a site ended up with none of
 * these tables at all: there was no `Install.php` for it to run first.
 *
 * @author      Digitalastronaut
 * @package     Bouy
 * @since       v1.0.0-beta
 */
class Install extends Migration {
    public function safeUp(): bool {
        $this->createTables();
        $this->createForeignKeys();
        $this->createIndexes();

        return true;
    }

    public function safeDown(): bool {
        $this->dropForeignKeys();
        $this->dropTables();

        return true;
    }

    /**
     * @return void
     */
    public function createTables(): void {
        $this->createIncidentsTable();
        $this->createIncidentOccurrenceBucketsTable();
        $this->createResponseTimeBucketsTable();
        $this->createRequestBucketsTable();
        $this->createDependencyReportsTable();
        $this->createDowntimeTable();
        $this->createMaintenanceEventsTable();
        $this->createMaintenanceVersionsTable();
        $this->createPlatformReportsTable();
    }

    /**
     * @return void
     */
    public function createForeignKeys(): void {
        $this->addForeignKey(null, Table::BOUY_INCIDENT_OCCURRENCE_BUCKETS, 'incidentId', Table::BOUY_INCIDENTS, 'id', 'CASCADE', null);
    }

    /**
     * @return void
     */
    public function createIndexes(): void {
        $this->createIndex(null, Table::BOUY_INCIDENTS, 'fingerprint', true);
        $this->createIndex(null, Table::BOUY_INCIDENTS, 'lastOccurredAt', false);

        $this->createIndex(null, Table::BOUY_INCIDENT_OCCURRENCE_BUCKETS, ['incidentId', 'bucketStart', 'resolutionMinutes'], true);

        $this->createIndex(null, Table::BOUY_RESPONSE_TIME_BUCKETS, ['bucketStart', 'resolutionMinutes', 'leg', 'source'], true);

        $this->createIndex(null, Table::BOUY_REQUEST_BUCKETS, ['bucketStart', 'resolutionMinutes'], true);

        $this->createIndex(null, Table::BOUY_DOWNTIME, ['startedAt'], false);

        $this->createIndex(null, Table::BOUY_MAINTENANCE_EVENTS, ['detectedAt'], false);

        $this->createIndex(null, Table::BOUY_MAINTENANCE_VERSIONS, ['category', 'name'], true);
    }

    /**
     * @return void
     */
    public function dropTables(): void {
        $this->dropTableIfExists(Table::BOUY_PLATFORM_REPORTS);
        $this->dropTableIfExists(Table::BOUY_MAINTENANCE_VERSIONS);
        $this->dropTableIfExists(Table::BOUY_MAINTENANCE_EVENTS);
        $this->dropTableIfExists(Table::BOUY_DOWNTIME);
        $this->dropTableIfExists(Table::BOUY_DEPENDENCY_REPORTS);
        $this->dropTableIfExists(Table::BOUY_REQUEST_BUCKETS);
        $this->dropTableIfExists(Table::BOUY_RESPONSE_TIME_BUCKETS);
        $this->dropTableIfExists(Table::BOUY_INCIDENT_OCCURRENCE_BUCKETS);
        $this->dropTableIfExists(Table::BOUY_INCIDENTS);
    }

    /**
     * @return void
     */
    public function dropForeignKeys(): void {
        $this->dropAllForeignKeysToTable(Table::BOUY_INCIDENT_OCCURRENCE_BUCKETS);
    }

    /**
     * One row per *distinct* error (grouped by exception class + file +
     * line, see `IncidentsService::fingerprint()`), not one row per
     * occurrence — `occurrenceCount` is incremented in place instead, a
     * structural fix for error storms (many visitors hitting the same
     * broken template) that would otherwise flood this table with a
     * duplicate row per hit. `stackTrace`/`codePreview` hold only the
     * *latest* occurrence's detail; `recentOccurrences` is a small
     * fixed-size ring buffer (`IncidentsService::RECENT_OCCURRENCES_LIMIT`
     * entries) of `{occurredAt, userAgent}` pairs for the most recent
     * real hits — both bounded regardless of traffic, same reasoning as
     * the table itself. `resolutionStatus` is the three-state axis a
     * human sets (`IncidentsService::setResolutionStatus()`) —
     * Unresolved/Resolved/Ignored, the last one for a bug with no
     * feasible fix (a DB transaction failing once or twice a month,
     * say) that shouldn't keep nagging as "unresolved" every time it
     * recurs. `resolvedAt` only ever holds a timestamp while
     * `resolutionStatus` is Resolved — it's what `Harbour\
     * MonitorsController::timeToResolutionSeconds()` reads for the
     * "Resolved in" column, so unlike `resolutionStatus` itself its
     * *value*, not just its presence, matters. Both get cleared/reset
     * together on every new occurrence (`IncidentsService::
     * recordOccurrence()`) — but only when the prior status was
     * Resolved; a bug marked Ignored stays Ignored through reoccurrence,
     * since recurring-but-unfixable is exactly the case that status
     * exists for.
     *
     * @return void
     */
    private function createIncidentsTable(): void {
        $this->createTable(Table::BOUY_INCIDENTS, [
            'id' => $this->primaryKey(),

            'fingerprint' => $this->string(64)->notNull(),
            'exceptionClass' => $this->string(255)->notNull(),
            'file' => $this->string(500)->notNull(),
            'line' => $this->integer()->notNull(),
            'message' => $this->string(500)->notNull(),
            'stackTrace' => $this->text()->null(),
            'codePreview' => $this->json()->null(),
            'statusCode' => $this->integer()->notNull(),
            'url' => $this->string(255)->null(),
            'requestMethod' => $this->string(10)->null(),
            'recentOccurrences' => $this->json()->null(),
            'occurrenceCount' => $this->integer()->notNull()->defaultValue(1),
            'firstOccurredAt' => $this->dateTime()->notNull(),
            'lastOccurredAt' => $this->dateTime()->notNull(),
            'resolvedAt' => $this->dateTime()->null(),
            'resolutionStatus' => $this->string(20)->notNull()->defaultValue(IncidentsService::RESOLUTION_STATUS_UNRESOLVED),

            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
    }

    /**
     * One row per (incident, time bucket) pair at one of three
     * resolutions — minute-wide (raw), hourly, or daily
     * (`IncidentsService::DAILY_RESOLUTION_MINUTES`) — incrementing
     * `occurrenceCount` in place as rows roll up from one resolution to
     * the next (`IncidentsService::rollupMinuteToHourly()`/
     * `rollupHourlyToDaily()`), the same bounded-by-time shape
     * `bouy_response_time_buckets` uses for response times, applied
     * here to error frequency so Harbour can chart a trend per incident
     * (`IncidentsService::TREND_DAYS`-wide) without ever storing one row
     * per occurrence. Row count is bounded by distinct incidents ×
     * resolutions × that window — rows past it are pruned
     * (`pruneOldOccurrenceBuckets()`), never by traffic volume.
     *
     * @return void
     */
    private function createIncidentOccurrenceBucketsTable(): void {
        $this->createTable(Table::BOUY_INCIDENT_OCCURRENCE_BUCKETS, [
            'id' => $this->primaryKey(),

            'incidentId' => $this->integer()->notNull(),
            'bucketStart' => $this->dateTime()->notNull(),
            'resolutionMinutes' => $this->integer()->notNull()->defaultValue(IncidentsService::DAILY_RESOLUTION_MINUTES),
            'occurrenceCount' => $this->integer()->notNull()->defaultValue(0),

            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
    }

    /**
     * Real visitor (and, for the `synthetic` source, Harbour-probed)
     * timing samples, aggregated into fixed-width time buckets at one of
     * several resolutions (`ResponseTimeService::BUCKET_MINUTES` raw,
     * rolled up to hourly then daily — `rollupRawToHourly()`/
     * `rollupHourlyToDaily()`) rather than stored one row per request: a
     * bucket's row count is bounded by *time*, never by the site's
     * traffic volume. `leg` + `source` widen the key alongside
     * `bucketStart`/`resolutionMinutes` — one row per (window, leg,
     * source) rather than one per window — since a single page view now
     * reports a whole network/render breakdown (`dns`/`tcp`/`tls`/`ttfb`/
     * `download`/`domProcessing`/`fullLoad`/`appServer`, plus the
     * synthetic `cacheHit` 0/1 leg whose `avgMs` doubles as a hit ratio)
     * rather than one opaque duration — see `ResponseTimeService::
     * LEG_BIN_EDGES_MS`. `bin{N}Count` is a fixed-width latency histogram
     * — one column per bin, edges chosen per leg — so percentiles
     * (P50/P90/P99) can be computed from real data instead of only
     * `min`/`max`/`avg`, which can't reconstruct a distribution.
     *
     * @return void
     */
    private function createResponseTimeBucketsTable(): void {
        $columns = [
            'id' => $this->primaryKey(),

            'bucketStart' => $this->dateTime()->notNull(),
            'resolutionMinutes' => $this->integer()->notNull()->defaultValue(ResponseTimeService::BUCKET_MINUTES),
            'leg' => $this->string(20)->notNull(),
            'source' => $this->string(20)->notNull()->defaultValue('rum'),
            'sampleCount' => $this->integer()->notNull()->defaultValue(0),
            'totalMs' => $this->bigInteger()->notNull()->defaultValue(0),
            'minMs' => $this->integer()->notNull(),
            'maxMs' => $this->integer()->notNull(),

            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ];

        foreach (range(0, ResponseTimeService::BIN_COUNT - 1) as $i) {
            $columns["bin{$i}Count"] = $this->integer()->notNull()->defaultValue(0);
        }

        $this->createTable(Table::BOUY_RESPONSE_TIME_BUCKETS, $columns);
    }

    /**
     * Same bounded-by-time bucket shape as `createResponseTimeBucketsTable()`
     * (`RequestVolumeService::BUCKET_MINUTES` raw, rolled up to hourly
     * then daily), but one row per window rather than per (window, leg,
     * source) — a request either happened or didn't, so there's no
     * duration/histogram to carry alongside `requestCount`. Deliberately
     * only counts document requests (see `PluginTrait::
     * registerResponseTimeTracking()`), so this stays comparable to the
     * population `ResponseTimeService`'s RUM-sourced `cacheHit` leg is
     * measured over.
     *
     * @return void
     */
    private function createRequestBucketsTable(): void {
        $this->createTable(Table::BOUY_REQUEST_BUCKETS, [
            'id' => $this->primaryKey(),

            'bucketStart' => $this->dateTime()->notNull(),
            'resolutionMinutes' => $this->integer()->notNull()->defaultValue(RequestVolumeService::BUCKET_MINUTES),
            'requestCount' => $this->integer()->notNull()->defaultValue(0),

            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
    }

    /**
     * A single-row cache (always `id = 1`) of the last composer/npm
     * dependency audit — installed packages, OSV vulnerability matches,
     * and latest-version lookups for direct dependencies. A dedicated
     * table rather than Craft's data cache, since that can be flushed
     * (`cache/flush-all`) independently of this plugin and shouldn't
     * silently leave `PackagesService::getReport()` with nothing to
     * serve right as Harbour happens to poll.
     *
     * @return void
     */
    private function createDependencyReportsTable(): void {
        $this->createTable(Table::BOUY_DEPENDENCY_REPORTS, [
            'id' => $this->primaryKey(),

            'report' => $this->json()->null(),
            'refreshedAt' => $this->dateTime()->null(),

            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
    }

    /**
     * One row per *completed* outage (DNS/TCP/TLS/timeout/HTTP failure
     * against `actions/bouy/status`) — Harbour is the one that detects
     * and times these (it's the only side still running when this site
     * isn't), and reports the finished window here in a single write the
     * moment a poll succeeds again, via `DowntimeController::actionReport()`
     * — Bouy itself never has a row with `endedAt` unset, since by
     * definition it can't write anything while it's the one that's down.
     * `initialFailureStage`/`initialHttpStatus` capture how the outage
     * *began*; `failureStage`/`httpStatus`/`message` capture how it
     * looked right before recovery — almost always the same stage, but
     * kept as two pairs rather than one so a cause that shifted mid-outage
     * (e.g. DNS trouble that resolves into a TLS cert problem) is still
     * visible without needing a full transition log.
     *
     * @return void
     */
    private function createDowntimeTable(): void {
        $this->createTable(Table::BOUY_DOWNTIME, [
            'id' => $this->primaryKey(),

            'startedAt' => $this->dateTime()->notNull(),
            'endedAt' => $this->dateTime()->notNull(),

            'initialFailureStage' => $this->string(20)->notNull(),
            'initialHttpStatus' => $this->integer()->null(),

            'failureStage' => $this->string(20)->notNull(),
            'httpStatus' => $this->integer()->null(),
            'message' => $this->string(500)->null(),

            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
    }

    /**
     * One row per detected *batch* of version changes — every Craft/
     * plugin bump detected in one `StatusService::getReport()` poll
     * shares a row (`category: software`), as does every Composer bump
     * from one `PackagesService::refresh()` run (`category: composer`)
     * and every npm bump from that same run (`category: npm`) — one row
     * per `MaintenanceEventsService::recordBatch()` call, which is also
     * exactly one dot on Harbour's Maintenance chart. `components` is
     * each individual change in the batch (`category`/`name`/
     * `oldVersion`/`newVersion`/`bumpType`); `percent` is their already-
     * summed weighted total (`MaintenanceEventsService::
     * BUMP_WEIGHTS_PERCENT`) — both computed once, here, rather than
     * re-derived from raw rows on every chart load the way an earlier
     * version of this table required. A batch with nothing real in it
     * (every component unchanged, or this is the first time any of them
     * has ever been seen — see `bouy_maintenance_versions`) never
     * produces a row at all, so every row here is a genuine event the
     * chart should plot.
     *
     * @return void
     */
    private function createMaintenanceEventsTable(): void {
        $this->createTable(Table::BOUY_MAINTENANCE_EVENTS, [
            'id' => $this->primaryKey(),

            'category' => $this->string(20)->notNull(),
            'components' => $this->json()->notNull(),
            'percent' => $this->decimal(6, 2)->notNull(),
            'detectedAt' => $this->dateTime()->notNull(),

            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
    }

    /**
     * Current-state cache — one row per `(category, name)` ever seen by
     * `MaintenanceEventsService::diff()`, always upserted to the latest
     * known version regardless of whether that call turns into a chart
     * event. Exists purely so `diff()` can ask "what was this one's last
     * known version" with a direct indexed lookup, now that individual
     * changes no longer get their own row in `bouy_maintenance_events`
     * to query that way.
     *
     * @return void
     */
    private function createMaintenanceVersionsTable(): void {
        $this->createTable(Table::BOUY_MAINTENANCE_VERSIONS, [
            'id' => $this->primaryKey(),

            'category' => $this->string(20)->notNull(),
            'name' => $this->string(255)->notNull(),
            'version' => $this->string(50)->notNull(),

            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
    }

    /**
     * A single-row cache (always `id = 1`) of the last PHP/database
     * platform audit — end-of-life status and known-vulnerability counts
     * for PHP and whichever database engine this site actually runs,
     * sourced from endoflife.date and the NVD CVE API
     * (`PlatformService::refresh()`). Same reasoning as
     * `createDependencyReportsTable()`'s own docblock: a dedicated table
     * rather than Craft's data cache, so a `cache/flush-all` elsewhere
     * can't leave `PlatformService::getReport()` with nothing to serve.
     *
     * @return void
     */
    private function createPlatformReportsTable(): void {
        $this->createTable(Table::BOUY_PLATFORM_REPORTS, [
            'id' => $this->primaryKey(),

            'report' => $this->json()->null(),
            'refreshedAt' => $this->dateTime()->null(),

            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
    }
}
