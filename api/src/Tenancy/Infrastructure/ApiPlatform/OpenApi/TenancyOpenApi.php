<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Infrastructure\ApiPlatform\OpenApi;

use ApiPlatform\OpenApi\Factory\OpenApiFactoryInterface;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\PathItem;
use ApiPlatform\OpenApi\Model\Response;
use ApiPlatform\OpenApi\OpenApi;
use App\Shared\Infrastructure\ApiPlatform\OpenApi\Described;
use App\Tenancy\Domain\Model\SupportGrant;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;

/**
 * Documents the company's plain controllers, which API Platform does not describe: a member's devices
 * (MemberSessionsController), support's access (SupportAccessController), closing the company down and taking it back
 * (CompanyClosingController) and leaving it (LeaveWorkingCompanyController).
 */
#[AsDecorator('api_platform.openapi.factory')]
final readonly class TenancyOpenApi implements OpenApiFactoryInterface
{
    public function __construct(private OpenApiFactoryInterface $decorated)
    {
    }

    public function __invoke(array $context = []): OpenApi
    {
        $openApi = ($this->decorated)($context);
        $schemas = $openApi->getComponents()->getSchemas() ?? new \ArrayObject();
        $operator = ['type' => 'object', 'required' => ['id', 'name'], 'properties' => ['id' => ['type' => 'string', 'format' => 'uuid'], 'name' => ['type' => 'string']]];

        $schemas['MemberDevice'] = new \ArrayObject([
            'type' => 'object',
            'required' => ['id', 'device', 'address', 'createdAt', 'lastSeenAt'],
            'properties' => [
                'id' => ['type' => 'string', 'format' => 'uuid'],
                'device' => ['type' => 'string', 'description' => 'The browser\'s User-Agent, as it sent it.'],
                'address' => ['type' => 'string'],
                'createdAt' => ['type' => 'string', 'format' => 'date-time'],
                'lastSeenAt' => ['type' => 'string', 'format' => 'date-time'],
            ],
        ]);
        $schemas['SupportAccess'] = new \ArrayObject([
            'type' => 'object',
            'required' => ['startsAt', 'endsAt', 'reason', 'operator', 'operatorGone', 'operators', 'hours', 'defaultHours', 'reasonMax'],
            'properties' => [
                'startsAt' => ['type' => ['string', 'null'], 'format' => 'date-time', 'description' => 'Null while support may not read the company.'],
                'endsAt' => ['type' => ['string', 'null'], 'format' => 'date-time'],
                'reason' => ['type' => ['string', 'null'], 'description' => 'What the owner said is wrong.'],
                'operator' => ['description' => 'The one operator it is open to; null while open to every one, or closed.', 'oneOf' => [$operator, ['type' => 'null']]],
                'operatorGone' => ['type' => 'boolean', 'description' => 'It named an operator whose account was deleted since: it is open to no one.'],
                'operators' => ['type' => 'array', 'items' => $operator, 'description' => 'The operators the owner may name.'],
                'hours' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'The lengths offered.'],
                'defaultHours' => ['type' => 'integer', 'description' => 'The length checked first.'],
                'reasonMax' => ['type' => 'integer', 'description' => 'The longest reason kept, in characters.'],
            ],
        ]);
        $schemas['CompanyClosedDown'] = new \ArrayObject([
            'type' => 'object',
            'required' => ['retainUntil', 'reopenUntil'],
            'properties' => [
                'retainUntil' => ['type' => 'string', 'format' => 'date', 'description' => 'The last day the law keeps its records.'],
                'reopenUntil' => ['type' => 'string', 'format' => 'date-time', 'description' => 'Until when its owner may take it back.'],
            ],
        ]);

        $paths = $openApi->getPaths();
        $company = Described::company();
        $member = Described::identifier('userId', 'The member');
        $noMember = Described::refused('No such company, or no permission on its members, with no code; `member_not_found` for an account that is no member of it', ['member_not_found']);
        $devicesKept = Described::refused('Only the company\'s owner, never on their own devices, which are under their account, and once who is at the screen was proved in the last few minutes', ['owner_only', 'own_sessions', 'step_up_required']);
        $paths->addPath('/api/companies/{companyId}/members/{userId}/sessions', new PathItem(
            get: new Operation(
                operationId: 'memberDevices',
                tags: ['Member'],
                responses: [
                    '200' => Described::json('The browsers the member is signed in on that entered this company', Described::listOf('MemberDevice')),
                    '401' => Described::notSignedIn(),
                    '403' => Described::refused('Only the company\'s owner, never on their own devices, which are under their account', ['owner_only', 'own_sessions']),
                    '404' => $noMember,
                ],
                summary: 'A member\'s « Appareils connectés »',
                parameters: [$company, $member],
            ),
            delete: new Operation(
                operationId: 'endMemberSessions',
                tags: ['Member'],
                responses: [
                    '200' => Described::json('Signed out on each of them', ['type' => 'object', 'required' => ['ended'], 'properties' => ['ended' => ['type' => 'integer', 'description' => 'How many.']]]),
                    '401' => Described::notSignedIn(),
                    '403' => $devicesKept,
                    '404' => $noMember,
                ],
                summary: 'Sign a member out on every one of them',
                parameters: [$company, $member],
            ),
        ));
        $paths->addPath('/api/companies/{companyId}/members/{userId}/sessions/{sessionId}', new PathItem(delete: new Operation(
            operationId: 'endMemberSession',
            tags: ['Member'],
            responses: [
                '204' => new Response('Signed out there'),
                '401' => Described::notSignedIn(),
                '403' => $devicesKept,
                '404' => Described::refused('No such company, or no permission on its members, with no code; `member_not_found` for an account that is no member of it; `session_not_found` once ended', ['member_not_found', 'session_not_found']),
            ],
            summary: 'Sign a member out on one of them',
            parameters: [$company, $member, Described::identifier('sessionId', 'The device')],
        )));

        $stranger = new Response('No such company, or no company.settings');
        $ownerOnly = Described::refused('Only the company\'s owner', ['owner_only']);
        $paths->addPath('/api/companies/{companyId}/support-access', new PathItem(
            get: new Operation(
                operationId: 'supportAccess',
                tags: ['Company'],
                responses: ['200' => Described::json('Where it stands, and what may be granted', Described::ref('SupportAccess')), '401' => Described::notSignedIn(), '403' => $ownerOnly, '404' => $stranger],
                summary: 'Whether support may read the company, and until when',
                parameters: [$company],
            ),
            post: new Operation(
                operationId: 'grantSupportAccess',
                tags: ['Company'],
                responses: [
                    '201' => Described::json('Open from now, any window still open replaced', Described::ref('SupportAccess')),
                    '400' => new Response('The body is not a JSON object'),
                    '401' => Described::notSignedIn(),
                    '403' => Described::refused('Only the company\'s owner, once who is at the screen was proved in the last few minutes', ['owner_only', 'step_up_required']),
                    '404' => $stranger,
                    '422' => Described::violation('A violation on hours (support_window), reason (support_reason, params max) or operator (support_operator)'),
                ],
                summary: 'Open the company to support, to read it, for a time',
                parameters: [$company],
                requestBody: Described::body('How long, why and to whom', ['type' => 'object', 'required' => ['hours'], 'properties' => [
                    'hours' => ['type' => 'integer', 'description' => 'One of the lengths offered.'],
                    'reason' => ['type' => ['string', 'null'], 'maxLength' => SupportGrant::REASON_MAX, 'description' => 'What is wrong, for the operator to read.'],
                    'operator' => ['type' => ['string', 'null'], 'format' => 'uuid', 'description' => 'One of the operators offered; every one of them when none is named.'],
                ]]),
            ),
            delete: new Operation(
                operationId: 'endSupportAccess',
                tags: ['Company'],
                responses: ['204' => new Response('Support may not read the company'), '401' => Described::notSignedIn(), '403' => $ownerOnly, '404' => $stranger],
                summary: 'Close the company to support before the time is over',
                parameters: [$company],
            ),
        ));

        $paths->addPath('/api/companies/{companyId}/close-down', new PathItem(post: new Operation(
            operationId: 'closeDownCompany',
            tags: ['Company'],
            responses: [
                '200' => Described::json('Closed down: its members read it, and nobody writes in it', Described::ref('CompanyClosedDown')),
                '401' => Described::notSignedIn(),
                '403' => Described::refused('Only the company\'s owner, whatever its subscription, once who is at the screen was proved in the last few minutes; a company closed down already answers as anywhere in it', ['owner_only', 'step_up_required']),
                '404' => $stranger,
            ],
            summary: '« Fermer l\'entreprise »',
            parameters: [$company],
        )));
        $paths->addPath('/api/companies/{companyId}/reopen', new PathItem(post: new Operation(
            operationId: 'reopenCompany',
            tags: ['Company'],
            responses: [
                '204' => new Response('Open again, as it was'),
                '401' => Described::notSignedIn(),
                '403' => Described::refused('Only the company\'s owner, once who is at the screen was proved in the last few minutes', ['owner_only', 'step_up_required']),
                '404' => $stranger,
                '409' => Described::refused('Its time to be taken back is over, or it is not closed down', ['reopen_period_over', 'not_closed_down']),
            ],
            summary: 'Take back closing a company down',
            parameters: [$company],
        )));

        $working = $paths->getPath('/api/me/company') ?? new PathItem();
        $paths->addPath('/api/me/company', $working->withDelete(new Operation(
            operationId: 'leaveWorkingCompany',
            tags: ['Company'],
            responses: ['204' => new Response('The session works in no company'), '401' => Described::notSignedIn()],
            summary: 'Leave the company the session works in',
        )));

        return $openApi->withComponents($openApi->getComponents()->withSchemas($schemas));
    }
}
