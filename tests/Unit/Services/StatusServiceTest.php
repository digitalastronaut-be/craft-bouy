<?php

use craft\models\Update;
use craft\models\UpdateRelease;
use digitalastronaut\craftbouy\services\StatusService;

/**
 * `_updateReport()` is the one pure method on this service -- `getReport()`
 * itself reaches through `Craft::$app` for nearly everything (the update
 * service, the DB, every other Bouy service it folds in) and belongs in an
 * integration/functional suite instead.
 */
function updateReport(?Update $update, string $installedVersion): array {
    return (new ReflectionMethod(StatusService::class, '_updateReport'))->invoke(new StatusService(), $update, $installedVersion);
}

it('reports no critical flag and an empty release list when there is no pending update at all', function () {
    expect(updateReport(null, '5.12.1'))->toBe([
        'version' => '5.12.1',
        'critical' => false,
        'releases' => [],
    ]);
});

it('carries every pending release\'s version/critical/notes through unchanged', function () {
    $update = new Update([
        'releases' => [
            new UpdateRelease(['version' => '5.13.0', 'critical' => false, 'notes' => 'Minor fixes.']),
            new UpdateRelease(['version' => '5.13.1', 'critical' => true, 'notes' => null]),
        ],
    ]);

    expect(updateReport($update, '5.12.1'))->toBe([
        'version' => '5.12.1',
        'critical' => true,
        'releases' => [
            ['version' => '5.13.0', 'critical' => false, 'notes' => 'Minor fixes.'],
            ['version' => '5.13.1', 'critical' => true, 'notes' => null],
        ],
    ]);
});

it('reports no critical flag when every pending release is non-critical', function () {
    $update = new Update(['releases' => [new UpdateRelease(['version' => '5.13.0', 'critical' => false, 'notes' => null])]]);

    expect(updateReport($update, '5.12.1')['critical'])->toBeFalse();
});
