<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/ProductSurface.php';
require dirname(__DIR__).'/src/ReadinessState.php';
require dirname(__DIR__).'/src/ContractVersion.php';
require dirname(__DIR__).'/src/ProductMutationKind.php';
require dirname(__DIR__).'/src/MutationResultState.php';
require dirname(__DIR__).'/src/MutationDeliveryState.php';
require dirname(__DIR__).'/src/ProductMutation.php';
require dirname(__DIR__).'/src/ProductMutationReceipt.php';
require dirname(__DIR__).'/src/ProductSnapshot.php';

use Product\Contracts\ProductMutation;
use Product\Contracts\ProductMutationReceipt;
use Product\Contracts\MutationDeliveryState;
use Product\Contracts\ProductSnapshot;
use Product\Contracts\ProductSurface;

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$schema = json_decode((string) file_get_contents(dirname(__DIR__).'/schema/product-snapshot.schema.json'), true, flags: JSON_THROW_ON_ERROR);
expect($schema['properties']['versionCode']['const'] === 1, 'Schema version must be 1.');
expect($schema['properties']['surfaceCode']['enum'] === [1, 2, 3], 'Schema surfaces must remain sequential.');
expect($schema['properties']['stateCode']['enum'] === [1, 2, 3], 'Schema states must remain sequential.');
$mutationSchema = json_decode((string) file_get_contents(dirname(__DIR__).'/schema/product-mutation.schema.json'), true, flags: JSON_THROW_ON_ERROR);
$receiptSchema = json_decode((string) file_get_contents(dirname(__DIR__).'/schema/product-mutation-receipt.schema.json'), true, flags: JSON_THROW_ON_ERROR);
expect($mutationSchema['properties']['mutationKindCode']['const'] === 1, 'Check-in mutation code must be 1.');
expect($receiptSchema['properties']['mutationStateCode']['const'] === 1, 'Accepted mutation state must be 1.');
$tokenSchema = json_decode((string) file_get_contents(dirname(__DIR__).'/schema/product-design-tokens.schema.json'), true, flags: JSON_THROW_ON_ERROR);
$tokens = json_decode((string) file_get_contents(dirname(__DIR__).'/design-tokens.json'), true, flags: JSON_THROW_ON_ERROR);
expect($tokenSchema['additionalProperties'] === false, 'Design token schema must be fail-closed.');
expect(array_keys($tokens) === ['schemaVersion', 'themes', 'spacing', 'radii', 'motionMs', 'minimumTouchTarget'], 'Design token document has unknown or missing fields.');
expect($tokens['schemaVersion'] === 1, 'Design token schema version must be 1.');
expect(array_column($tokens['themes'], 'modeCode') === [1, 2], 'Theme modes must use sequential integer codes.');
expect(array_column($tokens['themes'], 'name') === ['light', 'dark'], 'Theme order changed unexpectedly.');
expect($tokens['spacing'] === [4, 8, 12, 16, 24, 32, 48], 'Spacing must preserve the 4/8 rhythm.');
expect($tokens['radii'] === [8, 12, 16, 24], 'Radius scale changed unexpectedly.');
expect($tokens['motionMs'] === [150, 240, 360], 'Motion must remain bounded.');
expect($tokens['minimumTouchTarget'] >= 48, 'Touch targets must remain accessible.');
foreach ($tokens['themes'] as $theme) {
    expect(array_keys($theme) === ['modeCode', 'name', 'colors'], 'Theme has unknown or missing fields.');
    expect(array_keys($theme['colors']) === ['background', 'surface', 'surfaceRaised', 'foreground', 'mutedForeground', 'border', 'primary', 'onPrimary', 'success', 'warning', 'danger', 'focus'], 'Theme colors have unknown or missing roles.');
    foreach ($theme['colors'] as $color) {
        expect(is_string($color) && preg_match('/^#[0-9a-f]{6}$/D', $color) === 1, 'Theme colors must use canonical lowercase hex.');
    }
}

foreach ([ProductSurface::Server, ProductSurface::Native, ProductSurface::Desktop] as $surface) {
    $snapshot = ProductSnapshot::operational($surface)->toArray();
    expect($snapshot['versionCode'] === 1, 'Snapshot version must be 1.');
    expect($snapshot['surfaceCode'] === $surface->value, 'Snapshot surface must round-trip.');
    expect($snapshot['stateCode'] === 1, 'Operational state must use code 1.');
    expect($snapshot['headline'] === 'All systems ready', 'Operational headline changed unexpectedly.');
}

$decoded = ProductSnapshot::fromArray([
    'versionCode' => 1,
    'surfaceCode' => 1,
    'stateCode' => 2,
    'headline' => 'Scheduled maintenance',
]);
expect($decoded->toArray()['stateCode'] === 2, 'Decoded state must round-trip.');

$mutation = ProductMutation::checkIn('check-in:device-1:1');
$receipt = ProductMutationReceipt::fromArray(ProductMutationReceipt::accepted($mutation)->toArray());
expect($mutation->toArray()['mutationKindCode'] === 1, 'Check-in mutation kind must be 1.');
expect($receipt->toArray() === [
    'versionCode' => 1,
    'mutationKindCode' => 1,
    'mutationStateCode' => 1,
    'idempotencyKey' => 'check-in:device-1:1',
], 'Accepted mutation receipt must round-trip.');
expect(MutationDeliveryState::Delivered->value === 1, 'Delivered state must be 1.');
expect(MutationDeliveryState::Queued->value === 2, 'Queued state must be 2.');

$invalidMutationRejected = false;
try {
    ProductMutation::fromArray(['versionCode' => 1, 'mutationKindCode' => '1', 'idempotencyKey' => '../unsafe']);
} catch (Throwable) {
    $invalidMutationRejected = true;
}
expect($invalidMutationRejected, 'Invalid mutation types and keys must be rejected.');

foreach ([
    ['versionCode' => 2, 'surfaceCode' => 1, 'stateCode' => 1, 'headline' => 'Future'],
    ['versionCode' => 1, 'surfaceCode' => '1', 'stateCode' => 1, 'headline' => 'Wrong type'],
    ['versionCode' => 1, 'surfaceCode' => 1, 'stateCode' => 9, 'headline' => 'Unknown state'],
] as $invalid) {
    $rejected = false;
    try {
        ProductSnapshot::fromArray($invalid);
    } catch (Throwable) {
        $rejected = true;
    }
    expect($rejected, 'Invalid snapshot must be rejected.');
}

// The Native and Desktop themes are generated from this contract.
$generator = dirname(__DIR__).'/bin/theme-css.php';
foreach (['native' => [], 'desktop' => ['--desktop']] as $surface => $flags) {
    $theme = dirname(__DIR__, 3)."/apps/{$surface}/src/theme.css";
    if (!is_file($theme)) {
        continue;
    }
    ob_start();
    (static function () use ($generator, $flags): void {
        $argv = [$generator, ...$flags];
        require $generator;
    })();
    expect(ob_get_clean() === file_get_contents($theme), "apps/{$surface}/src/theme.css is out of date: run `composer theme` in apps/{$surface}.");
}

echo "Cross-surface product contract verified.\n";
