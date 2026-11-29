<?php

use digitalastronaut\craftbouy\services\PackagesService;

/**
 * Covers every pure helper on this service -- `refresh()`/`getReport()`/
 * `parseComposerLock()`/`parseNpmLock()`/`latestVersions()`/`queryVulnerabilities()`
 * all read the filesystem, a live HTTP endpoint, or `Craft::$app->getDb()`, and
 * belong in an integration suite instead. `getSummaryCounts()` is the one
 * exception: it's pure *given* `getReport()`'s own output, so it's tested via
 * an anonymous subclass that overrides just that one call.
 */
function invokePackagesMethod(string $method, array $args) {
    return (new ReflectionMethod(PackagesService::class, $method))->invokeArgs(new PackagesService(), $args);
}

function isOutdatedDirect(array $package): bool {
    return invokePackagesMethod('isOutdatedDirect', [$package]);
}

function updateKind(string $installed, string $latest): string {
    return invokePackagesMethod('updateKind', [$installed, $latest]);
}

function normalizeSeverity(?string $severity): string {
    return invokePackagesMethod('normalizeSeverity', [$severity]);
}

function severityFor(array $detail): ?string {
    return invokePackagesMethod('severityFor', [$detail]);
}

function fixedVersionFor(array $detail, array $package): ?string {
    return invokePackagesMethod('fixedVersionFor', [$detail, $package]);
}

function advisoryUrl(array $detail): string {
    return invokePackagesMethod('advisoryUrl', [$detail]);
}

function filterPlatformPackageNames(array $names): array {
    return (new ReflectionMethod(PackagesService::class, 'filterPlatformPackageNames'))->invoke(null, $names);
}

function stripVPrefix(string $version): string {
    return (new ReflectionMethod(PackagesService::class, 'stripVPrefix'))->invoke(null, $version);
}

function summaryCountsFor(array $packages): array {
    $service = new class extends PackagesService {
        public array $fixturePackages = [];

        public function getReport(): array {
            return ['packages' => $this->fixturePackages];
        }
    };
    $service->fixturePackages = $packages;

    return $service->getSummaryCounts();
}

// =========================================================================
// isOutdatedDirect()
// =========================================================================

it('is outdated when direct and a newer version is available', function () {
    expect(isOutdatedDirect(['direct' => true, 'version' => '1.0.0', 'latestVersion' => '1.1.0']))->toBeTrue();
});

it('is never outdated when not a direct dependency, even with a newer version available', function () {
    expect(isOutdatedDirect(['direct' => false, 'version' => '1.0.0', 'latestVersion' => '1.1.0']))->toBeFalse();
});

it('is never outdated when no latest version is known', function () {
    expect(isOutdatedDirect(['direct' => true, 'version' => '1.0.0', 'latestVersion' => null]))->toBeFalse();
});

it('is not outdated when already on the latest version', function () {
    expect(isOutdatedDirect(['direct' => true, 'version' => '1.1.0', 'latestVersion' => '1.1.0']))->toBeFalse();
});

// =========================================================================
// updateKind()
// =========================================================================

it('classifies a changed major segment as major', function () {
    expect(updateKind('1.9.9', '2.0.0'))->toBe('major');
});

it('classifies a changed minor segment (same major) as minor', function () {
    expect(updateKind('1.2.9', '1.3.0'))->toBe('minor');
});

it('classifies a changed patch segment only as patch', function () {
    expect(updateKind('1.2.3', '1.2.4'))->toBe('patch');
});

// =========================================================================
// normalizeSeverity()
// =========================================================================

it('passes through critical/high/low unchanged', function () {
    expect(normalizeSeverity('critical'))->toBe('critical');
    expect(normalizeSeverity('high'))->toBe('high');
    expect(normalizeSeverity('low'))->toBe('low');
});

it('renames OSV\'s "moderate" to "medium"', function () {
    expect(normalizeSeverity('moderate'))->toBe('medium');
});

it('falls back to "unknown" for null or anything unrecognized', function () {
    expect(normalizeSeverity(null))->toBe('unknown');
    expect(normalizeSeverity('informational'))->toBe('unknown');
});

// =========================================================================
// severityFor()
// =========================================================================

it('lowercases the OSV database_specific severity tier', function () {
    expect(severityFor(['database_specific' => ['severity' => 'CRITICAL']]))->toBe('critical');
});

it('is null when no database_specific severity is present', function () {
    expect(severityFor([]))->toBeNull();
});

// =========================================================================
// fixedVersionFor()
// =========================================================================

it('picks the lowest fixed version actually reachable from the installed one', function () {
    $detail = [
        'affected' => [[
            'package' => ['name' => 'guzzlehttp/psr7', 'ecosystem' => 'Packagist'],
            'ranges' => [['events' => [['fixed' => '1.9.1']]], ['events' => [['fixed' => '2.4.0']]]],
        ]],
    ];
    $package = ['name' => 'guzzlehttp/psr7', 'ecosystem' => 'Packagist', 'version' => '1.7.0'];

    // Both 1.9.1 and 2.4.0 are reachable upgrades from 1.7.0 -- the lower
    // one wins, since it's the smaller jump that already fixes it.
    expect(fixedVersionFor($detail, $package))->toBe('1.9.1');
});

it('ignores a fixed version from a different package or ecosystem entry', function () {
    $detail = [
        'affected' => [[
            'package' => ['name' => 'other/package', 'ecosystem' => 'Packagist'],
            'ranges' => [['events' => [['fixed' => '9.9.9']]]],
        ]],
    ];
    $package = ['name' => 'guzzlehttp/psr7', 'ecosystem' => 'Packagist', 'version' => '1.7.0'];

    expect(fixedVersionFor($detail, $package))->toBeNull();
});

it('ignores a "fixed" version that isn\'t actually newer than what\'s installed', function () {
    $detail = [
        'affected' => [[
            'package' => ['name' => 'guzzlehttp/psr7', 'ecosystem' => 'Packagist'],
            'ranges' => [['events' => [['fixed' => '1.5.0']]]], // older than the installed 1.7.0 -- a different, already-passed range.
        ]],
    ];
    $package = ['name' => 'guzzlehttp/psr7', 'ecosystem' => 'Packagist', 'version' => '1.7.0'];

    expect(fixedVersionFor($detail, $package))->toBeNull();
});

// =========================================================================
// advisoryUrl()
// =========================================================================

it('prefers the ADVISORY reference url when one is present', function () {
    $detail = [
        'id' => 'GHSA-xxxx',
        'references' => [
            ['type' => 'WEB', 'url' => 'https://example.com/web'],
            ['type' => 'ADVISORY', 'url' => 'https://example.com/advisory'],
        ],
    ];

    expect(advisoryUrl($detail))->toBe('https://example.com/advisory');
});

it('falls back to an osv.dev link built from the id when there\'s no ADVISORY reference', function () {
    expect(advisoryUrl(['id' => 'GHSA-xxxx', 'references' => []]))->toBe('https://osv.dev/vulnerability/GHSA-xxxx');
});

// =========================================================================
// filterPlatformPackageNames()
// =========================================================================

it('filters out php and ext-* platform package names', function () {
    $names = ['php', 'php-64bit', 'ext-json', 'ext-curl', 'guzzlehttp/guzzle'];

    expect(filterPlatformPackageNames($names))->toBe(['guzzlehttp/guzzle']);
});

// =========================================================================
// stripVPrefix()
// =========================================================================

it('strips a leading v only when directly followed by a digit', function () {
    expect(stripVPrefix('v5.8.1'))->toBe('5.8.1');
    expect(stripVPrefix('1.0.6'))->toBe('1.0.6');
    expect(stripVPrefix('verbb/formie'))->toBe('verbb/formie'); // "v" not followed by a digit -- not a version prefix.
});

// =========================================================================
// getSummaryCounts()
// =========================================================================

it('aggregates vulnerability/update counts across the package report, skipping transitive dependencies for update counts', function () {
    $counts = summaryCountsFor([
        ['direct' => true, 'version' => '1.0.0', 'latestVersion' => '2.0.0', 'vulnerabilities' => [['severity' => 'critical'], ['severity' => 'low']]],
        ['direct' => true, 'version' => '1.0.0', 'latestVersion' => '1.0.1', 'vulnerabilities' => []],
        ['direct' => false, 'version' => '1.0.0', 'latestVersion' => '5.0.0', 'vulnerabilities' => [['severity' => 'moderate']]],
    ]);

    expect($counts)->toBe([
        'vulnerablePackageCount' => 2,
        'vulnerabilityCount' => 3,
        'criticalVulnerabilityCount' => 1,
        'outdatedDirectCount' => 2,
        'updateCounts' => ['major' => 1, 'minor' => 0, 'patch' => 1],
        'severityCounts' => ['critical' => 1, 'high' => 0, 'medium' => 1, 'low' => 1, 'unknown' => 0],
    ]);
});

it('is all zeroes for an empty package report', function () {
    expect(summaryCountsFor([]))->toBe([
        'vulnerablePackageCount' => 0,
        'vulnerabilityCount' => 0,
        'criticalVulnerabilityCount' => 0,
        'outdatedDirectCount' => 0,
        'updateCounts' => ['major' => 0, 'minor' => 0, 'patch' => 0],
        'severityCounts' => ['critical' => 0, 'high' => 0, 'medium' => 0, 'low' => 0, 'unknown' => 0],
    ]);
});
