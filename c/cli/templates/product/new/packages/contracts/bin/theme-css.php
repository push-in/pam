<?php

declare(strict_types=1);

/**
 * Writes the theme of the product design-token contract for one surface.
 *
 * Native (default): the PAM Native UI tokens (`:root { --p-*: ... }`).
 * `pam-native.json` "theme.tokens" points the UI library at the result,
 * resolved at compile time:
 *
 *     php ../../packages/contracts/bin/theme-css.php > src/theme.css
 *
 * Desktop (`--desktop`): CSS custom properties for PAM Desktop stylesheets,
 * the dark values in a `prefers-color-scheme` block. `src/app.css` imports it:
 *
 *     php ../../packages/contracts/bin/theme-css.php --desktop > src/theme.css
 */

$arguments = array_slice($argv, 1);
$desktop = in_array('--desktop', $arguments, true);
$paths = array_values(array_filter($arguments, static fn (string $argument): bool => !str_starts_with($argument, '--')));
$path = $paths[0] ?? dirname(__DIR__).'/design-tokens.json';
$document = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
if (!is_array($document) || ($document['schemaVersion'] ?? null) !== 1 || count($document['themes'] ?? []) !== 2) {
    fwrite(STDERR, "Incompatible design token contract.\n");
    exit(1);
}

/** Mixes two #rrggbb colours: $weight of $a. */
$mix = static function (string $a, string $b, float $weight): string {
    $channel = static fn (string $hex, int $index): int => (int) hexdec(substr($hex, 1 + 2 * $index, 2));
    $out = '#';
    for ($index = 0; $index < 3; $index++) {
        $out .= sprintf('%02x', (int) round($channel($a, $index) * $weight + $channel($b, $index) * (1 - $weight)));
    }
    return $out;
};

$palette = static function (array $colors, bool $dark) use ($mix): array {
    $edge = $dark ? '#ffffff' : '#000000';
    return [
        'bg' => $colors['background'],
        'surface' => $colors['surface'],
        'surface-muted' => $colors['surfaceRaised'],
        'surface-pressed' => $mix($colors['foreground'], $colors['surfaceRaised'], 0.08),
        'border' => $colors['border'],
        'border-strong' => $mix($colors['foreground'], $colors['border'], 0.35),
        'text' => $colors['foreground'],
        'text-muted' => $colors['mutedForeground'],
        'text-subtle' => $mix($colors['mutedForeground'], $colors['background'], 0.7),
        'accent' => $colors['primary'],
        'accent-pressed' => $mix($edge, $colors['primary'], 0.15),
        'on-accent' => $colors['onPrimary'],
        'accent-soft' => $mix($colors['primary'], $colors['background'], 0.12),
        'accent-soft-pressed' => $mix($colors['primary'], $colors['background'], 0.2),
        'accent-text' => $dark ? $colors['primary'] : $mix($colors['primary'], $colors['foreground'], 0.8),
        'success' => $colors['success'],
        'success-soft' => $mix($colors['success'], $colors['background'], 0.12),
        'warning' => $colors['warning'],
        'warning-soft' => $mix($colors['warning'], $colors['background'], 0.12),
        'danger' => $colors['danger'],
        'danger-soft' => $mix($colors['danger'], $colors['background'], 0.12),
        'info' => $colors['focus'],
        'info-soft' => $mix($colors['focus'], $colors['background'], 0.12),
    ];
};

[$light, $dark] = $document['themes'];
$header = '/* Generated from packages/contracts/design-tokens.json: run `composer theme` after editing it. */';

if ($desktop) {
    $variables = static function (array $colors, bool $dark) use ($mix): array {
        return [
            'background' => $colors['background'],
            'surface' => $colors['surface'],
            'surface-raised' => $colors['surfaceRaised'],
            'border' => $colors['border'],
            'text' => $colors['foreground'],
            'muted' => $colors['mutedForeground'],
            'accent' => $colors['primary'],
            'accent-strong' => $mix($dark ? '#ffffff' : '#000000', $colors['primary'], 0.15),
            'on-accent' => $colors['onPrimary'],
            'success' => $colors['success'],
            'warning' => $colors['warning'],
            'danger' => $colors['danger'],
            'focus' => $colors['focus'],
        ];
    };
    $lines = [$header, ':root {'];
    foreach ($variables($light['colors'], false) as $name => $value) {
        $lines[] = "    --{$name}: {$value};";
    }
    $lines[] = '}';
    $lines[] = '';
    $lines[] = '@media (prefers-color-scheme: dark) {';
    $lines[] = '    :root {';
    foreach ($variables($dark['colors'], true) as $name => $value) {
        $lines[] = "        --{$name}: {$value};";
    }
    $lines[] = '    }';
    $lines[] = '}';
    echo implode("\n", $lines), "\n";
    return;
}

$lines = [$header, ':root {'];
foreach ($palette($light['colors'], false) as $name => $value) {
    $lines[] = "    --p-{$name}: {$value};";
}
foreach ($palette($dark['colors'], true) as $name => $value) {
    $lines[] = "    --p-{$name}-dark: {$value};";
}
[$small, $medium, $large, $extra] = $document['radii'];
[$fast, $normal] = $document['motionMs'];
$lines[] = "    --p-radius-sm: {$small}px;";
$lines[] = "    --p-radius: {$medium}px;";
$lines[] = "    --p-radius-lg: {$large}px;";
$lines[] = "    --p-radius-xl: {$extra}px;";
$lines[] = "    --p-touch: {$document['minimumTouchTarget']}px;";
$lines[] = "    --p-motion-fast: {$fast}ms;";
$lines[] = "    --p-motion: {$normal}ms;";
$lines[] = '}';
echo implode("\n", $lines), "\n";
