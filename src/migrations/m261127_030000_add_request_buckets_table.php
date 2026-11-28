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
use digitalastronaut\craftbouy\services\RequestVolumeService;

/**
 * Class m261127_030000_add_request_buckets_table
 *
 * Adds `bouy_request_buckets` for `RequestVolumeService` — only matters
 * for a site that already has this plugin installed; a brand-new install
 * gets this table straight from `Install.php` and never runs this at all
 * (see that file's own docblock on why).
 *
 * @author      Digitalastronaut
 * @package     Bouy
 * @since       v1.0.0-beta
 */
class m261127_030000_add_request_buckets_table extends Migration {
    public function safeUp(): bool {
        $this->createTable(Table::BOUY_REQUEST_BUCKETS, [
            'id' => $this->primaryKey(),

            'bucketStart' => $this->dateTime()->notNull(),
            'resolutionMinutes' => $this->integer()->notNull()->defaultValue(RequestVolumeService::BUCKET_MINUTES),
            'requestCount' => $this->integer()->notNull()->defaultValue(0),

            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->createIndex(null, Table::BOUY_REQUEST_BUCKETS, ['bucketStart', 'resolutionMinutes'], true);

        return true;
    }

    public function safeDown(): bool {
        $this->dropTableIfExists(Table::BOUY_REQUEST_BUCKETS);

        return true;
    }
}
