<?php

/**
 * Pure-unit test bootstrap: the Craft app is never booted here, so \Craft and \Yii --
 * both global classes outside the PSR-4 autoload map -- have to be pulled in by hand.
 * Craft::$app stays null for the whole suite; production code that guards on
 * `Craft::$app instanceof ...` before touching a service correctly skips those paths,
 * and Craft::t()/Yii::t() fall back to plain strtr() interpolation without translation.
 * Ported from core-seo-geo's own tests/Pest.php -- same house convention, see that
 * plugin's docblock for the fuller rationale.
 */
require_once dirname(__DIR__) . '/vendor/yiisoft/yii2/Yii.php';
require_once dirname(__DIR__) . '/vendor/craftcms/cms/src/Craft.php';

use JsonSchema\Validator;
use yii\db\BaseActiveRecord;

/**
 * Populates an `ActiveRecord`'s attribute storage directly via reflection,
 * bypassing `setAttribute()`/magic `__set()` -- both of those validate the
 * attribute name against `static::attributes()`, which calls
 * `static::getTableSchema()`, which needs a real `Craft::$app->getDb()`
 * connection this pure-unit suite never boots. Reading the attribute back
 * afterwards (`$record->name`, `$record->getAttribute('name')`) needs no such
 * validation -- both check this same internal array first -- so a record
 * populated this way behaves exactly like a real one for any method that
 * only reads attributes it already expects to be there.
 *
 * @param BaseActiveRecord $record
 * @param array<string, mixed> $attributes
 * @return void
 */
function setRawAttributes(BaseActiveRecord $record, array $attributes): void {
    (new ReflectionProperty(BaseActiveRecord::class, '_attributes'))->setValue($record, $attributes);
}

/**
 * Root of the repo-level, versioned JSON contract both Bouy and Harbour's test
 * suites read from -- see `contracts/bouy-harbour/README.md`. Three levels up
 * from this file (tests/ -> bouy/ -> plugins/ -> repo root) rather than anything
 * resolved through either plugin's own path-repository install, so this still
 * works whether or not the root site's `composer install` has run.
 *
 * @return string
 */
function contractDir(): string {
    return dirname(__DIR__, 3) . '/contracts/bouy-harbour';
}

/**
 * Decodes `contracts/bouy-harbour/{$version}/{$name}.example.json` -- the one
 * literal payload both plugins' tests are written against, so a producer test
 * here and a consumer test on Harbour's side can't quietly drift apart.
 *
 * @param string $name e.g. `'status'`, `'response-times'`.
 * @param string $version Contract version directory, e.g. `'v1'`.
 * @return array
 */
function contractExample(string $name, string $version = 'v1'): array {
    $path = contractDir() . "/{$version}/{$name}.example.json";

    return json_decode((string) file_get_contents($path), true);
}

/**
 * Asserts `$data` (a plain PHP array/object, typically straight off a
 * controller's `json_decode($response->data)`) validates against
 * `contracts/bouy-harbour/{$version}/{$name}.schema.json` -- the producer half
 * of the contract: proves Bouy's real output, not just its example fixture,
 * matches the shape Harbour's consumer tests are written against.
 *
 * @param mixed $data
 * @param string $name
 * @param string $version
 * @return void
 */
function assertMatchesContractSchema(mixed $data, string $name, string $version = 'v1'): void {
    $schemaPath = contractDir() . "/{$version}/{$name}.schema.json";
    $schema = json_decode((string) file_get_contents($schemaPath));

    // The validator mutates nested arrays into stdClass as it walks them, so
    // it needs to work from a fresh json_decode(..., associative: false)
    // rather than the associative array callers naturally have on hand from
    // a controller's own JSON response.
    $object = json_decode(json_encode($data));

    $validator = new Validator();
    $validator->validate($object, $schema);

    $errors = array_map(
        static fn(array $error): string => sprintf('[%s] %s', $error['property'], $error['message']),
        $validator->getErrors(),
    );

    expect($validator->isValid())->toBeTrue(implode("\n", $errors));
}
