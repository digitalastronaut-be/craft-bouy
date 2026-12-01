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

use craft\base\Component;
use craft\helpers\App;
use craft\web\Request;

use digitalastronaut\craftbouy\Bouy;

/**
 * Class ApiKeyService
 *
 * Validates the shared secret Harbour sends when pulling this site's status
 * report. A missing or blank configured key always fails closed — it's
 * never treated as "no key required".
 *
 * @author      Digitalastronaut
 * @package     Bouy
 * @since       v1.0.0-beta
 */
class ApiKeyService extends Component {
    /**
     * The only header the key is ever read from. Deliberately not the
     * standard `Authorization: Bearer ...` scheme — most shared hosts
     * strip that header before PHP ever sees it unless `PassCGIHeaders`/
     * `CGIPassAuth` is enabled, which an admin here has no control over
     * on hosts they don't manage. A plain custom header isn't subject to
     * that stripping. See `Monitor::getAuthHeaders()` on the Harbour
     * side.
     */
    public const string HEADER = 'X-Bouy-Api-Key';

    /**
     * @param string|null $provided
     * @return bool
     */
    public function isValid(?string $provided): bool {
        $configured = App::parseEnv(Bouy::getInstance()->getSettings()->apiKey);

        if ($provided === null || $configured === '') return false;

        return hash_equals($configured, $provided);
    }

    /**
     * What every controller action gated by the shared API key actually
     * wants: read {@see HEADER} off the request and validate it.
     *
     * @param Request $request
     * @return bool
     */
    public function isValidRequest(Request $request): bool {
        return $this->isValid($request->getHeaders()->get(self::HEADER));
    }
}
