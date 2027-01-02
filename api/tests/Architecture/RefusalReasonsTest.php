<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Architecture;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceNameCollectionFactoryInterface;
use App\Module\Invoices\Application\FacturX\FacturXRefused;
use App\Settings\Application\Rules\GovernsSetting;
use App\Settings\Application\SettingCatalog;
use App\Settings\Domain\ValueObject\SettingChain;
use App\Shared\Application\ListLimits;
use App\Shared\Infrastructure\ApiPlatform\Output\Unavailable;
use App\Shared\Infrastructure\Validation\ContactRule;
use App\Shared\Infrastructure\Validation\Identifier;
use App\Shared\Infrastructure\Validation\ListLimit;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\Composite;
use Symfony\Component\Validator\Constraints\Count;
use Symfony\Component\Validator\Constraints\DateTime;
use Symfony\Component\Validator\Constraints\IsNull;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\Constraints\Timezone;
use Symfony\Component\Validator\Constraints\Type;
use Symfony\Component\Validator\Constraints\Uuid;
use Symfony\Component\Validator\Constraints\Valid;
use Symfony\Component\Validator\Mapping\ClassMetadata;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * A resource constraint's payload is what a screen shows when it refuses a field: its reason must be one the screens
 * translate, every placeholder its text names among its params, and a length's maximum the one the constraint holds,
 * or the form would say one limit while the API kept another.
 */
final class RefusalReasonsTest extends KernelTestCase
{
    public function testEveryReasonIsTranslatedAndEveryMaximumIsTheConstraints(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $validator = $container->get(ValidatorInterface::class);
        $translated = self::translated('fr', self::FORM_REFUSALS);

        $wrong = [];
        $reasons = 0;
        foreach ($container->get(ResourceNameCollectionFactoryInterface::class)->create() as $class) {
            $metadata = $validator->getMetadataFor($class);
            self::assertInstanceOf(ClassMetadata::class, $metadata);
            foreach ($metadata->getConstrainedProperties() as $property) {
                foreach ($metadata->getPropertyMetadata($property) as $member) {
                    foreach (self::flattened($member->getConstraints()) as $constraint) {
                        $payload = $constraint->payload;
                        if (!\is_array($payload) || !isset($payload['reason'])) {
                            continue;
                        }
                        ++$reasons;
                        $where = \sprintf('%s::$%s %s', $class, $property, $constraint::class);
                        if (!\is_string($payload['reason']) || !\array_key_exists($payload['reason'], $translated)) {
                            $wrong[] = "$where: no screen text for the reason";
                        }
                        $params = $payload['params'] ?? [];
                        // A list limit said with a reason sends the limit the operator set, filled at each request.
                        $limit = $constraint instanceof ListLimit && null !== $constraint->reason ? $container->get(ListLimits::class)->most($constraint->list) : null;
                        if (null !== $limit) {
                            $params = ['max' => $limit];
                        }
                        // A placeholder the payload does not fill is shown as written, « {{max}} », to the person refused.
                        $said = \is_string($payload['reason']) ? $translated[$payload['reason']] ?? null : null;
                        preg_match_all('/\{\{\s*(\w+)\s*\}\}/', \is_string($said) ? $said : '', $named);
                        foreach (array_diff($named[1], \is_array($params) ? array_keys($params) : []) as $unfilled) {
                            $wrong[] = \sprintf('%s: its text names {{%s}}, which the payload does not send', $where, $unfilled);
                        }
                        $max = \is_array($params) ? $params['max'] ?? null : 'params that are not a map';
                        $declared = $constraint instanceof Length || $constraint instanceof Range || $constraint instanceof Count ? $constraint->max : $limit;
                        if (null !== $max && $declared !== $max) {
                            $wrong[] = \sprintf('%s: a maximum of %s said, not the constraint\'s', $where, json_encode($max));
                        }
                        // « un nombre entier » is said of whole bounds alone, so it must hold a whole number too.
                        $type = $metadata->getReflectionClass()->getProperty($property)->getType();
                        if ('whole_number_between' === $payload['reason'] && !($type instanceof \ReflectionNamedType && 'int' === $type->getName())) {
                            $wrong[] = "$where: a whole number said of a property that is not one";
                        }
                    }
                }
            }
        }

        self::assertGreaterThan(590, $reasons, 'the resources give their refusals a reason, their own or their kind\'s');
        self::assertSame([], $wrong);
    }

    /**
     * A constraint written with no reason answers its kind's (`DefaultRefusalReasons`), so no field is refused in words
     * that say nothing; one whose kind has none is given its own.
     */
    public function testEveryResourceConstraintRefusesWithAReason(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $validator = $container->get(ValidatorInterface::class);

        $unworded = [];
        $read = 0;
        foreach ($container->get(ResourceNameCollectionFactoryInterface::class)->create() as $class) {
            $metadata = $validator->getMetadataFor($class);
            self::assertInstanceOf(ClassMetadata::class, $metadata);
            $members = ['' => [$metadata]];
            foreach ($metadata->getConstrainedProperties() as $property) {
                $members['::$'.$property] = $metadata->getPropertyMetadata($property);
            }
            foreach ($members as $where => $list) {
                foreach ($list as $member) {
                    foreach (self::flattened($member->getConstraints()) as $constraint) {
                        // A composite refuses through what it holds; `Valid` through the object it descends into; a
                        // contact rule writes each refusal's reason itself (`DomainRule::violation`).
                        if ($constraint instanceof Composite || $constraint instanceof Valid || $constraint instanceof ContactRule) {
                            continue;
                        }
                        ++$read;
                        $payload = $constraint->payload;
                        $named = $class.$where.' '.new \ReflectionClass($constraint)->getShortName();
                        if (!\is_array($payload) || !isset($payload['reason'])) {
                            $unworded[] = $named;
                        }
                    }
                }
            }
        }

        self::assertGreaterThan(600, $read, 'every resource\'s constraints were read');
        self::assertSame([], array_values(array_unique($unworded)));
    }

    /** The kinds of constraint only a request no screen sends can fail: a shape, an identifier a picker writes, a field that is not this operation's. */
    private const array ONLY_CRAFTED = [Type::class, Uuid::class, Identifier::class, IsNull::class, Timezone::class, DateTime::class];

    /**
     * « Valeur refusée. » helps nobody mend a value, so a constraint says it only where no screen lets a person send what
     * it refuses; a choice, a currency or a country, whose offer may have moved since it was read, says so.
     */
    public function testAReasonThatSaysNothingIsLeftToWhatNoScreenSends(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $validator = $container->get(ValidatorInterface::class);

        $saysNothing = [];
        $read = 0;
        foreach ($container->get(ResourceNameCollectionFactoryInterface::class)->create() as $class) {
            $metadata = $validator->getMetadataFor($class);
            self::assertInstanceOf(ClassMetadata::class, $metadata);
            foreach ($metadata->getConstrainedProperties() as $property) {
                foreach ($metadata->getPropertyMetadata($property) as $member) {
                    foreach (self::flattened($member->getConstraints()) as $constraint) {
                        if ('invalid_value' !== (\is_array($constraint->payload) ? $constraint->payload['reason'] ?? null : null)) {
                            continue;
                        }
                        ++$read;
                        if (!\in_array($constraint::class, self::ONLY_CRAFTED, true)) {
                            $saysNothing[] = \sprintf('%s::$%s %s', $class, $property, new \ReflectionClass($constraint)->getShortName());
                        }
                    }
                }
            }
        }

        self::assertGreaterThan(50, $read, 'the constraints saying nothing were read');
        self::assertSame([], $saysNothing);
    }

    /**
     * A query parameter's schema becomes API Platform's own constraints, built outside the class metadata the resources'
     * reasons are read from. A list's are answered `filter_refused` by `InvalidFilterListener`; any other operation's
     * (a price asked for a quantity) say what is wrong with the value themselves.
     */
    public function testEveryParameterOutsideAListRefusesWithAReason(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $metadata = $container->get(ResourceMetadataCollectionFactoryInterface::class);

        $translated = self::translated('fr', self::FORM_REFUSALS);

        $unworded = [];
        $read = 0;
        foreach ($container->get(ResourceNameCollectionFactoryInterface::class)->create() as $class) {
            foreach ($metadata->create($class) as $resource) {
                foreach ($resource->getOperations() ?? [] as $operation) {
                    foreach ($operation->getParameters() ?? [] as $parameter) {
                        $constraints = $parameter->getConstraints();
                        foreach (self::flattened(array_filter(\is_array($constraints) ? $constraints : [$constraints], static fn (mixed $one): bool => $one instanceof Constraint)) as $constraint) {
                            if ($constraint instanceof Composite) {
                                continue;
                            }
                            ++$read;
                            if ($operation instanceof CollectionOperationInterface) {
                                continue;
                            }
                            $payload = $constraint->payload;
                            $reason = \is_array($payload) ? $payload['reason'] ?? null : null;
                            if (!\is_string($reason) || !\array_key_exists($reason, $translated)) {
                                $unworded[] = \sprintf('%s %s ?%s %s', $operation->getMethod(), $operation->getUriTemplate(), $parameter->getKey(), new \ReflectionClass($constraint)->getShortName());
                            }
                        }
                    }
                }
            }
        }

        self::assertGreaterThan(100, $read, 'the operations\' parameters were read');
        self::assertSame([], array_values(array_unique($unworded)));
    }

    /** The methods that say why something is refused, their reasons read where they are written. */
    private const array REASON_METHODS = ['switchedOffReason', 'refusal', 'refusalReason', 'takesNoMore', 'unpaidReason', 'unlessAbandoned'];

    /**
     * A domain refusal of any field (a customer's, a document's, a stock location's, the company's own, a schedule's)
     * reaches the form the same way, through `DomainRule::refused`: every reason one is written with has its screen text. A reason is the snake_case literal of the refusal's statement (fields, parameters and
     * messages are not snake_case).
     */
    public function testEveryReasonADomainRefusesAFieldWithIsTranslated(): void
    {
        $root = \dirname(__DIR__, 2);
        $translated = self::translated('fr', self::FORM_REFUSALS);
        $statements = 0;
        $methods = [];
        $untranslated = [];
        foreach (['src'] as $directory) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$root/$directory", \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                \assert($file instanceof \SplFileInfo);
                $source = (string) file_get_contents($file->getPathname());
                preg_match_all('/new (?:InvalidCustomer|InvalidVendor|IdentifierRefusal|InvalidCustomFieldValue|InvalidCompanyProfile|InvalidProduct|InvalidExpense|InvalidStockMovement|InvalidReorderPoint|InvalidSchedule|InvalidRecurringInvoice|InvalidRecurringExpense|InvalidStockLocation|InvalidProductCategory|InvalidInvoice|InvalidDeliveryNote|InvalidQuote|InvalidPurchaseOrder|InvalidVenue|InvalidFiscalValue|QuoteInvoicingRefused|InvalidPriceList|InvalidCustomerGroup|InvalidCustomFieldDefinition|InvalidContact|InvalidNumbering|InvalidEstablishment|InvalidDocument|DeliveryNoteTransitionRefused|DeliveryNoteNotDraft|InvoiceTransitionRefused|InvoiceNotDraft|QuoteTransitionRefused|QuoteNotDraft|QuoteTargetInvoiceNotDraft|PurchaseOrderTransitionRefused|ExpenseTransitionRefused|StockMovementCostKnown|BulkChanged)\((.*?)\);/s', $source, $found);
                // A custom field's refusals go through its helper, one per arm of a match.
                preg_match_all('/self::refuse\((.*?)\),$/m', $source, $helped);
                // A record no new document may name says why as a reason of its own, which the documents' refusals spread;
                // so does what keeps a document from being delivered or taking a deposit, which several paths refuse with.
                preg_match_all('/function ('.implode('|', self::REASON_METHODS).')\([^)]*\): \??array\s*\{(.*?)\n    \}/s', $source, $switchedOff);
                $methods = [...$methods, ...$switchedOff[1]];
                foreach ([...$found[1], ...$helped[1], ...$switchedOff[2]] as $arguments) {
                    ++$statements;
                    preg_match_all("/'([a-z]+(?:_[a-z]+)+)'/", $arguments, $reasons);
                    foreach ($reasons[1] ?: ['invalid_value'] as $reason) {
                        if (!\array_key_exists($reason, $translated)) {
                            $untranslated[] = "$reason in {$file->getFilename()}";
                        }
                    }
                }
            }
        }

        self::assertGreaterThan(90, $statements, 'the domain refusals are found');
        self::assertSame([], array_values(array_diff(self::REASON_METHODS, $methods)), 'a method given another name would have its reasons read by nothing');
        self::assertSame([], $untranslated);
    }

    /**
     * The reasons only the screen that sends the request reads, as a code of its own with its own words: no other reader
     * meets them, so they need no form refusal text. Each names the file that reads it, which must still name it.
     */
    private const array READ_AS_CODES = [
        'last_owner' => 'web/src/app/company/company-api.ts',
        'own_membership' => 'web/src/app/company/company-api.ts',
        'role_gone' => 'web/src/app/invitation/invitation-api.ts',
        // A code the authenticator does not give now, said by the two-factor screens that asked for it.
        'invalid_code' => 'web/src/app/auth/auth-facade.ts',
        // What the erasure is asked to take, said by the erasure page beside the parts it offers.
        'no_part' => 'web/src/app/data-erasure/data-erasure-api.ts',
        'unknown_part' => 'web/src/app/data-erasure/data-erasure-api.ts',
        // The support window's length, what is wrong and whom it opens to, said by the owner's support page beside its fields.
        'support_window' => 'web/src/app/support-access/support-access-api.ts',
        'support_reason' => 'web/src/app/support-access/support-access-api.ts',
        'support_operator' => 'web/src/app/support-access/support-access-api.ts',
        // A document refused its number is said wherever it was issued from, by the one interceptor saying numbering.
        'no_numbering_series' => 'web/src/app/shared/errors/numbering-refused-interceptor.ts',
        'series_number_taken' => 'web/src/app/shared/errors/numbering-refused-interceptor.ts',
        // What an invoice lacks to be issued, said by the invoice's page with the way to the form that completes it.
        'missing_mention' => 'web/src/app/invoices/invoices-api.ts',
    ];

    /**
     * A reason written in the `DomainRule` call itself reaches a screen that says it in its reason's words (the platform's
     * line, a document's, a toast): it has its text, or the one screen that reads it as a code of its own is named above.
     * Unlocking an account that owns no company said « correct the marked fields » with nothing marked, its reason
     * having no words.
     */
    public function testEveryReasonADomainRuleIsWrittenWithIsTranslatedOrReadAsACode(): void
    {
        $root = \dirname(__DIR__, 2);
        $translated = self::translated('fr', self::FORM_REFUSALS);
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$root/src", \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            \assert($file instanceof \SplFileInfo);
            // The settings engine's refusals are said by the settings screens, held to their own texts below.
            if (str_starts_with($file->getPathname(), "$root/src/Settings/")) {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            preg_match_all('/DomainRule::(?:refused|conflict|denied)\((.*?)\);/s', $source, $calls);
            foreach ($calls[1] as $arguments) {
                preg_match_all("/,\\s*'([a-z]+(?:_[a-z]+)+)'\\s*(?=[,)])/", $arguments, $reasons);
                foreach ($reasons[1] as $reason) {
                    $found[$reason][] = $file->getFilename();
                }
            }
        }

        self::assertGreaterThan(15, \count($found), 'the reasons written in DomainRule calls are found');
        $unsaid = [];
        foreach ($found as $reason => $where) {
            if (\array_key_exists($reason, $translated)) {
                continue;
            }
            $reader = self::READ_AS_CODES[$reason] ?? null;
            if (null === $reader || !str_contains((string) file_get_contents(\dirname($root).'/'.$reader), "'$reason'")) {
                $unsaid[] = $reason.' in '.implode(', ', array_unique($where));
            }
        }
        self::assertSame([], $unsaid);
        foreach (array_keys(self::READ_AS_CODES) as $reason) {
            self::assertArrayHasKey($reason, $found, "$reason is still written in a DomainRule call");
        }
    }

    /**
     * A document's, a delivery note's or an invoice's move, a stock movement's or place's, a fiscal value's or a drawing's refusal names
     * its reason, so the screen says why in the reader's words rather than « Valeur refusée. » or a line of its own that
     * guesses: a reason written in the call, spread from a helper that gives one, or carried from the refusal it
     * re-throws.
     */
    public function testEveryRefusalOfADocumentOrARecordNamesItsReason(): void
    {
        $root = \dirname(__DIR__, 2).'/src';
        $statements = 0;
        $reasonless = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            \assert($file instanceof \SplFileInfo);
            $source = (string) file_get_contents($file->getPathname());
            preg_match_all('/new (?:Invalid(?:Invoice|Quote|DeliveryNote|PurchaseOrder|StockMovement|StockLocation|FiscalValue|Venue|Product|ProductCategory|PriceList|Expense|Customer|CustomerGroup|Vendor|Contact|CompanyProfile|ReorderPoint|Schedule|RecurringInvoice|RecurringExpense|CustomFieldDefinition|CustomFieldValue|Numbering|Establishment)|QuoteInvoicingRefused|DeliveryNote(?:TransitionRefused|NotDraft)|Invoice(?:TransitionRefused|NotDraft)|Quote(?:TransitionRefused|NotDraft|TargetInvoiceNotDraft)|PurchaseOrderTransitionRefused|ExpenseTransitionRefused|IntakeRefused|ReorderPointRefused)(\(((?:[^()\'"]++|\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"|(?1))*)\))/s', $source, $found, \PREG_OFFSET_CAPTURE);
            foreach ($found[2] as [$arguments, $offset]) {
                ++$statements;
                if (1 === preg_match("/'[a-z]+(?:_[a-z]+)+'|\\.\\.\\.|->reason\\b|\\\$reason\\b/", $arguments)) {
                    continue;
                }
                $reasonless[] = \sprintf('%s:%d', substr($file->getPathname(), \strlen($root) + 1), substr_count($source, "\n", 0, $offset) + 1);
            }
        }
        self::assertGreaterThan(390, $statements, 'the documents\' and the records\' refusals are found');
        self::assertSame([], $reasonless);
    }

    /**
     * What an import refuses a row with by itself, and what the domain's own rules refuse a value with, reaches the
     * report and the form as a reason: each has its screen text. A row's reason is an argument after its column, the
     * engine's a row's `code`, the domain's a `Refusal`'s first.
     */
    public function testEveryReasonAnImportOrADomainRuleRefusesWithIsTranslated(): void
    {
        $root = \dirname(__DIR__, 2).'/src';
        // The import page opens the form refusals beside the screens' file, as every form does when a save is refused.
        $translated = self::translated('fr', self::FORM_REFUSALS);
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            \assert($file instanceof \SplFileInfo);
            // The settings engine's refusals are said by the settings screens, which open their own texts beside these:
            // every one a declared setting can answer is held to them below.
            if (str_starts_with($file->getPathname(), "$root/Settings/")) {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            // The arguments up to the parenthesis that closes them, quoted text and nested calls included: a statement
            // ending `),` rather than `);` would otherwise run on into the next one's arguments.
            preg_match_all('/new (?:RowRejected|StockImportRefused)(\(((?:[^()\'"]++|\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"|(?1))*)\))/s', $source, $statements);
            foreach ($statements[2] as $arguments) {
                preg_match_all("/, '([a-z]+(?:_[a-z]+)+)'(?=\\s*(?:[,)]|$))/", $arguments, $reasons);
                foreach ($reasons[1] as $reason) {
                    $found[$reason][] = $file->getFilename();
                }
            }
            preg_match_all("/'code' => '([a-z]+(?:_[a-z]+)+)'/", $source, $codes);
            preg_match_all("/new Refusal\\('([a-z]+(?:_[a-z]+)+)'/", $source, $refusals);
            foreach ([...$codes[1], ...$refusals[1]] as $reason) {
                $found[$reason][] = $file->getFilename();
            }
        }

        self::assertArrayHasKey('too_many_cells', $found, 'the engine\'s own codes are found');
        self::assertArrayHasKey('invalid_iban', $found, 'the domain\'s rules are found');
        self::assertGreaterThan(34, \count($found), 'the import refusals are found');
        $untranslated = [];
        foreach ($found as $reason => $where) {
            if (!\array_key_exists($reason, $translated)) {
                $untranslated[] = $reason.' in '.implode(', ', array_unique($where));
            }
        }
        self::assertSame([], $untranslated);
    }

    /**
     * What an import points out about a row it takes, a note, reaches the report by its code alone: each has its text
     * in every language the import page speaks, or the person reads the key.
     */
    public function testEveryNoteAnImportWritesHasItsTextInEveryLanguage(): void
    {
        $root = \dirname(__DIR__, 2);
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$root/src", \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            \assert($file instanceof \SplFileInfo);
            preg_match_all("/->note\\([^,]+, (?:[^;]*?\\? )?'([a-z]+(?:_[a-z]+)+)'(?: : '([a-z]+(?:_[a-z]+)+)')?/", (string) file_get_contents($file->getPathname()), $notes);
            foreach ([...$notes[1], ...$notes[2]] as $code) {
                if ('' !== $code) {
                    $found[$code] = $file->getFilename();
                }
            }
        }

        self::assertArrayHasKey('name_shared', $found, 'a note chosen between two is found');
        self::assertArrayHasKey('no_taxes', $found, 'a product created without a tax is pointed out');
        $missing = [];
        foreach (glob(\dirname($root).'/web/public/i18n/import/*.json') ?: [] as $part) {
            $texts = json_decode((string) file_get_contents($part), true, 512, \JSON_THROW_ON_ERROR);
            self::assertIsArray($texts);
            $notes = \is_array($texts['import'] ?? null) && \is_array($texts['import']['notes'] ?? null) ? $texts['import']['notes'] : [];
            foreach ($found as $code => $where) {
                if (!\is_string($notes[$code] ?? null) || '' === $notes[$code]) {
                    $missing[] = \sprintf('%s in %s: no text in %s', $code, $where, basename($part));
                }
            }
        }

        self::assertSame([], $missing);
    }

    /**
     * A settings save refuses a key with a reason its field is told in: every refusal a declared setting can answer has
     * its text, in the screens' file or in the two parts the settings screens open, in every language,
     * and every placeholder of that text among the refusal's parameters.
     */
    public function testEveryRefusalASettingCanAnswerIsTranslated(): void
    {
        self::bootKernel();
        $catalog = static::getContainer()->get(SettingCatalog::class);
        $wrong = [];
        $refusals = 0;
        foreach (['fr', 'en', 'ar'] as $language) {
            // The settings screens open the form refusals beside their own: a bound or a phone is said in the words every form shares.
            $translated = self::translated($language, self::SETTINGS_REFUSALS, self::FORM_REFUSALS);
            // What a save refuses a key with beyond its value: a level it is not kept at, a key named twice.
            foreach (['level_refused', 'invalid_value'] as $ofTheSave) {
                if (!\is_string($translated[$ofTheSave] ?? null)) {
                    $wrong[] = \sprintf('a save: no %s text for %s', $language, $ofTheSave);
                }
            }
            // A setting's rule refuses what its value alone cannot say (whether the installation may take it now).
            $answers = \array_map(static fn (GovernsSetting $rule): array => [$rule->key(), $rule->refusals()], self::settingRules());
            foreach (SettingChain::cases() as $chain) {
                foreach ($catalog->ofChain($chain) as $definition) {
                    $answers[] = [$definition->key, $definition->refusals()];
                }
            }
            foreach ($answers as [$key, $answered]) {
                foreach ($answered as $refusal) {
                    ++$refusals;
                    $said = $translated[$refusal->reason] ?? null;
                    if (!\is_string($said) || '' === $said) {
                        $wrong[] = \sprintf('%s: no %s text for %s', $key, $language, $refusal->reason);
                        continue;
                    }
                    preg_match_all('/\{\{\s*(\w+)\s*\}\}/', $said, $named);
                    foreach (array_diff($named[1], array_keys($refusal->params)) as $unfilled) {
                        $wrong[] = \sprintf('%s: its %s text for %s names {{%s}}, which the refusal does not send', $key, $language, $refusal->reason, $unfilled);
                    }
                }
            }
        }

        self::assertGreaterThan(300, $refusals, 'the declared settings are found');
        self::assertNotSame([], self::settingRules(), 'the settings\' rules are found');
        self::assertSame([], $wrong);
    }

    /**
     * Every setting's rule the application holds, found by its source naming the port, as the engine collects them.
     *
     * @return list<GovernsSetting>
     */
    private static function settingRules(): array
    {
        $root = \dirname(__DIR__, 2).'/src';
        $rules = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            \assert($file instanceof \SplFileInfo);
            $source = (string) file_get_contents($file->getPathname());
            if (1 !== preg_match('/^final readonly class \w+ implements [^{]*\bGovernsSetting\b/m', $source)) {
                continue;
            }
            $class = 'App\\'.str_replace('/', '\\', substr($file->getPathname(), \strlen($root) + 1, -4));
            $rule = static::getContainer()->get($class);
            self::assertInstanceOf(GovernsSetting::class, $rule, $class);
            $rules[] = $rule;
        }

        return $rules;
    }

    /** The texts the settings screens open before saying a settings refusal, beside the screens' own file. */
    private const string SETTINGS_REFUSALS = 'settings-refusals';

    /**
     * The Factur-X dialog says a refusal by its code under `invoices.factur_x.refused` and each gap under `.gaps`: a
     * reason or gap the contract lists without its words would show the person the key itself.
     */
    public function testEveryFacturXReasonAndGapIsWordedInEachLanguage(): void
    {
        $unworded = [];
        foreach (['fr', 'en', 'ar'] as $language) {
            $texts = json_decode((string) file_get_contents(\dirname(__DIR__, 3).'/web/public/i18n/'.$language.'.json'), true, 512, \JSON_THROW_ON_ERROR);
            self::assertIsArray($texts);
            $invoices = $texts['invoices'] ?? null;
            self::assertIsArray($invoices, $language);
            $facturX = $invoices['factur_x'] ?? null;
            self::assertIsArray($facturX, $language);
            foreach (['refused' => FacturXRefused::REASONS, 'gaps' => FacturXRefused::GAPS] as $group => $codes) {
                $words = $facturX[$group] ?? [];
                self::assertIsArray($words, "$language $group");
                foreach ($codes as $code) {
                    if (!\is_string($words[$code] ?? null) || '' === trim($words[$code])) {
                        $unworded[] = "$language: invoices.factur_x.$group.$code";
                    }
                }
            }
        }

        self::assertContains(FacturXRefused::PDF_NOT_CONFORMANT, FacturXRefused::REASONS);
        self::assertSame([], $unworded);
    }

    /**
     * A part of the installation that did not do its work (the PDF renderer, a file to prepare) is said in its own words
     * in every language, never as the server out of reach: the screen tells the two apart by this reason alone.
     */
    public function testEveryReasonAnUnavailablePartGivesIsWordedInEachLanguage(): void
    {
        $reasons = array_values((new \ReflectionClass(Unavailable::class))->getConstants());
        self::assertContains(Unavailable::RENDERER, $reasons);
        $unworded = [];
        foreach (['fr', 'en', 'ar'] as $language) {
            $translated = self::translated($language, self::FORM_REFUSALS);
            foreach ($reasons as $reason) {
                self::assertIsString($reason);
                if (!\is_string($translated[$reason] ?? null) || '' === trim($translated[$reason])) {
                    $unworded[] = "$language: $reason";
                }
            }
        }
        self::assertSame([], $unworded);
    }

    /** The texts a form's adapter opens when a save comes back refused on its fields (`FORM_REFUSAL_TEXTS`). */
    private const string FORM_REFUSALS = 'form-refusals';

    /** @return array<mixed> the screens' texts for a refusal, by reason, with those of the texts parts named over them */
    private static function translated(string $language = 'fr', string ...$parts): array
    {
        $translated = self::rejections(\dirname(__DIR__, 3).'/web/public/i18n/'.$language.'.json');
        foreach ($parts as $part) {
            $translated = [...$translated, ...self::rejections(\dirname(__DIR__, 3).'/web/public/i18n/'.$part.'/'.$language.'.json')];
        }

        return $translated;
    }

    /** @return array<mixed> */
    private static function rejections(string $file): array
    {
        $texts = json_decode((string) file_get_contents($file), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($texts, $file);
        self::assertIsArray($texts['import'] ?? null);
        $translated = $texts['import']['rejections'] ?? null;
        self::assertIsArray($translated);

        return $translated;
    }

    /**
     * @param array<Constraint> $constraints
     *
     * @return list<Constraint>
     */
    private static function flattened(array $constraints): array
    {
        $flat = [];
        foreach ($constraints as $constraint) {
            $flat[] = $constraint;
            if ($constraint instanceof Composite) {
                $flat = [...$flat, ...self::flattened($constraint->getNestedConstraints())];
            }
        }

        return $flat;
    }
}
