<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Inbox\Infrastructure\ApiPlatform\OpenApi;

use ApiPlatform\OpenApi\Factory\OpenApiFactoryInterface;
use ApiPlatform\OpenApi\Model\MediaType;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Parameter;
use ApiPlatform\OpenApi\Model\PathItem;
use ApiPlatform\OpenApi\Model\RequestBody;
use ApiPlatform\OpenApi\Model\Response;
use ApiPlatform\OpenApi\OpenApi;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;

/**
 * NotificationsController's endpoints are plain controllers, unknown to API Platform; the SPA's types come from
 * this document, so they are added here with every always-present property required.
 */
#[AsDecorator('api_platform.openapi.factory')]
final readonly class InboxOpenApi implements OpenApiFactoryInterface
{
    public function __construct(private OpenApiFactoryInterface $decorated)
    {
    }

    public function __invoke(array $context = []): OpenApi
    {
        $openApi = ($this->decorated)($context);
        $schemas = $openApi->getComponents()->getSchemas() ?? new \ArrayObject();

        $schemas['NotificationItem'] = new \ArrayObject([
            'type' => 'object',
            'required' => ['id', 'type', 'payload', 'companyId', 'createdAt', 'readAt'],
            'properties' => [
                'id' => ['type' => 'string', 'format' => 'uuid'],
                'type' => ['type' => 'string', 'description' => 'A dotted code such as "invitation.accepted"; the SPA translates it.'],
                'payload' => ['type' => 'object', 'additionalProperties' => ['anyOf' => [['type' => 'string'], ['type' => 'number'], ['type' => 'boolean'], ['type' => 'null']]]],
                'companyId' => ['anyOf' => [['type' => 'string', 'format' => 'uuid'], ['type' => 'null']], 'description' => 'Set when the notification was published to a company.'],
                'createdAt' => ['type' => 'string', 'format' => 'date-time'],
                'readAt' => ['anyOf' => [['type' => 'string', 'format' => 'date-time'], ['type' => 'null']]],
            ],
        ]);
        $schemas['NotificationPage'] = new \ArrayObject([
            'type' => 'object',
            'required' => ['items', 'unread'],
            'properties' => [
                'items' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/NotificationItem'], 'description' => 'Newest first.'],
                'unread' => ['type' => 'integer', 'description' => 'Every unread notification, not only those on this page.'],
            ],
        ]);
        $schemas['UnreadByCompany'] = new \ArrayObject([
            'type' => 'object',
            'required' => ['counts'],
            'properties' => [
                'counts' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer'], 'description' => 'Company id => unread notifications about it; a company with none is absent.'],
            ],
        ]);
        $schemas['RealtimeToken'] = new \ArrayObject([
            'type' => 'object',
            'required' => ['token', 'expiresAt'],
            'properties' => [
                'token' => ['type' => 'string', 'description' => 'A Centrifugo connection token; its channels follow the session.'],
                'expiresAt' => ['type' => 'string', 'format' => 'date-time'],
            ],
        ]);

        $schemas['NotificationPreference'] = new \ArrayObject([
            'type' => 'object',
            'required' => ['companyId', 'companyName', 'type', 'bell', 'email', 'mailed', 'mailedApart'],
            'properties' => [
                'companyId' => ['anyOf' => [['type' => 'string', 'format' => 'uuid'], ['type' => 'null']], 'description' => 'The company it is told in; null for what is about the account.'],
                'companyName' => ['anyOf' => [['type' => 'string'], ['type' => 'null']]],
                'type' => ['type' => 'string', 'description' => 'A dotted code such as "stock.low".'],
                'bell' => ['type' => 'boolean', 'description' => 'Whether the bell counts it; muted, it is still listed.'],
                'email' => ['type' => 'boolean', 'description' => 'Whether it is also sent by e-mail.'],
                'mailed' => ['type' => 'boolean', 'description' => 'False for a kind the notification centre does not mail, whose e-mail switch changes nothing.'],
                'mailedApart' => ['anyOf' => [['type' => 'string', 'enum' => ['own_mail', 'alert_address', 'none']], ['type' => 'null']], 'description' => 'For a kind not mailed here, how it reaches its reader instead: a mail of its own, the installation\'s alert address, or no mail at all; null for a kind mailed here.'],
            ],
        ]);
        $schemas['NotificationPreferences'] = new \ArrayObject([
            'type' => 'object',
            'required' => ['preferences'],
            'properties' => [
                'preferences' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/NotificationPreference'], 'description' => 'Company by company in the switcher\'s order, then what is about the account.'],
            ],
        ]);
        $schemas['NotificationPreferenceChange'] = new \ArrayObject([
            'type' => 'object',
            'required' => ['companyId', 'type', 'bell', 'email'],
            'properties' => [
                'companyId' => ['anyOf' => [['type' => 'string', 'format' => 'uuid'], ['type' => 'null']]],
                'type' => ['type' => 'string'],
                'bell' => ['type' => 'boolean'],
                'email' => ['type' => 'boolean'],
            ],
        ]);

        $schemas['NotificationMailStop'] = new \ArrayObject([
            'type' => 'object',
            'required' => ['token'],
            'properties' => [
                'token' => ['type' => 'string', 'description' => 'The token a notification mail\'s stop link carries.'],
            ],
        ]);

        $json = static fn (string $schema, string $description): Response => new Response($description, new \ArrayObject(['application/json' => new MediaType(new \ArrayObject(['$ref' => '#/components/schemas/'.$schema]))]));
        $signedOut = new Response('Not signed in');
        $csrf = new Response('CSRF check failed');

        $paths = $openApi->getPaths();
        $paths->addPath('/api/me/notifications', new PathItem(get: new Operation(
            operationId: 'listNotifications',
            tags: ['Notifications'],
            responses: ['200' => $json('NotificationPage', 'The newest notifications and the unread count'), '401' => $signedOut],
            summary: 'The signed-in user\'s notification centre',
        )));
        $paths->addPath('/api/me/notifications/unread-by-company', new PathItem(get: new Operation(
            operationId: 'unreadNotificationsByCompany',
            tags: ['Notifications'],
            responses: ['200' => $json('UnreadByCompany', 'The unread count of each company'), '401' => $signedOut],
            summary: 'The unread notifications of each of the user\'s companies',
        )));
        $paths->addPath('/api/me/notifications/read-all', new PathItem(post: new Operation(
            operationId: 'markAllNotificationsRead',
            tags: ['Notifications'],
            responses: ['204' => new Response('Every notification is read'), '401' => $signedOut, '403' => $csrf],
            summary: 'Mark every notification read',
        )));
        $paths->addPath('/api/me/notifications/{id}/read', new PathItem(post: new Operation(
            operationId: 'markNotificationRead',
            tags: ['Notifications'],
            responses: ['204' => new Response('Read'), '401' => $signedOut, '403' => $csrf, '404' => new Response('No such notification for this user')],
            summary: 'Mark one notification read',
            parameters: [new Parameter('id', 'path', 'The notification', true, schema: ['type' => 'string', 'format' => 'uuid'])],
        )));
        $paths->addPath('/api/me/realtime-token', new PathItem(get: new Operation(
            operationId: 'realtimeToken',
            tags: ['Notifications'],
            responses: ['200' => $json('RealtimeToken', 'A connection token for /connection/websocket'), '401' => $signedOut],
            summary: 'A token for the realtime connection',
        )));

        $paths->addPath('/api/me/notification-preferences', new PathItem(
            get: new Operation(
                operationId: 'listNotificationPreferences',
                tags: ['Notifications'],
                responses: ['200' => $json('NotificationPreferences', 'Every kind told to the user, with how'), '401' => $signedOut],
                summary: 'How the signed-in user is told each kind, in each company',
            ),
            put: new Operation(
                operationId: 'changeNotificationPreference',
                tags: ['Notifications'],
                responses: ['204' => new Response('Kept'), '401' => $signedOut, '403' => $csrf, '404' => new Response('No such kind is told to the user there'), '422' => new Response('Not a choice')],
                summary: 'Choose how one kind is told in one company',
                requestBody: new RequestBody('The choice', new \ArrayObject(['application/json' => new MediaType(new \ArrayObject(['$ref' => '#/components/schemas/NotificationPreferenceChange']))]), true),
            ),
        ));

        $paths->addPath('/api/notification-preferences/stop', new PathItem(post: new Operation(
            operationId: 'stopNotificationMail',
            tags: ['Notifications'],
            responses: ['204' => new Response('That kind is no longer mailed'), '403' => $csrf, '404' => new Response('The link was not signed here, or the kind is no longer told there'), '429' => new Response('Too many attempts')],
            summary: 'Turn off one kind\'s mail from its stop link, with no session',
            requestBody: new RequestBody('The link\'s token', new \ArrayObject(['application/json' => new MediaType(new \ArrayObject(['$ref' => '#/components/schemas/NotificationMailStop']))]), true),
        )));

        return $openApi->withComponents($openApi->getComponents()->withSchemas($schemas));
    }
}
