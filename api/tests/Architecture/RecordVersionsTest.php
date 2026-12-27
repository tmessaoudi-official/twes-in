<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Architecture;

use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Put;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceNameCollectionFactoryInterface;
use ApiPlatform\OpenApi\Factory\OpenApiFactoryInterface;
use App\Settings\Infrastructure\ApiPlatform\Payload\SettingChangeRow;
use App\Shared\Infrastructure\ApiPlatform\Payload\RecordVersion;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Mapping\ClassMetadata;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Every revision says which version of the record it revises (docs/SPEC.md § 3 « Saving over someone else »): its PUT
 * takes a required `version` in the RecordVersion group, so a save of a version someone else saved since answers 409
 * instead of overwriting it. The PUTs that take none say why.
 */
final class RecordVersionsTest extends KernelTestCase
{
    /** Taking no version, each for its reason. */
    private const array WITHOUT = [
        '/companies/{companyId}/modules/{moduleKey}/interest' => 'a person\'s own wish to be told, where the last word is what they want',
        '/companies/{companyId}/members/{userId}/role' => 'one role of one member, set as a whole: the last word is the role they hold, and the journal keeps each change',
        '/me/company-at-sign-in' => 'a person\'s own pin of the company they open at sign-in, where the last word is what they want',
        '/companies/{companyId}/modules/{moduleKey}' => 'one switch of the company, on or off, set as a whole',
        '/companies/{companyId}/security' => 'one switch of the company, set as a whole; it still moves the version the profile form is checked against',
        '/companies/{companyId}/closing' => 'one date of the company, set as a whole; it still moves the version the profile form is checked against',
        '/companies/{companyId}/stock-lots/{lotId}/use-by' => 'one date of a lot, set as a whole under its row\'s lock, as printed on its goods',
        '/companies/{companyId}/stock-movements/{movementId}/cost' => 'the cost it replaces stands for its version: one put right meanwhile answers 409',
        '/companies/{companyId}/settings/{key}' => 'one key, a person\'s own preference or a value set by a script, where the last word is what they want; a page saves through the batch',
        '/platform/settings/{key}' => 'one key set by a script, where the last word is what they want; a page saves through the batch',
        '/companies/{companyId}/products/{productId}/home-locations' => 'one place made the main home, which no screen sends; it still moves the version the product form and the list of homes are checked against',
    ];

    /** Saving several records in one go: each item says which version it revises. */
    private const array BATCHES = [
        '/companies/{companyId}/settings' => SettingChangeRow::class,
        '/platform/settings' => SettingChangeRow::class,
    ];

    public function testEveryRevisionSaysWhichVersionItRevises(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $validator = $container->get(ValidatorInterface::class);
        $metadata = $container->get(ResourceMetadataCollectionFactoryInterface::class);

        $found = [];
        $wrong = [];
        foreach ($container->get(ResourceNameCollectionFactoryInterface::class)->create() as $class) {
            foreach ($metadata->create($class) as $resource) {
                foreach ($resource->getOperations() ?? [] as $operation) {
                    if (!$operation instanceof Put) {
                        continue;
                    }
                    $template = (string) $operation->getUriTemplate();
                    $found[] = $template;
                    $declared = $operation->getInput();
                    $input = \is_array($declared) && isset($declared['class']) ? $declared['class'] : $operation->getClass();
                    $input = self::BATCHES[$template] ?? $input;
                    $takes = \is_string($input) && self::takesAVersion($validator->getMetadataFor($input), $operation->getDenormalizationContext() ?? [], $operation->getValidationContext() ?? []);
                    if (\array_key_exists($template, self::WITHOUT)) {
                        if ($takes) {
                            $wrong[] = "$template takes its version: strike it off the list";
                        }
                        continue;
                    }
                    if (!$takes) {
                        $wrong[] = "$template revises without a required version in ".RecordVersion::REVISE;
                    }
                }
            }
        }

        // Fewer PUTs found than there are means the discovery broke, not that the rule holds.
        self::assertGreaterThanOrEqual(37, \count($found), 'every PUT is read');
        foreach ([...array_keys(self::WITHOUT), ...array_keys(self::BATCHES)] as $listed) {
            if (!\in_array($listed, $found, true)) {
                $wrong[] = "$listed is listed but no PUT has that address";
            }
        }
        self::assertSame([], $wrong);
    }

    /** Deleting what is no edited record, each for its reason: nobody saves over it, so no version is read. */
    private const array DELETES_WITHOUT = [
        '/companies/{companyId}/expenses/{expenseId}/attachments/{attachmentId}' => 'a file attached, never edited, and put back by its undo',
        '/companies/{companyId}/quotes/{quoteId}/attachments/{attachmentId}' => 'a file attached, never edited, and put back by its undo',
        '/companies/{companyId}/stock-movements/{movementId}/attachments/{attachmentId}' => 'a file attached, never edited, and put back by its undo',
        '/companies/{companyId}/products/{productId}/photos/{photoId}' => 'a photo, never edited, and put back by its undo',
        '/companies/{companyId}/invoices/{invoiceId}/payments/{paymentId}' => 'a payment recorded, never edited, taken back under the invoice\'s row lock',
        '/companies/{companyId}/members/{userId}' => 'a membership, whose role is changed by its own action',
        '/companies/{companyId}/invitations/{invitationId}' => 'an invitation, never edited: sent again or at another role, it is replaced',
        '/platform/companies/{companyId}/owner-invitations/{invitationId}' => 'an owner invitation, never edited: sent again, it is replaced',
        '/companies/{companyId}/products/{productId}/home-locations/{establishmentId}' => 'one place cleared, which moves the version the product\'s homes are checked against',
        '/companies/{companyId}/products/{productId}/reorder-points/{establishmentId}' => 'one point cleared, set again as a whole',
        '/companies/{companyId}/stock-move-failures/{failureId}' => 'a failed stock move recorded, never edited: said settled once, and a second sending finds it gone',
    ];

    /**
     * Deleting an edited record whose screen does not send the version it read yet (docs/SPEC.md § 7, 2026-10-17 16:04):
     * each is a step of its own, struck off here once its delete names the version.
     */
    private const array DELETES_NOT_YET = [
        '/companies/{companyId}/settings/{key}',
        '/companies/{companyId}/stock-drawings/{drawingId}',
        '/companies/{companyId}/stock-structures/{structureId}',
    ];

    public function testEveryDeleteOfAnEditedRecordNamesTheVersionItRead(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $metadata = $container->get(ResourceMetadataCollectionFactoryInterface::class);

        $found = [];
        $wrong = [];
        foreach ($container->get(ResourceNameCollectionFactoryInterface::class)->create() as $class) {
            foreach ($metadata->create($class) as $resource) {
                foreach ($resource->getOperations() ?? [] as $operation) {
                    if (!$operation instanceof Delete) {
                        continue;
                    }
                    $template = (string) $operation->getUriTemplate();
                    $found[] = $template;
                    $version = $operation->getParameters()?->get('version', QueryParameter::class);
                    $takes = $version instanceof QueryParameter && true === $version->getRequired();
                    $listed = \array_key_exists($template, self::DELETES_WITHOUT) || \in_array($template, self::DELETES_NOT_YET, true);
                    if ($takes && $listed) {
                        $wrong[] = "$template names its version: strike it off the list";
                    } elseif (!$takes && !$listed) {
                        $wrong[] = "$template deletes without a required ?version=";
                    }
                }
            }
        }

        // Fewer DELETEs found than there are means the discovery broke, not that the rule holds.
        self::assertGreaterThanOrEqual(17, \count($found), 'every DELETE is read');
        foreach ([...array_keys(self::DELETES_WITHOUT), ...self::DELETES_NOT_YET] as $listed) {
            if (!\in_array($listed, $found, true)) {
                $wrong[] = "$listed is listed but no DELETE has that address";
            }
        }
        self::assertSame([], $wrong);
    }

    /**
     * Deletes answered by a plain controller, which API Platform's metadata does not hold, each for its reason; the rest
     * document a required `version` as an operation's does.
     */
    private const array ROUTES_WITHOUT = [
        '/api/auth/account' => 'a person\'s own account, asked behind who is at the screen',
        '/api/auth/account/email-change' => 'a change of address, never edited: the last one asked is the one that waits',
        '/api/auth/customer-screen' => 'the session\'s own state, left',
        '/api/auth/mfa/authenticator' => 'a factor, never edited, asked behind who is at the screen',
        '/api/auth/mfa/passkeys/{id}' => 'a passkey, never edited, asked behind who is at the screen',
        '/api/auth/sessions' => 'the person\'s other sessions, ended',
        '/api/auth/sessions/{id}' => 'a session, ended',
        '/api/companies/{companyId}/logo' => 'a picture, never edited, and put back by its undo',
        '/api/companies/{companyId}/members/{userId}/sessions' => 'a member\'s sessions, ended',
        '/api/companies/{companyId}/members/{userId}/sessions/{sessionId}' => 'a member\'s session, ended',
        '/api/companies/{companyId}/scan-pairings/{id}' => 'a phone\'s pairing, ended',
        '/api/companies/{companyId}/support-access' => 'support\'s access, closed whatever it was opened for',
        '/api/me/company' => 'the session\'s own company, left',
    ];

    /** The same rule for a delete no operation declares: a wording was once taken back over one written since. */
    public function testEveryDeleteOfAPlainControllerNamesTheVersionItReadOrSaysWhyNot(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $paths = $container->get(OpenApiFactoryInterface::class)()->getPaths();

        $found = [];
        $wrong = [];
        foreach ($container->get(RouterInterface::class)->getRouteCollection() as $route) {
            if (!\in_array('DELETE', $route->getMethods(), true) || null !== $route->getDefault('_api_resource_class')) {
                continue;
            }
            $path = $route->getPath();
            $found[] = $path;
            $takes = false;
            foreach ($paths->getPath($path)?->getDelete()?->getParameters() ?? [] as $parameter) {
                $takes = $takes || ('version' === $parameter->getName() && 'query' === $parameter->getIn() && $parameter->getRequired());
            }
            $listed = \array_key_exists($path, self::ROUTES_WITHOUT);
            if ($takes && $listed) {
                $wrong[] = "$path names its version: strike it off the list";
            } elseif (!$takes && !$listed) {
                $wrong[] = "$path deletes without a required ?version= in its document";
            }
        }

        self::assertGreaterThanOrEqual(14, \count($found), 'every plain DELETE is read');
        foreach (array_keys(self::ROUTES_WITHOUT) as $listed) {
            if (!\in_array($listed, $found, true)) {
                $wrong[] = "$listed is listed but no DELETE has that address";
            }
        }
        self::assertSame([], $wrong);
    }

    /**
     * @param array<mixed> $denormalization
     * @param array<mixed> $validation
     */
    private static function takesAVersion(mixed $constraints, array $denormalization, array $validation): bool
    {
        if (!$constraints instanceof ClassMetadata || !\in_array(RecordVersion::REVISE, (array) ($denormalization['groups'] ?? []), true) || !\in_array(RecordVersion::REVISE, (array) ($validation['groups'] ?? []), true)) {
            return false;
        }
        foreach ($constraints->getPropertyMetadata('version') as $property) {
            foreach ($property->findConstraints(RecordVersion::REVISE) as $constraint) {
                if ($constraint instanceof NotNull) {
                    return true;
                }
            }
        }

        return false;
    }
}
