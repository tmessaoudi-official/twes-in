<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Architecture;

use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * Which removals ask for a proof given again (« which actions ask step-up is code »), written as one rule: what
 * changes who has access (a member, a role, an invitation, an account's own factors or the account itself, another
 * person's sessions, the support's way in, the customer screen's hold), a merge, and every platform write ask; what the
 * bin brings back, a part of a record put back by adding it again, a value set back to its default and what ends only a
 * person's own sessions or devices do not. Every removal is listed with its kind, and what its handler asks is read from
 * its code: a removal added, or a check added or lost, reds here until the list says so.
 */
final class RemovalStepUpTest extends KernelTestCase
{
    /** The kinds that ask. */
    private const array ASKING = ['access', 'merge', 'platform'];

    /** The call that asks, made by the handler or by a method it calls (a processor's `RecentProof::demand` makes it). */
    private const string ASKS = '/->isRecent\(/';

    /** The removals sent with another method than DELETE. */
    private const array POSTED = ['api_record_removal_remove', 'api_record_removal_merge'];

    /**
     * Every removal, by route, with its kind and why.
     *
     * @var array<string, array{string, string}>
     */
    private const array REMOVALS = [
        '_api_/companies/{companyId}/customers/{customerId}/contacts/{contactId}_delete' => ['kept', 'a contact, final behind a dialog until it goes to the bin'],
        '_api_/companies/{companyId}/expenses/{expenseId}/attachments/{attachmentId}_delete' => ['part', 'a receipt’s file, put back through its own « Annuler »'],
        '_api_/companies/{companyId}/invitations/{invitationId}_delete' => ['access', 'an invitation withdrawn: who may join changes'],
        '_api_/companies/{companyId}/invoices/{invoiceId}/payments/{paymentId}_delete' => ['kept', 'a payment taken back, final behind a dialog'],
        '_api_/companies/{companyId}/members/{userId}_delete' => ['access', 'a member removed loses the company'],
        '_api_/companies/{companyId}/products/{productId}/home-locations/{establishmentId}_delete' => ['part', 'where a product is kept in a shop, set again by choosing a place'],
        '_api_/companies/{companyId}/products/{productId}/photos/{photoId}_delete' => ['part', 'a product’s photo, put back through its own « Annuler »'],
        '_api_/companies/{companyId}/products/{productId}/reorder-points/{establishmentId}_delete' => ['part', 'a reorder point, set again by typing it'],
        '_api_/companies/{companyId}/quotes/{quoteId}/attachments/{attachmentId}_delete' => ['part', 'a quote’s file, put back through its own « Annuler »'],
        '_api_/companies/{companyId}/roles/{roleId}_delete' => ['access', 'a role removed changes what its members may do'],
        '_api_/companies/{companyId}/settings/{key}_delete' => ['setting', 'a setting back to what the company starts from'],
        '_api_/companies/{companyId}/stock-drawings/{drawingId}_delete' => ['kept', 'a drawing of the stock map, final behind a dialog'],
        '_api_/companies/{companyId}/stock-floors/{floorId}_delete' => ['kept', 'a floor of the stock map, final behind a dialog'],
        '_api_/companies/{companyId}/stock-move-failures/{failureId}_delete' => ['part', 'a failed stock move put aside once read'],
        '_api_/companies/{companyId}/stock-movements/{movementId}/attachments/{attachmentId}_delete' => ['part', 'a loss’s photo, put back through its own « Annuler »'],
        '_api_/companies/{companyId}/stock-structures/{structureId}_delete' => ['kept', 'a structure of the stock map, final behind a dialog'],
        '_api_/platform/companies/{companyId}/subscription_delete' => ['platform', 'a platform write'],
        'api_auth_account_delete' => ['access', 'the account itself'],
        'api_auth_customer_screen_leave' => ['access', 'the tab held for the customer is given back to whoever proves who they are'],
        'api_auth_mfa_authenticator_remove' => ['access', 'a factor of the account: a taken session must not strip it'],
        'api_auth_mfa_passkeys_remove' => ['access', 'a factor of the account: a taken session must not strip it'],
        'api_auth_sessions_end' => ['own', 'one of the person’s own sessions, which they sign in again to'],
        'api_auth_sessions_end_others' => ['own', 'the person’s own other sessions, which they sign in again to'],
        'api_company_logo_remove' => ['part', 'the logo, put back through its own « Annuler »'],
        'api_company_text_reset' => ['setting', 'a wording back to the one the release ships'],
        'api_me_company_leave' => ['own', 'the session leaves the company it works in, the membership kept'],
        'api_member_sessions_end' => ['access', 'another person’s session ended'],
        'api_member_sessions_end_all' => ['access', 'another person’s sessions ended'],
        'api_platform_text_reset' => ['platform', 'a platform write'],
        'api_record_removal_merge' => ['merge', 'a merge moves what names a record onto another'],
        'api_record_removal_remove' => ['bin', 'the bin brings it back within the window'],
        'api_scan_pairing_end' => ['own', 'a phone lent to this tab, given back'],
        'api_support_access_end' => ['own', 'the support’s way in closed, which only narrows who sees the company'],
        'platform_company_owner_invitation_withdraw' => ['platform', 'a platform write'],
        'platform_setting_reset' => ['platform', 'a platform write'],
    ];

    public function testEveryRemovalAsksAsItsKindSays(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $resources = $container->get(ResourceMetadataCollectionFactoryInterface::class);
        $found = [];
        foreach ($container->get(RouterInterface::class)->getRouteCollection()->all() as $name => $route) {
            if (!str_starts_with($route->getPath(), '/api/') || (!\in_array('DELETE', $route->getMethods(), true) && !\in_array($name, self::POSTED, true))) {
                continue;
            }
            $found[$name] = str_starts_with($route->getPath(), '/api/platform/') || 1 === preg_match(self::ASKS, $this->handlerSource($route->getDefaults(), $resources));
        }
        ksort($found);

        self::assertGreaterThanOrEqual(30, \count($found), 'the routes are read, so an empty list cannot pass');
        self::assertSame(array_keys(self::REMOVALS), array_keys($found), 'list every removal with its kind and why');
        foreach (self::REMOVALS as $name => [$kind]) {
            self::assertSame(\in_array($kind, self::ASKING, true), $found[$name], "$name is a removal of kind « $kind », which ".(\in_array($kind, self::ASKING, true) ? 'asks' : 'does not ask').' for a proof given again');
        }
    }

    /**
     * What runs for a route: an API Platform operation's processor, or a controller's method with the private methods
     * it calls, each with the classes of what it calls through its properties.
     *
     * @param array<mixed> $defaults a route's defaults, as the router gives them
     */
    private function handlerSource(array $defaults, ResourceMetadataCollectionFactoryInterface $resources): string
    {
        $resource = $defaults['_api_resource_class'] ?? null;
        $operation = $defaults['_api_operation_name'] ?? null;
        if (\is_string($resource) && \is_string($operation)) {
            $processor = $resources->create($resource)->getOperation($operation)->getProcessor();
            self::assertIsString($processor, "$operation names its processor by class");
            self::assertTrue(class_exists($processor), "$operation names its processor by class");

            $class = new \ReflectionClass($processor);

            return $this->withCallees($class, self::source($class));
        }
        $controller = $defaults['_controller'] ?? null;
        self::assertIsString($controller);
        [$class, $method] = str_contains($controller, '::') ? explode('::', $controller, 2) : [$controller, '__invoke'];
        self::assertTrue(class_exists($class), "$controller is a class");
        $reflection = new \ReflectionClass($class);

        return $this->withCallees($reflection, $this->methodWithItsOwn($reflection, $method, []));
    }

    /**
     * A method's body, with the bodies of the class's own methods it calls.
     *
     * @param \ReflectionClass<object> $class
     * @param list<string>             $read
     */
    private function methodWithItsOwn(\ReflectionClass $class, string $method, array $read): string
    {
        $reflection = $class->getMethod($method);
        $lines = file((string) $reflection->getFileName()) ?: [];
        $body = implode('', \array_slice($lines, (int) $reflection->getStartLine() - 1, (int) $reflection->getEndLine() - (int) $reflection->getStartLine() + 1));
        $read[] = $method;
        preg_match_all('/\$this->(\w+)\(|self::(\w+)\(/', $body, $calls);
        foreach (array_filter([...$calls[1], ...$calls[2]]) as $own) {
            if ($class->hasMethod($own) && !\in_array($own, $read, true) && $class->getMethod($own)->getDeclaringClass()->getName() === $class->getName()) {
                $body .= $this->methodWithItsOwn($class, $own, $read);
                $read[] = $own;
            }
        }

        return $body;
    }

    /**
     * The source, with each method it calls on the application's own classes through a property, and what that method
     * calls of its own class.
     *
     * @param \ReflectionClass<object> $class
     */
    private function withCallees(\ReflectionClass $class, string $source): string
    {
        preg_match_all('/\$this->(\w+)->(\w+)\(/', $source, $calls, \PREG_SET_ORDER);
        $read = [];
        foreach ($calls as [, $property, $method]) {
            $type = $class->hasProperty($property) ? $class->getProperty($property)->getType() : null;
            if (!$type instanceof \ReflectionNamedType || !str_starts_with($type->getName(), 'App\\') || !class_exists($type->getName()) || isset($read[$type->getName().'::'.$method])) {
                continue;
            }
            $callee = new \ReflectionClass($type->getName());
            if ($callee->hasMethod($method)) {
                $source .= $this->methodWithItsOwn($callee, $method, []);
                $read[$type->getName().'::'.$method] = true;
            }
        }

        return $source;
    }

    /** @param \ReflectionClass<object> $class */
    private static function source(\ReflectionClass $class): string
    {
        return (string) file_get_contents((string) $class->getFileName());
    }
}
