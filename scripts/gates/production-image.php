<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

/*
 * What the production image promises (infra/api/Dockerfile, stage prod), read from inside a running container by
 * the PHP it runs on: prod mode, worker mode, php.ini-production, Symfony's OPcache values, the kernel's preload list
 * wired and warmed at build, and no dev packages. Each can go quietly: a build argument left at dev, a stage copying
 * the wrong ini, a composer install without --no-dev all still serve every request, only slower or with more exposed.
 *
 * Usage, against the prod compose stack: docker compose -f compose.yaml -f compose.prod.yaml exec -T api php < scripts/gates/production-image.php
 * or: php production-image.php [APP_DIR] [STATUS_FILE] [DPKG_STATUS] [SEARCH_PATH] (defaults: the current directory,
 * /proc/1/status, the server's own, /var/lib/dpkg/status and $PATH, which the check's test replaces with written ones).
 */

$app = rtrim($argv[1] ?? (string) getcwd(), '/');
$status = $argv[2] ?? '/proc/1/status';
$dpkg = $argv[3] ?? '/var/lib/dpkg/status';
$searchPath = $argv[4] ?? (string) getenv('PATH');
$problems = [];

$env = $_SERVER['APP_ENV'] ?? getenv('APP_ENV');
if ('prod' !== $env) {
    $problems[] = \sprintf('APP_ENV is "%s", not prod', is_string($env) ? $env : '');
}

// FrankenPHP's worker mode (infra/api/Dockerfile, stage base): the kernel boots once per worker, not per request.
$worker = getenv('FRANKENPHP_CONFIG');
if (!is_string($worker) || !preg_match('#\bworker\s+\./public/index\.php\b#', $worker)) {
    $problems[] = \sprintf('FRANKENPHP_CONFIG is "%s": no worker on public/index.php, so every request boots the kernel', is_string($worker) ? $worker : '');
}

// Its Caddy writes a link's token [token] in every log line, the error line of a failed request included
// (infra/api/log-filter.caddy, imported into FrankenPHP's global options; infra/edge/tests/token-free-logs.test.sh).
$caddy = getenv('CADDY_GLOBAL_OPTIONS');
$filter = is_string($caddy) && preg_match('#^import\s+(\S+)$#', trim($caddy), $named) ? $named[1] : null;
if (null === $filter || !is_file($filter) || !str_contains((string) file_get_contents($filter), 'request>uri regexp')) {
    $problems[] = \sprintf('CADDY_GLOBAL_OPTIONS is "%s": no log filter imported, so a link\'s token reaches the server\'s error lines', is_string($caddy) ? $caddy : '');
}

$off = static fn (string $key): bool => in_array(strtolower((string) ini_get($key)), ['', '0', 'off', 'false', 'no'], true);
if ('-1' !== ini_get('zend.assertions')) {
    $problems[] = \sprintf('zend.assertions is %s, not -1 (php.ini-production)', var_export(ini_get('zend.assertions'), true));
}
if (!$off('display_errors')) {
    $problems[] = 'display_errors is on (php.ini-production turns it off)';
}
// Nothing here reads an upload's progress, and its handler on multipart requests was PHP2Shell's way in
// (CVE-2026-109618, fixed in PHP 8.5.12): off, so an engine flaw of that class has one door fewer.
if (!$off('session.upload_progress.enabled')) {
    $problems[] = 'session.upload_progress.enabled is on: nothing reads upload progress (infra/api/conf.d/10-app.ini turns it off)';
}
if ('0' !== ini_get('opcache.validate_timestamps')) {
    $problems[] = 'opcache.validate_timestamps is not 0: every request checks every file for a change';
}

// At least Symfony's recommended values (https://symfony.com/doc/current/performance.html).
foreach (['opcache.memory_consumption' => 256, 'opcache.max_accelerated_files' => 32531, 'opcache.interned_strings_buffer' => 32, 'realpath_cache_ttl' => 600] as $key => $least) {
    if ((int) ini_get($key) < $least) {
        $problems[] = \sprintf('%s is %s, below %d', $key, var_export(ini_get($key), true), $least);
    }
}

$preload = (string) ini_get('opcache.preload');
if ($preload !== $app.'/config/preload.php' || !is_file($preload)) {
    $problems[] = \sprintf('opcache.preload is "%s", not %s/config/preload.php', $preload, $app);
}
// The server is not root (below), and PHP then ignores a named preload user, with a warning at every start, and preloads all the same.
if ('' !== (string) ini_get('opcache.preload_user')) {
    $problems[] = \sprintf('opcache.preload_user is "%s": PHP reads it only in a server started as root, which this one never is', (string) ini_get('opcache.preload_user'));
}
if ([] === (glob($app.'/var/cache/prod/*.preload.php') ?: [])) {
    $problems[] = 'var/cache/prod holds no preload list: the cache was not warmed at build, so nothing is preloaded';
}

$installed = is_file($app.'/vendor/composer/installed.php') ? require $app.'/vendor/composer/installed.php' : null;
if (!is_array($installed) || false !== ($installed['root']['dev'] ?? null)) {
    $problems[] = 'the dev packages are installed (composer install without --no-dev)';
}

// The server runs as a user of its own: a flaw in PHP, Caddy or the code then reaches what that user may touch, not
// the whole container. Read from the server's process, not from this one, which `docker compose exec --user` could change.
$uids = is_readable($status) && preg_match('/^Uid:\s+(\d+)\s+(\d+)\s+(\d+)\s+(\d+)/m', (string) file_get_contents($status), $m) ? array_slice($m, 1) : null;
if (null === $uids) {
    $problems[] = \sprintf('%s holds no Uid line: whether the server runs as root cannot be told', $status);
} elseif (in_array('0', $uids, true)) {
    $problems[] = \sprintf('the server runs as root (uids %s): the image sets no USER of its own', implode(' ', $uids));
}

// No C toolchain: the base image keeps the one PHP's extensions are built with, and the production stage purges it
// (infra/api/Dockerfile), since a compiler left in place lets a flaw in the code build a native tool where it stands.
// Read from the packages dpkg holds installed and from the commands the path finds, so neither a package nor a binary
// left by another way passes; a package list that cannot be read is a failure, not a pass.
if (!is_readable($dpkg)) {
    $problems[] = \sprintf('%s cannot be read: whether a C toolchain is installed cannot be told', $dpkg);
} else {
    $toolchain = [];
    foreach (preg_split('/\n\s*\n/', (string) file_get_contents($dpkg)) ?: [] as $stanza) {
        if (preg_match('/^Package: (\S+)$/m', $stanza, $package) && preg_match('/^Status: install ok installed$/m', $stanza)
            && preg_match('/^(gcc|g\+\+|cpp)(-\d+)?$|^(make|binutils|libc6-dev|linux-libc-dev)$/', $package[1])) {
            $toolchain[] = $package[1];
        }
    }
    if ([] !== $toolchain) {
        $problems[] = \sprintf('a C toolchain is installed (%s): the production stage purges what the base image built with', implode(', ', $toolchain));
    }
}
$found = [];
foreach (array_filter(explode(':', $searchPath)) as $directory) {
    foreach (array_merge(['cc', 'c++', 'gcc', 'make'], array_map('basename', glob($directory.'/gcc-[0-9]*') ?: [])) as $command) {
        if (is_file($directory.'/'.$command) && is_executable($directory.'/'.$command)) {
            $found[] = $directory.'/'.$command;
        }
    }
}
if ([] !== $found) {
    $problems[] = \sprintf('a compiler or make is on the path (%s)', implode(', ', array_unique($found)));
}

if ([] !== $problems) {
    fwrite(\STDOUT, \sprintf("production-image: FAIL — %d problem(s):\n", count($problems)));
    foreach ($problems as $problem) {
        fwrite(\STDOUT, '  '.$problem."\n");
    }
    exit(1);
}
fwrite(\STDOUT, "production-image: OK — prod mode, worker mode, production ini, Symfony's OPcache values, preload warmed, no dev packages, not root, tokens filtered from the logs, no C toolchain\n");
