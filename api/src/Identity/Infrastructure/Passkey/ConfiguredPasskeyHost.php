<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Infrastructure\Passkey;

use App\Identity\Application\Mfa\Passkey\PasskeyHost;
use App\Identity\Application\Mfa\Passkey\PasskeyPlace;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The names are configuration: the installation's own (APP_WEBAUTHN_RP_ID), which its subdomains share, and the host of
 * every other allowed origin (APP_WEBAUTHN_ORIGINS), an IP address aside, which WebAuthn binds nothing to. The request
 * only says which of them it came to: by its Origin, compared whole, else by its Host, since a browser sends no Origin
 * with a read. A name nobody configured is never answered, so a forged header chooses among these at most, and the
 * browser refuses one its page is not on.
 */
final readonly class ConfiguredPasskeyHost implements PasskeyHost
{
    /** @var array<string, non-empty-list<string>> name => its origins, the installation's own first */
    private array $names;

    /** @param list<string> $origins */
    public function __construct(
        private RequestStack $requests,
        #[Autowire(param: 'app.webauthn.rp_id')]
        private string $configured,
        #[Autowire(param: 'app.webauthn.origins')]
        array $origins,
    ) {
        $own = [];
        $others = [];
        foreach ($origins as $origin) {
            $host = parse_url($origin, \PHP_URL_HOST);
            if (!\is_string($host) || false !== filter_var(trim($host, '[]'), \FILTER_VALIDATE_IP)) {
                continue;
            }
            if ($host === $configured || str_ends_with($host, '.'.$configured)) {
                $own[] = $origin;
            } else {
                $others[$host][] = $origin;
            }
        }
        $this->names = [$configured => [] === $own ? ['https://'.$configured] : $own, ...$others];
    }

    public function current(): string
    {
        $request = $this->requests->getMainRequest();

        return null === $request ? $this->configured : $this->nameAt($request) ?? $this->configured;
    }

    public function places(): array
    {
        $places = [];
        foreach ($this->names as $name => $origins) {
            $places[] = new PasskeyPlace($name, $origins[0]);
        }

        return $places;
    }

    public function madeHere(?string $host): bool
    {
        return ($host ?? $this->configured) === $this->current();
    }

    public function addressOf(?string $host): ?string
    {
        return $this->names[$host ?? $this->configured][0] ?? null;
    }

    public function originsOf(string $host): array
    {
        return $this->names[$host] ?? [];
    }

    private function nameAt(Request $request): ?string
    {
        $origin = $request->headers->get('Origin');
        $byOrigin = array_find_key($this->names, static fn (array $origins): bool => \in_array($origin, $origins, true));

        return $byOrigin ?? array_find_key($this->names, static fn (array $origins): bool => array_any(
            $origins,
            static fn (string $one): bool => parse_url($one, \PHP_URL_HOST) === $request->getHost(),
        ));
    }
}
