<?php

/**
 * ryanhs/chess.php still uses PHP 7 curly-brace string offsets.
 * Rewrite them to square brackets so the package loads on PHP 8+.
 */
$path = dirname(__DIR__).'/vendor/ryanhs/chess.php/src/Chess.php';

if (! is_file($path)) {
    fwrite(STDERR, "Chess.php not found; skip patch.\n");
    exit(0);
}

$source = file_get_contents($path);
if ($source === false) {
    fwrite(STDERR, "Unable to read Chess.php\n");
    exit(1);
}

$patched = preg_replace('/\$([a-zA-Z_][a-zA-Z0-9_]*)\{(\d+|\$[a-zA-Z_][a-zA-Z0-9_]*)\}/', '\$$1[$2]', $source);
$patched = preg_replace(
    '/(\$[a-zA-Z_][a-zA-Z0-9_]*(?:\[[^\]]+\])+)\{(\d+|\$[a-zA-Z_][a-zA-Z0-9_]*)\}/',
    '$1[$2]',
    $patched ?? $source,
);

if ($patched === null || $patched === $source) {
    if (! str_contains($source, '{')) {
        echo "Chess.php already PHP 8 compatible.\n";
        exit(0);
    }
    // Still may have been partially patched; check for remaining offset curls of form var{n}
    if (! preg_match('/\$[a-zA-Z_][a-zA-Z0-9_]*(?:\[[^\]]+\])?\{\d+|\$[a-zA-Z_]/', $source)) {
        echo "Chess.php already PHP 8 compatible.\n";
        exit(0);
    }
}

if ($patched !== null && $patched !== $source) {
    file_put_contents($path, $patched);
    echo "Patched ryanhs/chess.php for PHP 8 string offsets.\n";
} else {
    echo "No changes applied to Chess.php.\n";
}
