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
use craft\helpers\MigrationHelper;

use digitalastronaut\craftbouy\helpers\Table;

/**
 * Class m261126_172000_add_leg_and_source_to_response_time_buckets
 *
 * Widens `bouy_response_time_buckets`' key from `(bucketStart,
 * resolutionMinutes)` to `(bucketStart, resolutionMinutes, leg, source)`
 * — see `ResponseTimeService::LEG_BIN_EDGES_MS`. Only matters for a site
 * that already has this plugin installed: a brand-new install gets this
 * shape straight from `Install.php` and never runs this at all
 * (`Plugin::install()` marks every migration file as already-applied
 * once `Install.php` itself has run — see that file's own docblock).
 *
 * Every existing row predates `leg`/`source` entirely — the only metric
 * that ever existed before this was PHP's own wall-clock request
 * duration, which is exactly what the new `appServer` leg means, sourced
 * from the now-retired `Application::EVENT_AFTER_REQUEST` DB write (see
 * `PluginTrait::registerResponseTimeTracking()`) rather than the browser
 * beacon — hence backfilling `leg = 'appServer'`, `source = 'serverSide'`
 * rather than guessing.
 *
 * @author      Digitalastronaut
 * @package     Bouy
 * @since       v1.0.0-beta
 */
class m261126_172000_add_leg_and_source_to_response_time_buckets extends Migration {
    public function safeUp(): bool {
        $this->addColumn(Table::BOUY_RESPONSE_TIME_BUCKETS, 'leg', $this->string(20)->null()->after('resolutionMinutes'));
        $this->addColumn(Table::BOUY_RESPONSE_TIME_BUCKETS, 'source', $this->string(20)->null()->after('leg'));

        $this->update(Table::BOUY_RESPONSE_TIME_BUCKETS, ['leg' => 'appServer', 'source' => 'serverSide'], ['leg' => null]);

        $this->alterColumn(Table::BOUY_RESPONSE_TIME_BUCKETS, 'leg', $this->string(20)->notNull());
        $this->alterColumn(Table::BOUY_RESPONSE_TIME_BUCKETS, 'source', $this->string(20)->notNull()->defaultValue('rum'));

        MigrationHelper::dropIndexIfExists(Table::BOUY_RESPONSE_TIME_BUCKETS, ['bucketStart', 'resolutionMinutes'], true, $this);
        $this->createIndex(null, Table::BOUY_RESPONSE_TIME_BUCKETS, ['bucketStart', 'resolutionMinutes', 'leg', 'source'], true);

        return true;
    }

    /**
     * Best-effort only, same precedent `m261125_110000_drop_response_time_buckets`
     * already sets for this plugin: once more than one leg/source has
     * actually accumulated data, collapsing back to a `(bucketStart,
     * resolutionMinutes)` key can't stay unique — rows for `dns` and
     * `ttfb` in the same window would collide. Restoring the old
     * *non-unique* index (not a constraint) is as far as this goes; the
     * historical multi-leg data itself isn't reconstructable either way.
     *
     * @return bool
     */
    public function safeDown(): bool {
        MigrationHelper::dropIndexIfExists(Table::BOUY_RESPONSE_TIME_BUCKETS, ['bucketStart', 'resolutionMinutes', 'leg', 'source'], true, $this);
        $this->createIndex(null, Table::BOUY_RESPONSE_TIME_BUCKETS, ['bucketStart', 'resolutionMinutes'], false);

        $this->dropColumn(Table::BOUY_RESPONSE_TIME_BUCKETS, 'source');
        $this->dropColumn(Table::BOUY_RESPONSE_TIME_BUCKETS, 'leg');

        return true;
    }
}
