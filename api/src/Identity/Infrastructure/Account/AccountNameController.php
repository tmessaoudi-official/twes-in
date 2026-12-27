<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Infrastructure\Account;

use App\Identity\Application\Account\AccountNameRefused;
use App\Identity\Application\Account\RenameAccount;
use App\Identity\Infrastructure\Security\SecurityUser;
use App\Shared\Infrastructure\ApiPlatform\Output\DomainRule;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** `PUT /api/auth/account/name` with `{displayName}`: 204, or what is wrong with the name, said on its field. */
final readonly class AccountNameController
{
    public function __construct(private Security $security, private RenameAccount $rename)
    {
    }

    #[Route('/api/auth/account/name', name: 'api_auth_account_name', defaults: ['_api_respond' => true], methods: ['PUT'])]
    public function __invoke(Request $request): Response
    {
        $account = $this->security->getUser();
        if (!$account instanceof SecurityUser) {
            throw new \LogicException('The account endpoint runs behind the firewall.');
        }
        $body = json_decode($request->getContent(), true);
        $typed = \is_array($body) ? $body['displayName'] ?? null : null;

        try {
            $this->rename->handle($account->getId(), \is_string($typed) ? $typed : '');
        } catch (AccountNameRefused $refused) {
            throw DomainRule::refused('displayName', $refused->getMessage(), $refused->reason, AccountNameRefused::TOO_LONG === $refused->reason ? ['max' => RenameAccount::MAX_LENGTH] : [], $refused);
        }

        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
