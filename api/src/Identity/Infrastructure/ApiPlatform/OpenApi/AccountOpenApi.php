<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Infrastructure\ApiPlatform\OpenApi;

use ApiPlatform\OpenApi\Factory\OpenApiFactoryInterface;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\PathItem;
use ApiPlatform\OpenApi\Model\Response;
use ApiPlatform\OpenApi\OpenApi;
use App\Identity\Application\Account\AccountNameRefused;
use App\Identity\Application\Account\Email\EmailChangeRefused;
use App\Identity\Application\Account\RenameAccount;
use App\Identity\Application\Password\NewPasswordPolicy;
use App\Identity\Application\Password\NewPasswordRefused;
use App\Shared\Infrastructure\ApiPlatform\OpenApi\Described;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;

/**
 * Documents what a person does with their own account outside signing in, plain controllers API Platform does not
 * describe: their password (ChangePasswordController, PasswordResetController, PasswordRuleController), their connected
 * devices (SessionsController), their name (AccountNameController) and deleting it (AccountDeletionController). Signing in is OpenApiExtras'.
 */
#[AsDecorator('api_platform.openapi.factory')]
final readonly class AccountOpenApi implements OpenApiFactoryInterface
{
    public function __construct(private OpenApiFactoryInterface $decorated)
    {
    }

    public function __invoke(array $context = []): OpenApi
    {
        $openApi = ($this->decorated)($context);
        $schemas = $openApi->getComponents()->getSchemas() ?? new \ArrayObject();
        $schemas['ConnectedDevice'] = new \ArrayObject([
            'type' => 'object',
            'required' => ['id', 'device', 'address', 'createdAt', 'lastSeenAt', 'current'],
            'properties' => [
                'id' => ['type' => 'string', 'format' => 'uuid'],
                'device' => ['type' => 'string', 'description' => 'The browser\'s User-Agent, as it sent it.'],
                'address' => ['type' => 'string'],
                'createdAt' => ['type' => 'string', 'format' => 'date-time'],
                'lastSeenAt' => ['type' => 'string', 'format' => 'date-time'],
                'current' => ['type' => 'boolean', 'description' => 'The browser asking.'],
            ],
        ]);
        $schemas['PasswordRule'] = new \ArrayObject([
            'type' => 'object',
            'required' => ['minLength', 'maxLength'],
            'properties' => ['minLength' => ['type' => 'integer'], 'maxLength' => ['type' => 'integer']],
        ]);

        $paths = $openApi->getPaths();
        $refused = static fn (string $description): Response => Described::json($description, Described::ref('AuthError'));
        $spent = static fn (): Response => new Response('Too many attempts (too_many_attempts)', $refused('')->getContent(), new \ArrayObject(['Retry-After' => ['description' => 'Seconds until the budget may be spent again', 'schema' => ['type' => 'integer', 'minimum' => 1]]]));
        $newPassword = ['type' => 'string', 'maxLength' => NewPasswordPolicy::MAX_LENGTH, 'description' => 'As long as GET /api/auth/password/rule says'];
        $reasons = implode(', ', [NewPasswordRefused::TOO_SHORT.' with min', NewPasswordRefused::TOO_LONG, NewPasswordRefused::UNCHANGED, NewPasswordRefused::BREACHED]);

        $paths->addPath('/api/auth/password', new PathItem(put: new Operation(
            operationId: 'changePassword',
            tags: ['Auth'],
            responses: [
                '204' => new Response('Changed; every session of the account is over, this one included'),
                '401' => $refused('Not signed in'),
                '403' => $refused('CSRF check failed'),
                '422' => Described::violation(\sprintf('A violation on currentPassword (%s) or on newPassword (%s)', NewPasswordRefused::CURRENT_PASSWORD, $reasons)),
                '429' => $spent(),
            ],
            summary: 'Change one\'s own password',
            requestBody: Described::body('The password in force and the new one', ['type' => 'object', 'required' => ['currentPassword', 'newPassword'], 'properties' => ['currentPassword' => ['type' => 'string'], 'newPassword' => $newPassword]]),
        )));
        $paths->addPath('/api/auth/password/forgot', new PathItem(post: new Operation(
            operationId: 'askPasswordReset',
            tags: ['Auth'],
            responses: [
                '204' => new Response('Asked: the answer is the same whatever the address'),
                '403' => $refused('CSRF check failed'),
                '422' => Described::violation('A violation on email (invalid_email)'),
                '429' => $spent(),
            ],
            summary: 'Ask for a link to choose a new password',
            requestBody: Described::body('The address, and the language to write in', ['type' => 'object', 'required' => ['email'], 'properties' => ['email' => ['type' => 'string', 'format' => 'email'], 'locale' => ['type' => ['string', 'null']]]]),
        )));
        $paths->addPath('/api/auth/password/reset', new PathItem(post: new Operation(
            operationId: 'resetPassword',
            tags: ['Auth'],
            responses: [
                '204' => new Response('Changed; every session of the account is over'),
                '403' => $refused('CSRF check failed'),
                '422' => Described::json(\sprintf('The link serves no more, {error: link_not_usable}; or a violation on newPassword (%s)', $reasons), ['oneOf' => [Described::ref('AuthError'), Described::ref('ConstraintViolation')]]),
                '429' => $spent(),
            ],
            summary: 'Choose a new password from the link mailed',
            requestBody: Described::body('The link\'s token and the new password', ['type' => 'object', 'required' => ['token', 'newPassword'], 'properties' => ['token' => ['type' => 'string'], 'newPassword' => $newPassword]]),
        )));
        $paths->addPath('/api/auth/password/rule', new PathItem(get: new Operation(
            operationId: 'passwordRule',
            tags: ['Auth'],
            responses: ['200' => Described::json('In characters', Described::ref('PasswordRule'))],
            summary: 'How long a new password must be, public',
        )));

        $paths->addPath('/api/auth/sessions', new PathItem(
            get: new Operation(
                operationId: 'connectedDevices',
                tags: ['Auth'],
                responses: ['200' => Described::json('The browsers the account is signed in on', Described::listOf('ConnectedDevice')), '401' => $refused('Not signed in')],
                summary: 'One\'s own « Appareils connectés »',
            ),
            delete: new Operation(
                operationId: 'endOtherSessions',
                tags: ['Auth'],
                responses: [
                    '200' => Described::json('Signed out everywhere but here', ['type' => 'object', 'required' => ['ended'], 'properties' => ['ended' => ['type' => 'integer', 'description' => 'How many.']]]),
                    '401' => $refused('Not signed in'),
                    '403' => $refused('CSRF check failed'),
                ],
                summary: 'Sign out on every other one of them',
            ),
        ));
        $paths->addPath('/api/auth/sessions/{id}', new PathItem(delete: new Operation(
            operationId: 'endSession',
            tags: ['Auth'],
            responses: [
                '204' => new Response('Signed out there'),
                '401' => $refused('Not signed in'),
                '403' => $refused('CSRF check failed'),
                '404' => $refused('None of the account\'s others (session_not_found): ended already'),
            ],
            summary: 'Sign out on one of the others',
            parameters: [Described::identifier('id', 'The device')],
        )));
        $paths->addPath('/api/auth/account/name', new PathItem(put: new Operation(
            operationId: 'renameAccount',
            tags: ['Auth'],
            responses: [
                '204' => new Response('Written, or already so'),
                '401' => $refused('Not signed in'),
                '403' => $refused('CSRF check failed'),
                '422' => Described::violation(\sprintf('A violation on displayName (%s, or %s with max)', AccountNameRefused::MISSING, AccountNameRefused::TOO_LONG)),
            ],
            summary: 'Write one\'s own name again',
            requestBody: Described::body('The name the account goes by', ['type' => 'object', 'required' => ['displayName'], 'properties' => ['displayName' => ['type' => 'string', 'maxLength' => RenameAccount::MAX_LENGTH]]]),
        )));
        $pending = ['type' => 'object', 'required' => ['email', 'expiresAt'], 'properties' => ['email' => ['type' => 'string'], 'expiresAt' => ['type' => 'string', 'format' => 'date-time']]];
        $waiting = static fn (array $shape): array => ['type' => 'object', 'required' => ['pending'], 'properties' => ['pending' => $shape]];
        $paths->addPath('/api/auth/account/email-change', new PathItem(
            get: new Operation(
                operationId: 'pendingEmailChange',
                tags: ['Auth'],
                responses: [
                    '200' => Described::json('The change waiting for its code, null when none is', $waiting(['oneOf' => [$pending, ['type' => 'null']]])),
                    '401' => $refused('Not signed in'),
                ],
                summary: 'The sign-in address one asked for',
            ),
            post: new Operation(
                operationId: 'askEmailChange',
                tags: ['Auth'],
                responses: [
                    '200' => Described::json('A code leaves for that address; the same answer when it already has an account', $waiting($pending)),
                    '401' => $refused('Not signed in'),
                    '403' => $refused('CSRF check failed, or no fresh proof of who is at the screen (step_up_required)'),
                    '422' => Described::violation(\sprintf('A violation on email (%s, or %s)', EmailChangeRefused::MALFORMED, EmailChangeRefused::UNCHANGED)),
                    '429' => $refused('Too many asked for lately; Retry-After says how long'),
                ],
                summary: 'Ask to sign in with another address',
                requestBody: Described::body('The address wanted', ['type' => 'object', 'required' => ['email'], 'properties' => ['email' => ['type' => 'string', 'maxLength' => 254]]]),
            ),
            delete: new Operation(
                operationId: 'takeBackEmailChange',
                tags: ['Auth'],
                responses: [
                    '204' => new Response('Nothing waits any more, whether anything did'),
                    '401' => $refused('Not signed in'),
                    '403' => $refused('CSRF check failed'),
                ],
                summary: 'Take back the change of address asked for',
            ),
        ));
        $paths->addPath('/api/auth/account/email-change/confirm', new PathItem(post: new Operation(
            operationId: 'confirmEmailChange',
            tags: ['Auth'],
            responses: [
                '204' => new Response('The account signs in with the new address; its other sessions are over'),
                '401' => $refused('Not signed in'),
                '403' => $refused('CSRF check failed'),
                '409' => $refused('No change waits any more (email_change_over), or another account took the address (email_taken)'),
                '422' => $refused('Not the code mailed (invalid_code)'),
            ],
            summary: 'Confirm the new address with the code mailed to it',
            requestBody: Described::body('The code', ['type' => 'object', 'required' => ['code'], 'properties' => ['code' => ['type' => 'string']]]),
        )));
        $paths->addPath('/api/auth/account', new PathItem(delete: new Operation(
            operationId: 'deleteAccount',
            tags: ['Auth'],
            responses: [
                '200' => Described::json('Closed, and signed out everywhere; signing in before finalAt takes it back', ['type' => 'object', 'required' => ['finalAt'], 'properties' => ['finalAt' => ['type' => 'string', 'format' => 'date-time']]]),
                '401' => $refused('Not signed in'),
                '403' => $refused('CSRF check failed, or no fresh proof of who is at the screen (step_up_required)'),
                '409' => Described::json('Why the account stays: an operator\'s (platform_operator), or the only owner of a company (sole_owner)', ['allOf' => [
                    Described::ref('AuthError'),
                    ['type' => 'object', 'properties' => ['companies' => ['type' => 'array', 'description' => 'Those it alone owns: with sole_owner.', 'items' => ['type' => 'object', 'required' => ['id', 'name'], 'properties' => ['id' => ['type' => 'string', 'format' => 'uuid'], 'name' => ['type' => 'string']]]]]],
                ]]),
            ],
            summary: 'Delete one\'s own account',
        )));

        return $openApi->withComponents($openApi->getComponents()->withSchemas($schemas));
    }
}
