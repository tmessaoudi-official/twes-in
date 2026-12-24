<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Settings\Domain\Model;

use App\Settings\Domain\ValueObject\SettingAddress;
use App\Settings\Domain\ValueObject\SettingDefinition;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Shared\Domain\ValueObject\DrawnVersion;
use App\Tenancy\Domain\Model\Company;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/** One value stored at one level for one key. A key without a row at a level inherits from the level above. */
#[ORM\Entity]
#[ORM\Table(name: 'setting')]
#[ORM\UniqueConstraint(name: 'uniq_setting_level_key', columns: ['level', 'level_id', 'key'])]
class Setting
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\Column(length: 24, enumType: SettingLevel::class)]
    private SettingLevel $level;

    #[ORM\Column(name: 'level_id', length: 80)]
    private string $levelId;

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'company_id', nullable: true, onDelete: 'CASCADE')]
    private ?Company $company;

    #[ORM\Column(length: SettingDefinition::KEY_MAX)]
    private string $key;

    #[ORM\Column(type: Types::JSON, options: ['jsonb' => true])]
    private mixed $value;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    /**
     * Moved by every change: a page of settings sends back the one it read for each key, and a later one refuses the save.
     * Counted here rather than by Doctrine, whose own starts every row at 1; every writer holds the row first
     * (`lockedFind`), so none is lost.
     */
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 1])]
    private int $version;

    public function __construct(SettingAddress $address, string $key, mixed $value, \DateTimeImmutable $now)
    {
        $this->id = Uuid::v7();
        $this->level = $address->level;
        $this->levelId = $address->levelId;
        $this->company = $address->company;
        $this->key = $key;
        $this->value = $value;
        $this->updatedAt = $now;
        $this->version = DrawnVersion::first();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getLevel(): SettingLevel
    {
        return $this->level;
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function getValue(): mixed
    {
        return $this->value;
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    public function isAt(SettingAddress $address): bool
    {
        return $this->level === $address->level && $this->levelId === $address->levelId;
    }

    /** Whether one of the company's own subjects holds this value: the company itself, or a party or article of it. */
    public function isHeldBy(Company $company): bool
    {
        return null !== $this->company && $this->company->getId()->equals($company->getId());
    }

    /** @return bool whether anything changed */
    public function change(mixed $value, \DateTimeImmutable $now): bool
    {
        if ($value === $this->value) {
            return false;
        }
        $this->value = $value;
        $this->updatedAt = $now;
        ++$this->version;

        return true;
    }
}
