<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\CustomFields\Application;

use App\CustomFields\Application\CustomFieldInput;
use App\CustomFields\Application\CustomFieldKeyTaken;
use App\CustomFields\Application\CustomFieldNotFound;
use App\CustomFields\Application\ManageCustomFields;
use App\CustomFields\Domain\Exception\InvalidCustomFieldDefinition;
use App\CustomFields\Domain\ValueObject\CustomFieldEntity;
use App\CustomFields\Domain\ValueObject\CustomFieldRule;
use App\CustomFields\Domain\ValueObject\CustomFieldType;
use App\Shared\Application\ListLimits;
use App\Shared\Infrastructure\Validation\ParameterListLimits;
use App\Tenancy\Domain\Model\Company;
use App\Tests\Support\FakeTransactions;
use App\Tests\Support\InMemoryAuditTrail;
use App\Tests\Support\InMemoryCustomFieldDefinitions;
use App\Tests\Support\InMemoryRecordVersions;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

final class ManageCustomFieldsTest extends TestCase
{
    private InMemoryCustomFieldDefinitions $fields;
    private InMemoryAuditTrail $audit;
    private ManageCustomFields $manage;
    private Company $company;

    protected function setUp(): void
    {
        $this->fields = new InMemoryCustomFieldDefinitions();
        $transactions = new FakeTransactions();
        $this->audit = new InMemoryAuditTrail($transactions);
        $this->manage = new ManageCustomFields($this->fields, $this->audit, new MockClock('2026-09-14 09:00:00'), $transactions, new InMemoryRecordVersions(), new ParameterListLimits([ListLimits::CUSTOM_FIELD_CHOICES => 60]));
        $this->company = new Company('Acme', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
    }

    public function testAFieldIsDeclaredAndAudited(): void
    {
        $actor = Uuid::v7();
        $field = $this->manage->create($this->company, self::sector(), $actor);

        self::assertSame([$field], $this->manage->list($this->company, CustomFieldEntity::Customer));
        self::assertCount(1, $this->audit->entries);
        $entry = $this->audit->entries[0];
        self::assertSame([ManageCustomFields::ENTITY_TYPE, ManageCustomFields::CREATED, ['key' => 'sector'], $actor], [$entry->entityType, $entry->action, $entry->changes, $entry->actorUserId]);
        self::assertTrue($field->getId()->equals($entry->entityId));
    }

    public function testAKeyIsDeclaredOncePerKindOfRecordInACompany(): void
    {
        $this->manage->create($this->company, self::sector(), null);

        $this->expectException(CustomFieldKeyTaken::class);
        $this->manage->create($this->company, self::sector(), null);
    }

    public function testAnotherCompanyMayUseTheSameKey(): void
    {
        $this->manage->create($this->company, self::sector(), null);
        $globex = new Company('Globex', 'FR', 'EUR', 'fr', 'Europe/Paris', new \DateTimeImmutable());

        $this->manage->create($globex, self::sector(), null);

        self::assertCount(1, $this->manage->list($globex, CustomFieldEntity::Customer));
    }

    public function testARevisionIsAuditedWithWhatChangedAndNothingWhenNothingDid(): void
    {
        $field = $this->manage->create($this->company, self::sector(), null);

        $this->manage->revise($this->company, $field->getId(), self::sector(), null);
        self::assertCount(1, $this->audit->entries);

        $this->manage->revise($this->company, $field->getId(), self::sector(label: 'Activité', isActive: false), null);
        self::assertSame([ManageCustomFields::REVISED, ['fields' => ['label', 'isActive']]], [$this->audit->entries[1]->action, $this->audit->entries[1]->changes]);
    }

    public function testAKeyATypeOrAKindOfRecordNeverChanges(): void
    {
        $field = $this->manage->create($this->company, self::sector(), null);

        foreach ([
            'key' => self::sector(key: 'activity'),
            'type' => self::sector(type: CustomFieldType::Text, choices: []),
            'entity' => self::sector(entity: CustomFieldEntity::Product),
        ] as $expected => $input) {
            try {
                $this->manage->revise($this->company, $field->getId(), $input, null);
                self::fail('The field was changed: '.$expected);
            } catch (InvalidCustomFieldDefinition $refused) {
                self::assertSame($expected, $refused->field);
            }
        }
        self::assertSame(CustomFieldEntity::Customer, $field->getEntity());
    }

    public function testCustomersAndProductsEachHaveTheirOwnFields(): void
    {
        $this->manage->create($this->company, self::sector(), null);
        $products = $this->manage->create($this->company, self::sector(entity: CustomFieldEntity::Product), null);

        self::assertSame([$products], $this->manage->list($this->company, CustomFieldEntity::Product));
        self::assertCount(1, $this->manage->list($this->company, CustomFieldEntity::Customer));
    }

    public function testAnotherCompanysFieldIsNotFound(): void
    {
        $field = $this->manage->create($this->company, self::sector(), null);
        $globex = new Company('Globex', 'FR', 'EUR', 'fr', 'Europe/Paris', new \DateTimeImmutable());

        $this->expectException(CustomFieldNotFound::class);
        $this->manage->revise($globex, $field->getId(), self::sector(), null);
    }

    public function testAChoiceFieldOffersFromOneChoiceToTheOperatorsLimit(): void
    {
        $choices = \array_map(static fn (int $n): string => "c$n", range(1, 60));
        self::assertCount(60, $this->manage->create($this->company, self::sector(choices: $choices), null)->getChoices());

        try {
            $this->manage->create($this->company, self::sector('segment', choices: []), null);
            self::fail('a choice field without choices is refused');
        } catch (InvalidCustomFieldDefinition $refused) {
            self::assertSame(['choices', 'choices_count', ['max' => 60]], [$refused->field, $refused->reason, $refused->params], 'said with the limit in force');
        }
    }

    public function testTheRulesARecordIsCheckedAgainstIncludeRetiredFields(): void
    {
        $this->manage->create($this->company, self::sector(), null);
        $this->manage->create($this->company, new CustomFieldInput(CustomFieldEntity::Customer, 'legacy', 'Ancien code', CustomFieldType::Text, false, [], 1, false), null);

        self::assertEquals([
            new CustomFieldRule('sector', CustomFieldType::Choice, true, ['retail', 'wholesale']),
            new CustomFieldRule('legacy', CustomFieldType::Text, false, [], false),
        ], $this->manage->rules($this->company, CustomFieldEntity::Customer));
    }

    /** @param list<string> $choices */
    private static function sector(string $key = 'sector', string $label = 'Secteur', CustomFieldType $type = CustomFieldType::Choice, array $choices = ['retail', 'wholesale'], bool $isActive = true, CustomFieldEntity $entity = CustomFieldEntity::Customer): CustomFieldInput
    {
        return new CustomFieldInput($entity, $key, $label, $type, true, $choices, 0, $isActive);
    }
}
