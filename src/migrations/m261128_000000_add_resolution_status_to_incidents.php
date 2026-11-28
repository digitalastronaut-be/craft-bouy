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

/**
 * Class m261128_000000_add_resolution_status_to_incidents
 *
 * Adds `resolutionStatus` to `bouy_incidents` — the third state
 * ("Ignored") alongside Unresolved/Resolved, for a bug with no feasible
 * fix that shouldn't keep reading as "unresolved" every time it recurs.
 * Only matters for a site that already has this plugin installed; a
 * brand-new install gets this column straight from `Install.php` and
 * never runs this at all (see that file's own docblock on why).
 *
 * Every existing row predates `resolutionStatus` entirely — backfilled
 * from `resolvedAt`, the only signal that existed before this: non-null
 * means a human had marked it Resolved, null means Unresolved (nothing
 * here was ever "Ignored" before this status existed).
 *
 * @author      Digitalastronaut
 * @package     Bouy
 * @since       v1.0.0-beta
 */
class m261128_000000_add_resolution_status_to_incidents extends Migration {
    public function safeUp(): bool {
        $this->addColumn(
            Table::BOUY_INCIDENTS,
            'resolutionStatus',
            $this->string(20)->null()->after('resolvedAt'),
        );

        $this->update(Table::BOUY_INCIDENTS, ['resolutionStatus' => IncidentsService::RESOLUTION_STATUS_RESOLVED], ['not', ['resolvedAt' => null]]);
        $this->update(Table::BOUY_INCIDENTS, ['resolutionStatus' => IncidentsService::RESOLUTION_STATUS_UNRESOLVED], ['resolvedAt' => null]);

        $this->alterColumn(
            Table::BOUY_INCIDENTS,
            'resolutionStatus',
            $this->string(20)->notNull()->defaultValue(IncidentsService::RESOLUTION_STATUS_UNRESOLVED),
        );

        return true;
    }

    public function safeDown(): bool {
        $this->dropColumn(Table::BOUY_INCIDENTS, 'resolutionStatus');

        return true;
    }
}
