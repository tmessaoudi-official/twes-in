<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Settings\Application;

use App\Audit\Application\AuditEntry;
use App\Audit\Application\AuditTrail;
use App\Audit\Application\DeclaresAuditActions;
use App\Audit\Domain\ValueObject\AuditScope;
use App\Audit\Domain\ValueObject\Recorded;
use App\Settings\Application\Rules\GovernsSetting;
use App\Settings\Application\Rules\HoldsSettingRecord;
use App\Settings\Domain\Event\PersonalSettingChanged;
use App\Settings\Domain\Model\Setting;
use App\Settings\Domain\Repository\SettingRepository;
use App\Settings\Domain\ValueObject\SettingAddress;
use App\Settings\Domain\ValueObject\SettingDefinition;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Shared\Application\DomainEvents;
use App\Shared\Application\LiveChange;
use App\Shared\Application\LiveChanges;
use App\Shared\Application\Phones\TypedPhones;
use App\Shared\Application\RecordChanged;
use App\Shared\Application\Transactions;
use App\Shared\Domain\Service\ContactRules;
use App\Shared\Domain\ValueObject\Refusal;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Uid\Uuid;

/**
 * Stores or forgets a value at one level of one context, and answers the setting as that context now sees it.
 * Who may write at which level is the caller's decision; this use case only knows what the setting allows.
 */
final readonly class ChangeSettings implements DeclaresAuditActions
{
    public const string ENTITY_TYPE = 'setting';
    public const string CHANGED = 'setting.changed';
    public const string RESET = 'setting.reset';
    public const string PLATFORM_KIND = 'platform_setting';
    public const string COMPANY_KIND = 'company_setting';

    public function __construct(
        private SettingCatalog $catalog,
        private SettingRepository $settings,
        private ResolveSettings $resolve,
        private AuditTrail $audit,
        private ClockInterface $clock,
        private Transactions $transactions,
        private DomainEvents $events,
        private TypedPhones $phones,
        private LiveChanges $liveChanges,
        /** @var iterable<GovernsSetting> */
        #[AutowireIterator('app.settings.rules')]
        private iterable $rules = [],
        /** @var iterable<HoldsSettingRecord> */
        #[AutowireIterator('app.settings.records')]
        private iterable $records = [],
    ) {
    }

    /**
     * What the platform's own settings now say reaches every signed-in screen (a phone's policy decides what a form
     * takes): said to everyone by kind alone, never its key or its value, which a screen reads again under its rights.
     */
    public static function platformSettingMoved(): LiveChange
    {
        return LiveChange::everyone(self::PLATFORM_KIND, self::PLATFORM_KIND.'.changed');
    }

    /**
     * @throws UnknownSetting
     * @throws SettingLevelRefused
     * @throws InvalidSettingValue
     * @throws RecordChanged
     */
    public function change(SettingContext $context, string $key, SettingLevel $level, mixed $value, ?Uuid $actorUserId): ResolvedSetting
    {
        [$definition, $address] = $this->locate($context, $key, $level);
        $refusal = $definition->refusal($value);
        if (null !== $refusal) {
            throw new InvalidSettingValue([$key => $refusal]);
        }
        [$value, $refusal] = $this->kept($definition, $address, $key, $definition->normalize($value));
        $refusal ??= $this->ruleOf($key)?->refusal($value, $context);
        if (null !== $refusal) {
            throw new InvalidSettingValue([$key => $refusal]);
        }

        // A single key is a person's own choice or a value set from a script: the last word is the intent, and holding
        // the row keeps two of them from meeting at the version check of a flush.
        $this->transactions->run(function () use ($context, $level, $address, $key, $value, $actorUserId): void {
            $this->hold($context, $level);
            $this->events->publish(...$this->store($address, $key, $value, $this->settings->lockedFind($address, $key), $actorUserId));
        });

        return $this->resolve->one($context, $key);
    }

    /**
     * Stores every key a page changed at one level, or none: each key's row is held and must still be at the version
     * the page read, 0 meaning the page read no row there. Every key it would not store is refused at once, a level the
     * key is not kept at among them.
     *
     * @param list<SettingChange> $changes
     *
     * @throws UnknownSetting
     * @throws InvalidSettingValue
     * @throws RecordChanged
     */
    public function changeAll(SettingContext $context, SettingLevel $level, array $changes, ?Uuid $actorUserId): void
    {
        $located = [];
        $refused = [];
        foreach ($changes as $change) {
            if (isset($located[$change->key]) || isset($refused[$change->key])) {
                $refused[$change->key] ??= new Refusal('invalid_value', 'changed twice in one save');
                continue;
            }
            try {
                [$definition, $address] = $this->locate($context, $change->key, $level);
            } catch (SettingLevelRefused $notHere) {
                $refused[$change->key] = new Refusal('level_refused', $notHere->getMessage());
                continue;
            }
            $refusal = $definition->refusal($change->value);
            if (null !== $refusal) {
                $refused[$change->key] = $refusal;
                continue;
            }
            [$value, $refusal] = $this->kept($definition, $address, $change->key, $definition->normalize($change->value));
            $refusal ??= $this->ruleOf($change->key)?->refusal($value, $context);
            if (null !== $refusal) {
                $refused[$change->key] = $refusal;
                continue;
            }
            $located[$change->key] = [$address, $value, $change->version];
        }
        if ([] !== $refused) {
            throw new InvalidSettingValue($refused);
        }

        $this->transactions->run(function () use ($context, $level, $located, $actorUserId): void {
            $this->hold($context, $level);
            $told = [];
            foreach ($located as $key => [$address, $value, $version]) {
                $setting = $this->settings->lockedFind($address, $key);
                if ((null === $setting ? 0 : $setting->getVersion()) !== $version) {
                    throw new RecordChanged();
                }
                array_push($told, ...$this->store($address, $key, $value, $setting, $actorUserId));
            }
            $this->events->publish(...$told);
        });
    }

    /**
     * A phone or a web address as the one rule of its kind keeps it, judged only once it changes, so a value held
     * before the rule is sent back with its page: a phone as the numbering plans keep it (`TypedPhones`), with no
     * country to read it by, so written with « + » or « 00 »; a web address as an https one. Empty is how either is
     * taken away. Any other value as it came.
     *
     * @return array{mixed, ?Refusal}
     */
    private function kept(SettingDefinition $definition, SettingAddress $address, string $key, mixed $value): array
    {
        if ((!$definition->phone && !$definition->url) || !\is_string($value)) {
            return [$value, null];
        }
        $held = $this->settings->find($address, $key)?->getValue();
        if ($definition->phone) {
            $kept = $this->phones->kept($value, \is_string($held) ? $held : null, null);

            return [$kept->phone ?? '', $kept->refusal];
        }

        return [$value, '' === $value || $value === $held ? null : ContactRules::secureWebsite($value)];
    }

    /** @return list<PersonalSettingChanged> what to tell, inside the same transaction */
    private function store(SettingAddress $address, string $key, mixed $value, ?Setting $setting, ?Uuid $actorUserId): array
    {
        $now = $this->clock->now();
        if (null === $setting) {
            $setting = new Setting($address, $key, $value, $now);
        } elseif (!$setting->change($value, $now)) {
            return [];
        }
        $this->settings->save($setting);
        $this->record(self::CHANGED, $setting, $address, $actorUserId);
        $this->ruleOf($key)?->changed($value);

        return self::personal($address, $key, $value);
    }

    /**
     * Forgets the value held at one level. Given the version the screen read, the row is held and must still be at it,
     * 0 meaning no row: a value changed or forgotten since is refused rather than dropped unseen. The company's levels
     * send none yet (tests/Architecture/RecordVersionsTest lists them).
     *
     * @throws UnknownSetting
     * @throws SettingLevelRefused
     * @throws InvalidSettingValue
     * @throws RecordChanged
     */
    public function reset(SettingContext $context, string $key, SettingLevel $level, ?Uuid $actorUserId, ?int $version = null): ResolvedSetting
    {
        [, $address] = $this->locate($context, $key, $level);
        $this->transactions->run(function () use ($context, $level, $address, $key, $actorUserId, $version): void {
            $this->hold($context, $level);
            $setting = $this->settings->lockedFind($address, $key);
            if (null !== $version && (null === $setting ? 0 : $setting->getVersion()) !== $version) {
                throw new RecordChanged();
            }
            if (null === $setting) {
                return;
            }
            // Going back puts in force what the level inherits (a more general level's value, the country's default or the
            // declared one): a change for the setting's rule, unless the row held it already.
            $inherited = $this->resolve->without($context, $key, $level)->value;
            $rule = $setting->getValue() === $inherited ? null : $this->ruleOf($key);
            $refusal = $rule?->refusal($inherited, $context);
            if (null !== $refusal) {
                throw new InvalidSettingValue([$key => $refusal]);
            }
            $this->settings->remove($setting);
            $this->record(self::RESET, $setting, $address, $actorUserId);
            $rule?->changed($inherited);
            // What is in force once the row is gone, read inside the change: the row's removal is already flushed.
            $this->events->publish(...self::personal($address, $key, null, $this->resolve->one($context, $key)->value));
        });

        return $this->resolve->one($context, $key);
    }

    /**
     * The record the setting is kept at, held while it changes, before the setting's own row as a merge holds them. One
     * merged away or deleted since the screen read it takes no setting any more.
     *
     * @throws RecordChanged
     */
    private function hold(SettingContext $context, SettingLevel $level): void
    {
        foreach ($this->records as $record) {
            if (!$record->holds($context, $level)) {
                throw new RecordChanged();
            }
        }
    }

    private function ruleOf(string $key): ?GovernsSetting
    {
        foreach ($this->rules as $rule) {
            if ($rule->key() === $key) {
                return $rule;
            }
        }

        return null;
    }

    /** @return array{SettingDefinition, SettingAddress} */
    private function locate(SettingContext $context, string $key, SettingLevel $level): array
    {
        $definition = $this->catalog->definitionOf($key) ?? throw new UnknownSetting(\sprintf('No setting is declared as %s.', $key));
        if (!$definition->allows($level)) {
            throw new SettingLevelRefused(\sprintf('%s cannot be set at the %s level.', $key, $level->value));
        }
        $address = $context->addressOf($level) ?? throw new SettingLevelRefused(\sprintf('There is no %s here to set %s for.', $level->value, $key));

        return [$definition, $address];
    }

    /** @return list<PersonalSettingChanged> */
    private static function personal(SettingAddress $address, string $key, mixed $value, mixed $inForce = null): array
    {
        return SettingLevel::User === $address->level ? [new PersonalSettingChanged(Uuid::fromString($address->levelId), $key, $value, $inForce)] : [];
    }

    /**
     * A person's own preferences are theirs alone and change too often to be worth a trail; every shared default is
     * audited, by its name and level and never its value, which may be a bank account in a document's printed notes or
     * a person's phone in the publisher's details. A person's own choice is still told to that person's other tabs and
     * devices, which read their settings again, by kind and action alone.
     */
    private function record(string $action, Setting $setting, SettingAddress $address, ?Uuid $actorUserId): void
    {
        if (SettingLevel::User === $address->level) {
            $this->liveChanges->stage(new LiveChange(self::ENTITY_TYPE, null, $action, $actorUserId, null, forUserId: Uuid::fromString($address->levelId)));

            return;
        }
        $changes = ['key' => $setting->getKey(), 'level' => $address->level->value];
        $this->audit->record(new AuditEntry(self::ENTITY_TYPE, $setting->getId(), $action, $actorUserId, $changes, $address->company?->getId()));
        if (SettingLevel::Platform === $address->level) {
            $this->liveChanges->stage(self::platformSettingMoved());
        }
        // A default the company's members share, its own or one kept below it (a role's, a customer's, a product's),
        // reaches their sessions (how long a delete stays undoable, which every screen says) and every screen they have
        // open, which reads again what it shows, by kind alone; a person's own choice above stays that person's.
        if (null !== $address->company) {
            $this->liveChanges->stage(new LiveChange(self::COMPANY_KIND, null, $action, $actorUserId, $address->company->getId()));
        }
    }

    public function auditActions(): array
    {
        return [
            self::CHANGED => new Recorded(self::ENTITY_TYPE, AuditScope::Either),
            self::RESET => new Recorded(self::ENTITY_TYPE, AuditScope::Either),
        ];
    }
}
