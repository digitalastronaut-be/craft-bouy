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
use craft\helpers\Db;
use craft\helpers\Json;

use digitalastronaut\craftbouy\helpers\Table;

use DateTime;

/**
 * Class MaintenanceEventsService
 *
 * Owns `bouy_maintenance_events` — one row per detected *batch* of
 * version changes (one row = one dot on Harbour's Maintenance chart),
 * each with its components and weighted percentage already computed at
 * write time — plus `bouy_maintenance_versions`, a current-state cache
 * that exists purely to make `diff()`'s "did this change" check a direct
 * indexed lookup, now that an individual change no longer gets its own
 * row to query that way.
 *
 * Fed by two call sites that each already independently compute this
 * site's current versions for an unrelated reason: `StatusService::
 * getReport()` (craft/plugins, on every poll — `diff()` called once per
 * component, then one `recordBatch('software', ...)` for the whole run)
 * and `PackagesService::refresh()` (composer/npm, the daily dependency-
 * audit cron — one `recordBatch()` call per ecosystem) — the same "Bouy
 * owns this site's own history" split `IncidentsService`/`DowntimeService`/
 * `ResponseTimeService` already keep.
 *
 * @author      Digitalastronaut
 * @package     Bouy
 * @since       v1.0.0-beta
 */
class MaintenanceEventsService extends Component {
    /**
     * How much a single bump "counts for" toward its batch's `percent`,
     * keyed by raw category (`craft`/`plugin`/`composer`/`npm`) then
     * bump type (`major`/`minor`/`patch`) — a Craft major upgrade is a
     * much bigger deal than a plugin patch release, and this is
     * deliberately hand-picked rather than derived from the version
     * numbers themselves (see `versionBumpType()`): semver has no
     * universal "a major bump is worth exactly N patch bumps" ratio, so
     * this just encodes the judgment call directly. `composer`/`npm`
     * reuse `plugin`'s weights — both are "a dependency changed" in the
     * same sense a plugin bump is, just not something Craft's own update
     * feed tracks.
     */
    private const BUMP_WEIGHTS_PERCENT = [
        'craft' => ['major' => 25.0, 'minor' => 10.0, 'patch' => 5.0],
        'plugin' => ['major' => 5.0, 'minor' => 2.0, 'patch' => 1.0],
        'composer' => ['major' => 5.0, 'minor' => 2.0, 'patch' => 1.0],
        'npm' => ['major' => 5.0, 'minor' => 2.0, 'patch' => 1.0],
    ];

    /**
     * Checks whether `$name`'s version actually changed since the last
     * time this was called for it, always keeping `bouy_maintenance_versions`
     * current regardless of the outcome — so the next call (whether or
     * not this one found a change) still has an accurate "last known
     * version" to compare against. Returns `null` for a baseline (no
     * prior row for this `($category, $name)` at all — there's nothing
     * to have "jumped" from yet) or an unchanged version; otherwise
     * returns everything `recordBatch()` needs for this one component.
     *
     * @param string $category One of `craft`/`plugin`/`composer`/`npm`.
     * @param string $name `'craft'`, a plugin handle, or a package name.
     * @param string $newVersion
     * @return array{category: string, name: string, oldVersion: string, newVersion: string, bumpType: string}|null
     */
    public function diff(string $category, string $name, string $newVersion): ?array {
        $oldVersion = (new Query())
            ->select(['version'])
            ->from([Table::BOUY_MAINTENANCE_VERSIONS])
            ->where(['category' => $category, 'name' => $name])
            ->scalar();

        // `Query::scalar()` returns `false` (not `null`) when nothing
        // matches — same Yii2 quirk `PackagesService::getReport()`'s own
        // `one()` call works around, just the scalar-query version of it.
        $oldVersion = $oldVersion !== false ? $oldVersion : null;

        Craft::$app->getDb()->createCommand()->upsert(
            Table::BOUY_MAINTENANCE_VERSIONS,
            ['category' => $category, 'name' => $name, 'version' => $newVersion],
            ['version' => $newVersion],
        )->execute();

        if ($oldVersion === null || $oldVersion === $newVersion) return null;

        return [
            'category' => $category,
            'name' => $name,
            'oldVersion' => $oldVersion,
            'newVersion' => $newVersion,
            'bumpType' => $this->versionBumpType($oldVersion, $newVersion),
        ];
    }

    /**
     * Writes one row for a whole batch of changes detected in a single
     * call-site run (see this class's own docblock) — a no-op when
     * `$components` is empty, i.e. nothing in this run actually changed,
     * so every row this ever writes is a genuine event for the chart to
     * plot. `percent` is `$components`' own weighted percentages
     * (`BUMP_WEIGHTS_PERCENT`, keyed by each component's own raw
     * `category`) summed once here rather than re-derived on every
     * chart read.
     *
     * @param string $displayCategory `software` (craft/plugin collapsed), `composer`, or `npm` — matches Harbour's chart categories 1:1, since this is already one dot.
     * @param array<int, array{category: string, name: string, oldVersion: string, newVersion: string, bumpType: string}> $components As returned by `diff()`.
     * @param DateTime $detectedAt
     * @return void
     */
    public function recordBatch(string $displayCategory, array $components, DateTime $detectedAt): void {
        if (empty($components)) return;

        $percent = array_sum(array_map(
            fn(array $component): float => self::BUMP_WEIGHTS_PERCENT[$component['category']][$component['bumpType']]
                ?? self::BUMP_WEIGHTS_PERCENT['plugin'][$component['bumpType']],
            $components,
        ));

        Craft::$app->getDb()->createCommand()->insert(Table::BOUY_MAINTENANCE_EVENTS, [
            'category' => $displayCategory,
            'components' => $components,
            'percent' => $percent,
            'detectedAt' => Db::prepareDateForDb($detectedAt),
        ])->execute();
    }

    /**
     * Classifies a version change by the *highest* segment that actually
     * moved — major wins over minor wins over patch, rather than summing
     * every segment's own diff — a 1.0.0 → 2.0.0 jump is "a major bump",
     * not "a major bump plus zero minor/patch bumps". Falls back to
     * `patch` (the smallest, safest classification) for anything that
     * doesn't parse as a dotted numeric version, common enough among
     * npm's wider version-string variety.
     *
     * @param string $old
     * @param string $new
     * @return string `major`, `minor`, or `patch`.
     */
    private function versionBumpType(string $old, string $new): string {
        $oldParts = $this->versionParts($old);
        $newParts = $this->versionParts($new);

        if ($oldParts === null || $newParts === null) return 'patch';
        if ($newParts[0] !== $oldParts[0]) return 'major';
        if ($newParts[1] !== $oldParts[1]) return 'minor';

        return 'patch';
    }

    /**
     * @param string $version
     * @return array{0: int, 1: int, 2: int}|null `[major, minor, patch]`, missing segments defaulting to `0`.
     */
    private function versionParts(string $version): ?array {
        if (!preg_match('/^\D*(\d+)(?:\.(\d+))?(?:\.(\d+))?/', $version, $matches)) return null;

        return [(int) ($matches[1] ?? 0), (int) ($matches[2] ?? 0), (int) ($matches[3] ?? 0)];
    }

    /**
     * @param DateTime $start
     * @param DateTime $end
     * @return array<int, array{category: string, components: array<int, array{category: string, name: string, oldVersion: string, newVersion: string, bumpType: string}>, percent: float, detectedAt: string}>
     */
    public function getReportForRange(DateTime $start, DateTime $end): array {
        $rows = (new Query())
            ->select(['category', 'components', 'percent', 'detectedAt'])
            ->from([Table::BOUY_MAINTENANCE_EVENTS])
            ->andWhere(['>=', 'detectedAt', Db::prepareDateForDb($start)])
            ->andWhere(['<', 'detectedAt', Db::prepareDateForDb($end)])
            ->orderBy(['detectedAt' => SORT_ASC])
            ->all();

        return array_map(static fn(array $row): array => [
            'category' => $row['category'],
            'components' => Json::decode($row['components']),
            'percent' => (float) $row['percent'],
            'detectedAt' => $row['detectedAt'],
        ], $rows);
    }
}
