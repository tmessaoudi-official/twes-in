<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Inbox\Application;

/**
 * One kind of notification a context publishes, and who receives it: a member is offered a choice only for what their
 * role is actually told, in a company whose module for it is on. What happens to the company itself (a member joining,
 * its subscription, support let in, its closing) is told by its reach, which the company may widen or narrow; what
 * happens to its work is told by the permission or the module it concerns.
 */
final readonly class NotificationKind
{
    /**
     * @param string                   $type       the dotted code the notification carries
     * @param string|null              $module     the module it belongs to; switched off, nothing of it is told
     * @param string|null              $permission the permission its publisher tells, null when every member is told
     * @param NotificationReach|null   $reach      for what happens to the company itself, whom it is told by default, which the
     *                                             company may change; null for a kind told by its permission or its module
     * @param bool                     $mailed     false for a kind the notification centre does not mail, which then names how it
     *                                             reaches its reader instead in $apart
     * @param list<string>             $amounts    the payload's amounts, which its mail writes as its reader writes amounts, at the
     *                                             payload's `scale` (the bell reads the same names from its own list)
     * @param list<string>             $days       the payload's days (`Y-m-d`), written in the reader's order of day, month and year
     * @param list<string>             $moments    the payload's moments (`Y-m-d H:i`, in the company's time zone), the same with the time
     * @param list<string>             $quantities the payload's quantities, decimal strings written with no trailing zero
     * @param string|null              $unit       the payload's field holding the unit the quantities are counted in, written after
     *                                             each (« -3 kg » is not « -3 » pieces); required of a kind that says a quantity
     * @param string|null              $count      the payload's field whose number chooses the form of the noun its mail counts with it
     *                                             (« 1 jour », « 2 jours »), handed to the sentence as %count%
     * @param NotificationVariant|null $variant    the payload's field whose word picks the sentence, as the bell picks it
     * @param MailedApart|null         $apart      for a kind not mailed here, whether its context mails it, the installation
     *                                             mails it to its alert address, or nothing does
     * @param bool                     $operators  a kind told to companies that each operator is told too, about no company and in
     *                                             the bell alone
     */
    public function __construct(
        public string $type,
        public NotificationAudience $audience,
        public ?string $module = null,
        public ?string $permission = null,
        public ?NotificationReach $reach = null,
        public bool $mailed = true,
        public array $amounts = [],
        public array $days = [],
        public array $moments = [],
        public array $quantities = [],
        public ?string $unit = null,
        public ?string $count = null,
        public ?NotificationVariant $variant = null,
        public ?MailedApart $apart = null,
        public bool $operators = false,
    ) {
        // The preferences say, where the e-mail switch would be, how a kind not mailed here reaches its reader.
        if ($mailed === (null !== $apart)) {
            throw new \LogicException(\sprintf('The notification kind "%s" is %s: it names how it reaches its reader instead only when it is not mailed here.', $type, $mailed ? 'mailed here' : 'not mailed here and says nothing of its mail'));
        }
        // A reach is a choice about the company's members: it never stands beside a permission or a module, which say whom
        // the company's work concerns, nor on what is told to an account or to the platform.
        if (null !== $reach && (NotificationAudience::Company !== $audience || null !== $permission || null !== $module)) {
            throw new \LogicException(\sprintf('The notification kind "%s" has a reach: it is told to a company, by no permission and no module.', $type));
        }
        if ($operators && NotificationAudience::Company !== $audience) {
            throw new \LogicException(\sprintf('The notification kind "%s" is told to the operators too: only one told to companies says so.', $type));
        }
        if ([] !== $quantities && null === $unit) {
            throw new \LogicException(\sprintf('The notification kind "%s" says a quantity without naming the field of its unit.', $type));
        }
    }

    /**
     * The key of the sentence its mail says: the kind's own, or the one its variant's word picks from the payload.
     *
     * @param array<string, scalar|null> $payload
     */
    public function sentenceKey(array $payload): string
    {
        $value = null === $this->variant ? null : $payload[$this->variant->field] ?? null;

        return \is_string($value) && \in_array($value, $this->variant->values ?? [], true)
            ? $this->baseKey().'_'.$value
            : $this->baseKey();
    }

    /**
     * Every sentence it may say: its own, then one per word of its variant.
     *
     * @return non-empty-list<string>
     */
    public function sentenceKeys(): array
    {
        $variants = \array_map(fn (string $value): string => $this->baseKey().'_'.$value, $this->variant->values ?? []);

        return [$this->baseKey(), ...$variants];
    }

    private function baseKey(): string
    {
        return 'notification.types.'.str_replace('.', '_', $this->type);
    }
}
