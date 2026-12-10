<?php

declare(strict_types=1);

/*
 * Set this extension's configuration in a TYPO3 settings.php, for verify.sh.
 *
 * ⚠️ The values arrive as SEPARATE argv entries, not as a JSON blob, on purpose.
 * The first version of this passed JSON through a shell string into `php -r`,
 * and the nested quoting silently ate the values — every case rendered as if no
 * domain were configured, which looked exactly like a broken extension. Same
 * family as a regex dying across YAML → sh → node: if a value has to survive
 * three quoting layers, remove the layers rather than escaping harder.
 *
 *   php scripts/set-config.php <settings.php> <domain> <api> [--server=<value>] [--stale]
 *
 * `--server=<value>` stores the "Self-hosted server" setting (an empty value
 * stores it empty); without it the key is left out, as on a site configured
 * before 1.2.0. `--stale` also stores the retired `companion` key, to prove
 * that a value left behind by an older version is ignored.
 */

$usage = "usage: set-config.php <settings.php> <domain> <api> [--server=<value>] [--stale]\n";

if ($argc < 4) {
    fwrite(STDERR, $usage);
    exit(2);
}

[, $file, $domain, $api] = $argv;
$server = null;
$stale = false;

foreach (array_slice($argv, 4) as $option) {
    if (str_starts_with($option, '--server=')) {
        $server = substr($option, strlen('--server='));
    } elseif ($option === '--stale') {
        $stale = true;
    } else {
        fwrite(STDERR, $usage);
        exit(2);
    }
}

if (!is_file($file)) {
    fwrite(STDERR, "REFUSING: no such settings file: $file\n");
    exit(1);
}

$config = require $file;
$config['EXTENSIONS']['pulse_analytics'] = [
    'domain' => $domain,
    'api' => $api,
];
if ($server !== null) {
    $config['EXTENSIONS']['pulse_analytics']['server'] = $server;
}
if ($stale) {
    $config['EXTENSIONS']['pulse_analytics']['companion'] = '1';
}

file_put_contents($file, '<?php' . PHP_EOL . 'return ' . var_export($config, true) . ';' . PHP_EOL);
