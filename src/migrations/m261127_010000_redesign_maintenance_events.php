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

/**
 * Class m261127_010000_redesign_maintenance_events
 *
 * Redesigns `bouy_maintenance_events` from one row per individual
 * detected change to one row per *batch* of changes (one row = one dot
 * on Harbour's Maintenance chart), with each batch's components and
 * weighted percentage precomputed once at write time instead of
 * re-derived from raw rows on every chart load — see `Install.php::
 * createMaintenanceEventsTable()`'s own docblock for the new shape, and
 * `MaintenanceEventsService` for the write-time logic that now fills it.
 * Also adds `bouy_maintenance_versions`, the current-state cache that
 * replaces the per-change-row lookup `MaintenanceEventsService::diff()`
 * now needs instead.
 *
 * Drops and recreates rather than altering in place — this plugin
 * predates any real install base for this particular table (added just
 * one migration ago, `m261127_000000_add_maintenance_events_table`,
 * same session), so there's no real data to carry forward, same
 * reasoning `m261126_180000_drop_monitor_outages_table` and
 * `m261126_190000_drop_synthetic_checks_table` already used for their
 * own short-lived tables. `safeDown()` restores that migration's
 * original shape, same "down restores the old schema" precedent those
 * two migrations set.
 *
 * @author      Digitalastronaut
 * @package     Bouy
 * @since       v1.0.0-beta
 */
class m261127_010000_redesign_maintenance_events extends Migration {
    public function safeUp(): bool {
        $this->dropTableIfExists(Table::BOUY_MAINTENANCE_EVENTS);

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

        $this->createIndex(null, Table::BOUY_MAINTENANCE_EVENTS, ['detectedAt'], false);

        $this->createTable(Table::BOUY_MAINTENANCE_VERSIONS, [
            'id' => $this->primaryKey(),

            'category' => $this->string(20)->notNull(),
            'name' => $this->string(255)->notNull(),
            'version' => $this->string(50)->notNull(),

            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->createIndex(null, Table::BOUY_MAINTENANCE_VERSIONS, ['category', 'name'], true);

        return true;
    }

    public function safeDown(): bool {
        $this->dropTableIfExists(Table::BOUY_MAINTENANCE_VERSIONS);
        $this->dropTableIfExists(Table::BOUY_MAINTENANCE_EVENTS);

        $this->createTable(Table::BOUY_MAINTENANCE_EVENTS, [
            'id' => $this->primaryKey(),

            'category' => $this->string(20)->notNull(),
            'name' => $this->string(255)->notNull(),
            'oldVersion' => $this->string(50)->null(),
            'newVersion' => $this->string(50)->notNull(),
            'detectedAt' => $this->dateTime()->notNull(),

            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->createIndex(null, Table::BOUY_MAINTENANCE_EVENTS, ['category', 'name', 'detectedAt'], false);

        return true;
    }
}
