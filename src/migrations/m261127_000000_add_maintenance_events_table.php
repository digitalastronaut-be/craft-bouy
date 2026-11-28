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
 * Class m261127_000000_add_maintenance_events_table
 *
 * Retrofits `bouy_maintenance_events` onto a site that already has Bouy
 * installed — a fresh install gets this straight from `Install.php` and
 * never runs this at all (`Plugin::install()` marks every migration file
 * as already-applied once `Install.php` itself has run). See
 * `Install.php::createMaintenanceEventsTable()` for the schema's own
 * docblock.
 *
 * @author      Digitalastronaut
 * @package     Bouy
 * @since       v1.0.0-beta
 */
class m261127_000000_add_maintenance_events_table extends Migration {
    public function safeUp(): bool {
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

    public function safeDown(): bool {
        $this->dropTableIfExists(Table::BOUY_MAINTENANCE_EVENTS);

        return true;
    }
}
