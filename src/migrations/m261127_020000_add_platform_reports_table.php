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
 * Class m261127_020000_add_platform_reports_table
 *
 * Retrofits `bouy_platform_reports` onto a site that already has Bouy
 * installed — a fresh install gets this straight from `Install.php` and
 * never runs this at all (`Plugin::install()` marks every migration file
 * as already-applied once `Install.php` itself has run). See
 * `Install.php::createPlatformReportsTable()` for the schema's own
 * docblock.
 *
 * @author      Digitalastronaut
 * @package     Bouy
 * @since       v1.0.0-beta
 */
class m261127_020000_add_platform_reports_table extends Migration {
    public function safeUp(): bool {
        $this->createTable(Table::BOUY_PLATFORM_REPORTS, [
            'id' => $this->primaryKey(),

            'report' => $this->json()->null(),
            'refreshedAt' => $this->dateTime()->null(),

            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        return true;
    }

    public function safeDown(): bool {
        $this->dropTableIfExists(Table::BOUY_PLATFORM_REPORTS);

        return true;
    }
}
