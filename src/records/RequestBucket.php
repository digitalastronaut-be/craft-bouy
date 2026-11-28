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

namespace digitalastronaut\craftbouy\records;

use craft\db\ActiveRecord;

use digitalastronaut\craftbouy\helpers\Table;

/**
 * Class RequestBucket
 *
 * One row per fixed-width time window — see `RequestVolumeService::
 * BUCKET_MINUTES` — counting every document request that landed in it.
 * `RequestVolumeService::recordRequest()` is the only place rows here
 * are ever written, via a single atomic upsert.
 *
 * @property int $id
 * @property string $bucketStart
 * @property int $resolutionMinutes
 * @property int $requestCount
 * @property string $dateCreated
 * @property string $dateUpdated
 * @property string $uid
 *
 * @author      Digitalastronaut
 * @package     Bouy
 * @since       v1.0.0-beta
 */
class RequestBucket extends ActiveRecord {
    /**
     * @inheritdoc
     */
    public static function tableName(): string {
        return Table::BOUY_REQUEST_BUCKETS;
    }
}
