<?php

use digitalastronaut\craftbouy\services\HousekeepingService;

/**
 * Covers `fileFingerprint()` only -- the one new helper that touches nothing
 * but the filesystem. `lockfileFingerprint()`/`platformFingerprint()` go
 * through `Craft::getAlias('@root')`/`Craft::$app->getDb()`, both of which
 * need a real booted app this pure-unit suite never has (see `tests/Pest.php`),
 * so they belong in an integration suite instead -- same split
 * `PackagesServiceTest`'s own docblock already draws for that service's
 * filesystem/HTTP/DB-dependent methods.
 */
function fileFingerprint(string $path): string {
    return (new ReflectionMethod(HousekeepingService::class, 'fileFingerprint'))->invoke(new HousekeepingService(), $path);
}

it('is "absent" for a path that does not exist', function () {
    expect(fileFingerprint(sys_get_temp_dir() . '/bouy-housekeeping-test-missing-' . uniqid()))->toBe('absent');
});

it('is "mtime:size" for a file that exists', function () {
    $path = tempnam(sys_get_temp_dir(), 'bouy-housekeeping-test-');
    file_put_contents($path, 'content');

    try {
        expect(fileFingerprint($path))->toBe(filemtime($path) . ':' . filesize($path));
    } finally {
        unlink($path);
    }
});

it('changes when the file\'s content (and so its size) changes', function () {
    $path = tempnam(sys_get_temp_dir(), 'bouy-housekeeping-test-');
    file_put_contents($path, 'short');
    $before = fileFingerprint($path);

    file_put_contents($path, 'a much longer replacement body');
    touch($path, time() + 1);
    $after = fileFingerprint($path);

    try {
        expect($after)->not->toBe($before);
    } finally {
        unlink($path);
    }
});
