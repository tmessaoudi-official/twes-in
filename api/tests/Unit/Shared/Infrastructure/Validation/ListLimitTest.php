<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Validation;

use App\Shared\Application\ListLimits;
use App\Shared\Infrastructure\Validation\ListLimit;
use App\Shared\Infrastructure\Validation\ListLimitValidator;
use App\Shared\Infrastructure\Validation\ParameterListLimits;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\ConstraintValidatorFactory;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Component\Yaml\Yaml;

/**
 * A list a request hands in holds at most what the operator's parameter says (`app.list_limits`), so one request cannot
 * make a worker build and price ten thousand lines: refused under its own reason, the most it holds in the message.
 */
final class ListLimitTest extends TestCase
{
    public function testAListUpToItsLimitPassesAndOneMoreIsRefused(): void
    {
        $validator = $this->validator(['document.lines' => 3]);

        self::assertCount(0, $validator->validate([1, 2, 3], new ListLimit(ListLimits::DOCUMENT_LINES)));

        $violations = $validator->validate([1, 2, 3, 4], new ListLimit(ListLimits::DOCUMENT_LINES));
        self::assertCount(1, $violations);
        self::assertSame(['reason' => 'too_many_entries'], $violations->get(0)->getConstraint()?->payload);
        self::assertSame(ListLimit::TOO_MANY, $violations->get(0)->getCode());
        self::assertStringContainsString('at most 3', (string) $violations->get(0)->getMessage());
    }

    /** What is no list is left to the constraint that says what the property takes (`Type('list')`). */
    public function testWhatIsNoListIsLeftToItsTypeConstraint(): void
    {
        $validator = $this->validator(['document.lines' => 1]);

        self::assertCount(0, $validator->validate(null, new ListLimit(ListLimits::DOCUMENT_LINES)));
        self::assertCount(0, $validator->validate('a, b', new ListLimit(ListLimits::DOCUMENT_LINES)));
    }

    /** A limit the parameter does not name is a mistake in the code, not a request to refuse. */
    public function testALimitTheParameterDoesNotNameFailsLoudly(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('document.lines');

        (new ParameterListLimits([]))->most(ListLimits::DOCUMENT_LINES);
    }

    public function testALimitBelowOneIsRefusedAtStart(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('app.list_limits gives document.lines a limit of 0: it holds at least 1.');

        new ParameterListLimits(['document.lines' => 0]);
    }

    /** The web asks for records by id in questions of a hundred, so the operator cannot set the limit below them. */
    public function testTheLookupLimitIsRefusedBelowTheWebsQuestionsAtStart(): void
    {
        self::assertSame(100, (new ParameterListLimits([ListLimits::LOOKUP_IDS => 100]))->most(ListLimits::LOOKUP_IDS));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('app.list_limits gives lookup.ids a limit of 99: it holds at least 100.');

        new ParameterListLimits([ListLimits::LOOKUP_IDS => 99]);
    }

    /** The floor is the size of the web's questions, which it splits every lookup by id into. */
    public function testTheFloorIsTheWebsQuestionSize(): void
    {
        $file = (string) file_get_contents(\dirname(__DIR__, 6).'/web/src/app/shared/form/pick-api.ts');
        if (1 !== preg_match('/^export const IDS_PER_QUESTION = (\d+);$/m', $file, $found)) {
            self::fail('pick-api.ts declares no IDS_PER_QUESTION.');
        }

        self::assertSame(ParameterListLimits::FLOORS[ListLimits::LOOKUP_IDS], (int) $found[1]);
    }

    /** Every list family the code names is one the operator's `app.list_limits` ships a limit for, and no other. */
    public function testEveryListFamilyIsShippedWithALimit(): void
    {
        $file = Yaml::parseFile(\dirname(__DIR__, 5).'/config/services.yaml', Yaml::PARSE_CONSTANT | Yaml::PARSE_CUSTOM_TAGS);
        self::assertIsArray($file);
        self::assertIsArray($file['parameters'] ?? null);
        self::assertIsArray($file['parameters']['app.list_limits'] ?? null);
        $shipped = $file['parameters']['app.list_limits'];

        $families = array_values((new \ReflectionClass(ListLimits::class))->getConstants());
        sort($families);
        $names = array_keys($shipped);
        sort($names);
        self::assertSame($families, $names);
        foreach ($shipped as $list => $most) {
            self::assertIsInt($most, $list);
            self::assertGreaterThanOrEqual(ParameterListLimits::FLOORS[$list] ?? 1, $most, $list);
        }
    }

    /**
     * The tests run every family at a limit no other family has, the shipped families exactly, so a resource bound to the
     * wrong family is refused at another count than its own test sends.
     */
    public function testTheTestsGiveEveryFamilyALimitOfItsOwn(): void
    {
        $file = Yaml::parseFile(\dirname(__DIR__, 5).'/config/services.yaml', Yaml::PARSE_CONSTANT | Yaml::PARSE_CUSTOM_TAGS);
        self::assertIsArray($file);
        $test = $file['when@test'] ?? null;
        self::assertIsArray($test);
        $parameters = $test['parameters'] ?? null;
        self::assertIsArray($parameters);
        $written = $parameters['app.list_limits'] ?? null;
        self::assertIsArray($written);
        $tested = [];
        foreach ($written as $list => $most) {
            self::assertIsInt($most, (string) $list);
            $tested[(string) $list] = $most;
        }

        $families = array_values((new \ReflectionClass(ListLimits::class))->getConstants());
        sort($families);
        $names = array_keys($tested);
        sort($names);
        self::assertSame($families, $names);
        self::assertSame(array_values($tested), array_values(array_unique($tested)), 'two families share a limit in the tests');
        foreach ($tested as $list => $most) {
            self::assertGreaterThanOrEqual(ParameterListLimits::FLOORS[$list] ?? 1, $most, $list);
        }
    }

    /** The lists row 83 found unbounded each carry a limit now, or the reason they need none. */
    public function testNoWrittenListIsLeftNotBoundedYet(): void
    {
        $left = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(\dirname(__DIR__, 5).'/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && 'php' === $file->getExtension() && str_contains((string) file_get_contents($file->getPathname()), 'count: not bounded yet')) {
                $left[] = $file->getFilename();
            }
        }

        self::assertSame([], $left);
    }

    /**
     * A selection an action takes is refused below one and past its limit alike, said with the limit, so the list says
     * how many it takes rather than « could not be done ».
     */
    public function testASelectionIsSaidWithItsLimitBelowOneAndPastIt(): void
    {
        $validator = $this->validator([ListLimits::SELECTION => 120]);
        $selection = new ListLimit(ListLimits::SELECTION, reason: 'selection_count', least: 1);

        self::assertCount(0, $validator->validate(range(1, 120), $selection));
        foreach (['none' => [], 'one past' => range(0, 120)] as $case => $asked) {
            $violations = $validator->validate($asked, $selection);
            self::assertCount(1, $violations, $case);
            self::assertSame(['reason' => 'selection_count', 'params' => ['max' => 120]], $violations->get(0)->getConstraint()?->payload, $case);
        }
        self::assertSame(['reason' => 'selection_count'], $selection->payload, 'the constraint itself stays as declared, its limit read at each request');
    }

    /**
     * A list selects within one page, so a selection's limit is never set below the API's largest page: the floor is
     * that page's size, read where the API declares it.
     */
    public function testTheSelectionFloorIsTheLargestPage(): void
    {
        $file = Yaml::parseFile(\dirname(__DIR__, 5).'/config/packages/api_platform.yaml');
        self::assertIsArray($file);
        self::assertIsArray($file['api_platform'] ?? null);
        self::assertIsArray($file['api_platform']['defaults'] ?? null);
        $largest = $file['api_platform']['defaults']['pagination_maximum_items_per_page'] ?? null;
        self::assertIsInt($largest);

        self::assertSame($largest, ParameterListLimits::FLOORS[ListLimits::SELECTION]);
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(\sprintf('app.list_limits gives bulk.selection a limit of %d: it holds at least %d.', $largest - 1, $largest));
        new ParameterListLimits([ListLimits::SELECTION => $largest - 1]);
    }

    /** @param array<string, int> $limits */
    private function validator(array $limits): ValidatorInterface
    {
        $factory = new ConstraintValidatorFactory([ListLimitValidator::class => new ListLimitValidator(new ParameterListLimits($limits))]);

        return Validation::createValidatorBuilder()->setConstraintValidatorFactory($factory)->getValidator();
    }
}
