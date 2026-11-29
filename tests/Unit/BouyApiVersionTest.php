<?php

use digitalastronaut\craftbouy\Bouy;

/**
 * Ties `Bouy::API_VERSION` directly to the repo-level contract fixture it's
 * supposed to match -- the same check `contracts/bouy-harbour/contract-check.php`
 * runs in CI, just also exercised here on every `composer test` run inside
 * this plugin, so it fails close to the change that caused it rather than
 * only once CI gets around to the separate contract job.
 */
it('matches the newest contract version\'s own bouy.apiVersion example', function () {
    expect(Bouy::API_VERSION)->toBe(contractExample('status')['bouy']['apiVersion']);
});
