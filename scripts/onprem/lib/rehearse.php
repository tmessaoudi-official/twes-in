<?php

// SPDX-License-Identifier: AGPL-3.0-or-later
// What twes rehearse (rehearse.sh beside this) needs a language for, run in the release's own api image, since a shop's
// computer has Docker and no PHP:
//   guard     what compose merged, on standard input: one line for each way out of the rehearsal it holds, none when closed
//   backups   `pgbackrest info --output=json` on standard input: the latest backup's label and its database's size in bytes
//   sign-in   the address given and the password on standard input: signs in as a browser does, and reads the session back

declare(strict_types=1);

const STARTED = ['postgres', 'restore', 'migrate', 'api'];

/** @return list<string> */
function openings(string $merged): array
{
    /** @var array<string, mixed> $merged */
    $merged = json_decode($merged, true, 64, \JSON_THROW_ON_ERROR);
    $project = $merged['name'] ?? '';
    $found = [];
    foreach (STARTED as $name) {
        $service = $merged['services'][$name] ?? null;
        if (null === $service) {
            $found[] = "$name: this release has no such service";
            continue;
        }
        if ([] !== ($service['ports'] ?? [])) {
            $found[] = "$name: publishes a port";
        }
        if (isset($service['network_mode'])) {
            $found[] = "$name: runs on the network {$service['network_mode']}";
        }
        foreach (array_keys($service['networks'] ?? []) as $network) {
            if (true !== ($merged['networks'][$network]['internal'] ?? null)) {
                $found[] = "$name: its network $network leads outside";
            }
        }
        if ('no' !== ($service['restart'] ?? 'no')) {
            $found[] = "$name: comes back by itself (restart: {$service['restart']})";
        }
        foreach ($service['volumes'] ?? [] as $mount) {
            if (true === ($mount['read_only'] ?? false) || 'tmpfs' === $mount['type']) {
                continue;
            }
            $source = $mount['source'] ?? '';
            $volume = $merged['volumes'][$source]['name'] ?? $source;
            if ('volume' !== $mount['type'] || !str_starts_with($volume, $project.'_')) {
                $found[] = "$name: may write $volume, which is not the rehearsal's";
            }
        }
    }
    if (!in_array('archive_mode=off', $merged['services']['postgres']['command'] ?? [], true)) {
        $found[] = 'postgres: archives what it writes';
    }

    return $found;
}

function latestBackup(string $info): string
{
    /** @var list<array{backup?: list<array{label: string, info: array{size: int}}>}> $stanzas */
    $stanzas = json_decode($info, true, 64, \JSON_THROW_ON_ERROR);
    $backups = $stanzas[0]['backup'] ?? [];
    if ([] === $backups) {
        return '';
    }
    $latest = $backups[array_key_last($backups)];

    return $latest['label'].' '.$latest['info']['size'];
}

/** What stopped it, or nothing once the session answered for the address. */
function signIn(string $email, string $password): string
{
    $token = bin2hex(random_bytes(16));
    $ask = static function (string $method, string $path, string $body, string $cookie) use ($token): array {
        $answer = @file_get_contents('http://127.0.0.1/api/auth/'.$path, false, stream_context_create(['http' => [
            'method' => $method, 'ignore_errors' => true, 'timeout' => 30, 'content' => $body,
            'header' => "Host: localhost\r\nOrigin: https://localhost\r\nX-Forwarded-Proto: https\r\ncsrf-token: $token\r\nContent-Type: application/json\r\n"
                .('' === $cookie ? '' : "Cookie: $cookie\r\n"),
        ]]));

        return [http_get_last_response_headers() ?? [], false === $answer ? '' : $answer];
    };
    [$headers] = $ask('POST', 'login', json_encode(['email' => $email, 'password' => $password], \JSON_THROW_ON_ERROR), '');
    if (!str_contains($headers[0] ?? '', ' 200')) {
        return 'signing in answered '.($headers[0] ?? 'nothing');
    }
    $cookies = [];
    foreach ($headers as $header) {
        if (1 === preg_match('/^Set-Cookie: ([^;]+)/i', $header, $found)) {
            $cookies[] = $found[1];
        }
    }
    [$headers, $me] = $ask('GET', 'me', '', implode('; ', $cookies));

    return str_contains($me, '"'.$email.'"') ? '' : 'the session just opened answered '.($headers[0] ?? 'nothing');
}

$input = (string) stream_get_contents(\STDIN);
$said = match ($argv[1] ?? '') {
    'guard' => implode("\n", openings($input)),
    'backups' => latestBackup($input),
    'sign-in' => signIn($argv[2] ?? '', rtrim($input, "\n")),
    default => throw new RuntimeException('guard, backups or sign-in'),
};
if ('' !== $said) {
    echo $said, "\n";
}
