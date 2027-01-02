<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Settings\Infrastructure\ApiPlatform\Security;

use ApiPlatform\Validator\Exception\ValidationException;
use App\Settings\Application\ArticleSubjects;
use App\Settings\Application\PartySubjects;
use App\Settings\Application\SettingContext;
use App\Settings\Domain\ValueObject\SettingChain;
use App\Settings\Domain\ValueObject\SettingDefinition;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Shared\Infrastructure\ApiPlatform\Output\DomainRule;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Repository\EstablishmentRepository;
use App\Tenancy\Domain\Repository\MembershipRepository;
use App\Tenancy\Domain\Repository\RoleRepository;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Uid\Uuid;

/**
 * Who may read and change settings in a company. Anyone the company lets read it reads its settings; a customer's
 * defaults are read by whoever reads customers too, a product's by whoever reads products, and every member reads and keeps
 * their own preferences, whatever their role; a default shared with others, for the whole company or for a role, needs
 * `company.settings`. A customer's or a customer group's settings are read with `customer.read` and changed with
 * `customer.write`, a product's or a product category's with `product.read` and `product.write`, naming that one
 * subject. Another company's settings and subjects answer 404, like everything behind CompanyGuard.
 */
final readonly class SettingAccess
{
    public const string READ = 'company.read';
    public const string SHARE = 'company.settings';
    public const string PARTIES_READ = 'customer.read';
    public const string PARTIES_WRITE = 'customer.write';
    public const string ARTICLES_READ = 'product.read';
    public const string ARTICLES_WRITE = 'product.write';

    public function __construct(
        private CompanyGuard $guard,
        private MembershipRepository $memberships,
        private RoleRepository $roles,
        private PartySubjects $parties,
        private ArticleSubjects $articles,
        private EstablishmentRepository $establishments,
    ) {
    }

    public function companyToRead(Uuid $companyId): Company
    {
        return $this->guard->companyForActing($companyId, self::READ);
    }

    /**
     * The company one chain is read in, null for every chain at once: a customer's defaults by whoever reads customers and
     * a product's by whoever reads products, since their forms are filled from them, and what a person sees of the
     * application by every member.
     */
    public function companyToReadChain(Uuid $companyId, ?SettingChain $chain): Company
    {
        return match ($chain) {
            SettingChain::Presentation => $this->companyOfMember($companyId),
            SettingChain::Parties => $this->guard->companyForActingUnderAny($companyId, [self::READ, self::PARTIES_READ]),
            SettingChain::Articles => $this->guard->companyForActingUnderAny($companyId, [self::READ, self::ARTICLES_READ]),
            default => $this->companyToRead($companyId),
        };
    }

    /** The company as one of its members, whatever their role: what a change asks first, before the right its level needs. */
    public function companyOfMember(Uuid $companyId): Company
    {
        return $this->guard->companyForMember($companyId, self::READ);
    }

    /** The level a company's setting is written at, as the request names it: one of a company's, refused on `level` otherwise. */
    public static function levelOf(string $named): SettingLevel
    {
        $level = SettingLevel::tryFrom($named);

        return null === $level || SettingLevel::Platform === $level ? throw self::notACompanyLevel() : $level;
    }

    /** @throws ValidationException for the platform level, which belongs to the platform's operators */
    public function companyToWrite(Uuid $companyId, SettingLevel $level): Company
    {
        // A company's own context reaches the platform address like any chain does, so a company endpoint must refuse
        // that level outright, or anyone who may set a company default could set one for every company at once.
        if (SettingLevel::Platform === $level) {
            throw self::notACompanyLevel();
        }

        // One's own choice asks no right of the role: a person keeps their language wherever they work.
        if (SettingLevel::User === $level) {
            return $this->companyOfMember($companyId);
        }

        return $this->guard->companyForActing($companyId, match ($level) {
            SettingLevel::CustomerGroup, SettingLevel::Customer => self::PARTIES_WRITE,
            SettingLevel::ProductCategory, SettingLevel::Product => self::ARTICLES_WRITE,
            default => self::SHARE,
        });
    }

    public function mayShare(Company $company): bool
    {
        return $this->guard->may($company, self::SHARE);
    }

    public function mayReadParties(Company $company): bool
    {
        return $this->guard->may($company, self::PARTIES_READ);
    }

    public function mayWriteParties(Company $company): bool
    {
        return $this->guard->may($company, self::PARTIES_WRITE);
    }

    public function mayWriteArticles(Company $company): bool
    {
        return $this->guard->may($company, self::ARTICLES_WRITE);
    }

    public function callerId(): Uuid
    {
        return $this->guard->account()->getId();
    }

    /**
     * The caller in the company: their role there, when they hold one (an operator may not), and themselves; and, when
     * one is named, the subject the chain is read for: a customer (with its group) or a customer group, a product (with
     * its category) or a product category, or an establishment; or another role, read as that role sees it by whoever
     * sets the company's defaults, which is how its own values are shown to be changed. A read names one subject at
     * most, whatever its chain.
     */
    public function contextOf(Company $company, ?string $customerId = null, ?string $customerGroupId = null, ?string $productId = null, ?string $productCategoryId = null, ?string $establishmentId = null, ?string $roleId = null): SettingContext
    {
        $named = [];
        foreach (['customerId' => $customerId, 'customerGroupId' => $customerGroupId, 'productId' => $productId, 'productCategoryId' => $productCategoryId, 'establishmentId' => $establishmentId, 'roleId' => $roleId] as $name => $identifier) {
            $value = self::named($identifier);
            if (null !== $value) {
                $named[$name] = $value;
            }
        }
        if (\count($named) > 1) {
            throw new BadRequestHttpException(implode(', ', array_keys($named)).': name one subject, not several.');
        }
        if (isset($named['roleId'])) {
            if (!$this->mayShare($company)) {
                throw new NotFoundHttpException('No such role.');
            }

            return $this->contextOfRole($company, $named['roleId']);
        }
        $userId = $this->callerId();
        $roleId = $this->memberships->ofUserInCompany($userId, $company->getId())?->getRole()->getId();
        if ([] === $named) {
            return new SettingContext($company, $roleId, $userId);
        }
        $name = array_key_first($named);
        $id = Uuid::isValid($named[$name]) ? Uuid::fromString($named[$name]) : null;

        return match ($name) {
            'customerId', 'customerGroupId' => $this->partyContext($company, $roleId, $userId, $name, $id),
            'establishmentId' => $this->establishmentContext($company, $roleId, $userId, $id),
            default => $this->articleContext($company, $roleId, $userId, $name, $id),
        };
    }

    /** The context a change at the level is made in: the named role or subject in place of the caller's own. */
    public function contextToWrite(Company $company, SettingLevel $level, ?string $roleId, ?string $customerId, ?string $customerGroupId, ?string $productId = null, ?string $productCategoryId = null, ?string $establishmentId = null): SettingContext
    {
        return match ($level) {
            SettingLevel::Role => $this->contextOfRole($company, $roleId),
            SettingLevel::Customer => $this->contextOf($company, self::named($customerId) ?? throw DomainRule::refused('customerId', 'The customer level names a customer.', 'value_required')),
            SettingLevel::CustomerGroup => $this->contextOf($company, null, self::named($customerGroupId) ?? throw DomainRule::refused('customerGroupId', 'The customer group level names a group.', 'value_required')),
            SettingLevel::Product => $this->contextOf($company, productId: self::named($productId) ?? throw DomainRule::refused('productId', 'The product level names a product.', 'value_required')),
            SettingLevel::ProductCategory => $this->contextOf($company, productCategoryId: self::named($productCategoryId) ?? throw DomainRule::refused('productCategoryId', 'The product category level names a category.', 'value_required')),
            SettingLevel::Establishment => $this->contextOf($company, establishmentId: self::named($establishmentId) ?? throw DomainRule::refused('establishmentId', 'The establishment level names an establishment.', 'value_required')),
            default => $this->contextOf($company),
        };
    }

    /** The caller's context with the named role in place of their own, which is how a role's default is written. */
    public function contextOfRole(Company $company, ?string $roleId): SettingContext
    {
        if (null === $roleId || '' === $roleId) {
            throw DomainRule::refused('roleId', 'The role level names a role.', 'value_required');
        }
        $role = Uuid::isValid($roleId) ? $this->roles->ofIdForCompany(Uuid::fromString($roleId), $company->getId()) : null;
        if (null === $role) {
            throw new NotFoundHttpException('No such role.');
        }

        return new SettingContext($company, $role->getId(), $this->callerId());
    }

    /** @return list<string> the levels of the definition the caller may change, for the subject the chain was read for */
    public function writableLevels(SettingDefinition $definition, bool $mayShare, bool $mayWriteParties = false, ?SettingContext $context = null, bool $mayWriteArticles = false): array
    {
        $levels = [];
        foreach ($definition->chain->levels() as $level) {
            $mine = SettingLevel::User === $level;
            // This endpoint writes the company and role levels, and the one subject the chain was read for. The platform
            // level belongs to the operator's own screen; documents and their lines arrive later. An establishment is
            // the company's own place, so whoever sets the company's defaults sets it.
            $shared = $mayShare && (\in_array($level, [SettingLevel::Company, SettingLevel::Role], true)
                || (SettingLevel::Establishment === $level && null !== $context?->establishmentId));
            $subject = null !== $context && match ($level) {
                SettingLevel::CustomerGroup => $mayWriteParties && null !== $context->customerGroupId && null === $context->customerId,
                SettingLevel::Customer => $mayWriteParties && null !== $context->customerId,
                SettingLevel::ProductCategory => $mayWriteArticles && null !== $context->productCategoryId && null === $context->productId,
                SettingLevel::Product => $mayWriteArticles && null !== $context->productId,
                default => false,
            };
            if ($definition->allows($level) && ($mine || $shared || $subject)) {
                $levels[] = $level->value;
            }
        }

        return $levels;
    }

    /** A customer, with its group, or a customer group; read with customer.read. */
    private function partyContext(Company $company, ?Uuid $roleId, Uuid $userId, string $name, ?Uuid $id): SettingContext
    {
        if (!$this->guard->may($company, self::PARTIES_READ)) {
            throw new NotFoundHttpException('No such company.');
        }
        if ('customerId' === $name) {
            $subject = null === $id ? null : $this->parties->customer($company, $id);
            if (null === $subject) {
                throw new NotFoundHttpException('No such customer.');
            }

            return new SettingContext($company, $roleId, $userId, $subject->customerGroupId, $subject->customerId);
        }
        if (null === $id || !$this->parties->hasCustomerGroup($company, $id)) {
            throw new NotFoundHttpException('No such customer group.');
        }

        return new SettingContext($company, $roleId, $userId, $id);
    }

    /** A product, with its category, or a product category; read with product.read. */
    private function articleContext(Company $company, ?Uuid $roleId, Uuid $userId, string $name, ?Uuid $id): SettingContext
    {
        if (!$this->guard->may($company, self::ARTICLES_READ)) {
            throw new NotFoundHttpException('No such company.');
        }
        if ('productId' === $name) {
            $subject = null === $id ? null : $this->articles->product($company, $id);
            if (null === $subject) {
                throw new NotFoundHttpException('No such product.');
            }

            return new SettingContext($company, $roleId, $userId, productCategoryId: $subject->productCategoryId, productId: $subject->productId);
        }
        if (null === $id || !$this->articles->hasProductCategory($company, $id)) {
            throw new NotFoundHttpException('No such product category.');
        }

        return new SettingContext($company, $roleId, $userId, productCategoryId: $id);
    }

    /** One of the company's establishments, the place a read stands at; an establishment of nobody here answers 404. */
    private function establishmentContext(Company $company, ?Uuid $roleId, Uuid $userId, ?Uuid $id): SettingContext
    {
        if (null === $id || null === $this->establishments->ofIdInCompany($id, $company->getId())) {
            throw new NotFoundHttpException('No such establishment.');
        }

        return new SettingContext($company, $roleId, $userId, establishmentId: $id);
    }

    private static function named(?string $identifier): ?string
    {
        return null === $identifier || '' === $identifier ? null : $identifier;
    }

    /** A level a company's setting is not written at: the platform's, or none there is, refused with the levels it may name. */
    private static function notACompanyLevel(): ValidationException
    {
        $levels = implode(', ', \array_map(static fn (SettingLevel $each): string => $each->value, array_values(array_filter(SettingLevel::cases(), static fn (SettingLevel $each): bool => SettingLevel::Platform !== $each))));

        return DomainRule::refused('level', \sprintf('One of %s; the platform level is set by the platform\'s operators.', $levels), 'not_one_of', ['choices' => $levels]);
    }
}
