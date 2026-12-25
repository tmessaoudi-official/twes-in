<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Application\Mfa\Passkey;

/**
 * The names passkeys are bound to (WebAuthn's relying party id), one for each address the installation answers at: its
 * own, and beside it the Tailscale or public one where it has them. A passkey works only on the name it was made on, so
 * each address makes and asks for its own, and each passkey keeps its name.
 */
interface PasskeyHost
{
    /** The name passkeys are made and asked for on, at the address the request came to; the installation's own outside one. */
    public function current(): string;

    /** @return non-empty-list<PasskeyPlace> every address passkeys work at, the installation's own first */
    public function places(): array;

    /** Whether a passkey made on this name works at the address the request came to; null is one made before the name was kept, on the installation's own. */
    public function madeHere(?string $host): bool;

    /** Where a passkey made on this name works; null when the installation answers at that name no longer. */
    public function addressOf(?string $host): ?string;

    /** @return list<string> the origins a ceremony bound to this name may come from, none for a name that is not one of these */
    public function originsOf(string $host): array;
}
