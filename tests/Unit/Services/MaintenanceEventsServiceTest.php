<?php

use digitalastronaut\craftbouy\services\MaintenanceEventsService;

/**
 * `versionBumpType()`/`versionParts()` are the only pure methods here --
 * `diff()`/`recordBatch()`/`getReportForRange()` all go straight through
 * `Craft::$app->getDb()` and belong in an integration suite instead.
 */
function versionBumpType(string $old, string $new): string {
    return (new ReflectionMethod(MaintenanceEventsService::class, 'versionBumpType'))
        ->invoke(new MaintenanceEventsService(), $old, $new);
}

function versionParts(string $version): ?array {
    return (new ReflectionMethod(MaintenanceEventsService::class, 'versionParts'))
        ->invoke(new MaintenanceEventsService(), $version);
}

// =========================================================================
// versionParts()
// =========================================================================

it('parses a full major.minor.patch version', function () {
    expect(versionParts('2.5.1'))->toBe([2, 5, 1]);
});

it('defaults missing minor/patch segments to 0', function () {
    expect(versionParts('5'))->toBe([5, 0, 0]);
    expect(versionParts('5.3'))->toBe([5, 3, 0]);
});

it('strips a non-numeric prefix like a leading "v"', function () {
    expect(versionParts('v3.1.41'))->toBe([3, 1, 41]);
});

it('returns null for a version with no leading digits at all', function () {
    expect(versionParts('dev-main'))->toBeNull();
});

// =========================================================================
// versionBumpType()
// =========================================================================

it('classifies a changed major segment as a major bump, regardless of the other segments', function () {
    expect(versionBumpType('1.9.9', '2.0.0'))->toBe('major');
});

it('classifies a changed minor segment (same major) as a minor bump', function () {
    expect(versionBumpType('1.2.9', '1.3.0'))->toBe('minor');
});

it('classifies a changed patch segment only as a patch bump', function () {
    expect(versionBumpType('1.2.3', '1.2.4'))->toBe('patch');
});

it('falls back to patch when either version doesn\'t parse as numeric', function () {
    expect(versionBumpType('dev-main', '1.0.0'))->toBe('patch');
    expect(versionBumpType('1.0.0', 'dev-main'))->toBe('patch');
});
