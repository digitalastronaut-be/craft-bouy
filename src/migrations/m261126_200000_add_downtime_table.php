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
 * Class m261126_200000_add_downtime_table
 *
 * Retrofits `bouy_downtime` onto a site that already has Bouy installed
 * — a fresh install gets this straight from `Install.php` and never runs
 * this at all (`Plugin::install()` marks every migration file as
 * already-applied once `Install.php` itself has run). See
 * `Install.php::createDowntimeTable()` for the schema's own docblock.
 *
 * @author      Digitalastronaut
 * @package     Bouy
 * @since       v1.0.0-beta
 */
class m261126_200000_add_downtime_table extends Migration {
    public function safeUp(): bool {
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

        $this->createIndex(null, Table::BOUY_DOWNTIME, ['startedAt'], false);

        return true;
    }

    public function safeDown(): bool {
        $this->dropTableIfExists(Table::BOUY_DOWNTIME);

        return true;
    }
}
