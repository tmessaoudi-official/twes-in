<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http;

use App\Shared\Domain\Service\TypedText;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Where a phone opens this installation, when that is not where the computer is: a page on http://localhost shows a link
 * no phone can follow, so the installation names its HTTPS address on the local network (PAIRING_ORIGIN) and, with
 * Tailscale on, the one its own devices reach from anywhere (PAIRING_TAILNET_ORIGIN). Only an origin counts; anything
 * else is ignored, and the page then builds the link on its own address.
 */
final readonly class PhoneAddresses
{
    private const string ORIGIN = '#^https?://[A-Za-z0-9.\-\[\]:]+$#D';

    public function __construct(
        #[Autowire(env: 'PAIRING_ORIGIN')]
        private string $network,
        #[Autowire(env: 'PAIRING_TAILNET_ORIGIN')]
        private string $tailnet,
    ) {
    }

    /** On the local network, where a phone needs nothing installed. */
    public function onTheNetwork(): ?string
    {
        return self::origin($this->network);
    }

    /** Over Tailscale, which the phone must be signed in to. */
    public function overTailscale(): ?string
    {
        return self::origin($this->tailnet);
    }

    /** The one to print where only one fits, a shelf label's: the network's, which any phone in the shop opens. */
    public function printed(): ?string
    {
        return $this->onTheNetwork() ?? $this->overTailscale();
    }

    private static function origin(string $configured): ?string
    {
        $origin = rtrim(TypedText::trimmed($configured), '/');

        return 1 === preg_match(self::ORIGIN, $origin) ? $origin : null;
    }
}
