<?php

declare(strict_types=1);

/*
 * Runs the same rules through PHPStan and through Mago + bridge on fixtures/,
 * and diffs the findings by file, line, identifier and message.
 *
 * Usage: php bin/compare.php [dir with phpstan.neon + mago.toml, default fixtures/]
 */

$root = dirname(__DIR__);
$fixtures = realpath($argv[1] ?? $root.'/fixtures');

exec(sprintf('cd %s && %s/vendor/bin/phpstan analyse -c phpstan.neon --error-format=json --no-progress 2>/dev/null', escapeshellarg($fixtures), $root), $out);
$phpstan = [];
// PHPStan's own rules are not bridged. The fixtures trigger these on purpose, and they cannot
// be ignored: example.missingReturn must land on the same lines as return.missing, which is
// checked below.
$ownIdentifiers = ['return.missing', 'return.never'];
// PHPStan's own errors the fixtures trigger as a side effect and that cannot be ignored: hooks
// need PHP 8.4, which the analysed range starts below.
$skippedIdentifiers = ['property.hooksNotSupported'];
$own = [];
$relative = static fn (string $path): string => str_replace(dirname($fixtures, 2).'/', '', (string) realpath($fixtures.'/'.$path) ?: $path);
foreach (json_decode(implode("\n", $out), true, flags: JSON_THROW_ON_ERROR)['files'] as $file => $data) {
    $file = preg_replace('/ \(in context of .*\)$/', '', $file);
    foreach ($data['messages'] as $message) {
        $identifier = $message['identifier'] ?? '?';
        if (\in_array($identifier, $skippedIdentifiers, true)) {
            continue;
        }
        if (\in_array($identifier, $ownIdentifiers, true)) {
            $own[$identifier][] = sprintf('%s:%d', $relative($file), $message['line']);

            continue;
        }
        $phpstan[] = sprintf('%s:%d %s %s', $relative($file), $message['line'], $identifier, $message['message']);
    }
}

$out = [];
$start = hrtime(true);
exec(sprintf('cd %s && %s/vendor/bin/mago --config mago.toml analyze --reporting-format=json 2>/dev/null', escapeshellarg($fixtures), $root), $out);
$magoMs = (hrtime(true) - $start) / 1e6;
$mago = [];
$unsupported = [];
foreach (json_decode(implode("\n", $out), true, flags: JSON_THROW_ON_ERROR)['issues'] as $issue) {
    if (!str_starts_with($issue['code'], 'phpstan-bridge/')) {
        continue;
    }
    $span = $issue['annotations'][0]['span'];
    $entry = sprintf('%s:%d %s %s', $relative($span['file_id']['path']), $span['start']['line'], substr($issue['code'], strlen('phpstan-bridge/')), $issue['message']);
    str_ends_with($issue['code'], '/MagoBridgeUnsupported') ? $unsupported[] = $entry : $mago[] = $entry;
}

sort($phpstan);
sort($mago);
// Findings are compared by location, identifier and message.
// Multiset difference: a trait analysed for two classes reports the same line twice.
$minus = static function (array $from, array $remove): array {
    foreach ($remove as $line) {
        $key = array_search($line, $from, true);
        if (false !== $key) {
            unset($from[$key]);
        }
    }

    return array_values($from);
};
$onlyPhpstan = $minus($phpstan, $mago);
$onlyMago = $minus($mago, $phpstan);

printf("PHPStan: %d  Mago+bridge: %d  identical: %d  (mago run %.0f ms)\n", count($phpstan), count($mago), count($phpstan) - count($onlyPhpstan), $magoMs);
foreach ($onlyPhpstan as $line) {
    echo "  only PHPStan: $line\n";
}
foreach ($onlyMago as $line) {
    echo "  only Mago:    $line\n";
}
foreach ($unsupported as $line) {
    echo "  unsupported:  $line\n";
}

// The bridge's example.missingReturn against PHPStan's own return.missing, line for line.
$bridgeMissingReturn = [];
foreach ($mago as $line) {
    [$location, $identifier] = explode(' ', $line, 3);
    if ('example.missingReturn' === $identifier) {
        $bridgeMissingReturn[] = $location;
    }
}
$ownMissingReturn = $own['return.missing'] ?? [];
sort($ownMissingReturn);
sort($bridgeMissingReturn);
$ownMismatch = $ownMissingReturn !== $bridgeMissingReturn;
if ($ownMismatch) {
    printf("  return.missing (PHPStan's own) on %s, example.missingReturn (bridge) on %s\n", implode(', ', $ownMissingReturn), implode(', ', $bridgeMissingReturn));
}

exit([] === $onlyPhpstan && [] === $onlyMago && [] === $unsupported && !$ownMismatch ? 0 : 1);
