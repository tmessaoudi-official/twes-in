<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Module\Vendors\Domain\Model\Vendor;
use App\Module\Vendors\Domain\ValueObject\VendorProfile;
use App\Records\Application\RecordsUndoSettings;
use App\Records\Application\RemovedFiles\ReadRemovedFiles;
use App\Records\Application\RemovedFiles\RemovedFile;
use App\Settings\Application\ChangeSettings;
use App\Settings\Application\SettingContext;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Tenancy\Domain\Model\Company;
use App\Tests\Unit\Files\Application\AttachmentsTest;
use Symfony\Component\HttpFoundation\Response;

/**
 * A file taken off a record waits in « Récemment supprimés » for the company's undo window, as a deleted record does, and
 * goes back from there through its record's own restore: one place to find what was taken off, whichever record held it.
 */
final class RemovedFilesTest extends ApiTestCase
{
    private Company $company;
    private Vendor $vendor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Acme');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        $this->vendor = Vendor::create($this->company, 'FRN-0001', new VendorProfile('Sotumag', paymentTermsDays: 30), self::heldNow());
        $this->em()->persist($this->vendor);
        $this->em()->flush();
    }

    public function testAFileTakenOffWaitsInTheBinUntilPutBackOrUntilTheWindowEnds(): void
    {
        $this->signedIn('buyer@twes.local', ['expense.read', 'expense.write']);
        [$expenseId, $receiptId] = $this->expenseWithReceipt();

        $this->getJson($this->companyPath().'/removed-files');
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->jsonList(), 'nothing taken off yet');

        $this->sendJson('DELETE', $this->expensePath($expenseId).'/attachments/'.$receiptId);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        $this->getJson($this->companyPath().'/removed-files');
        self::assertResponseIsSuccessful();
        $files = $this->jsonList();
        self::assertCount(1, $files);
        $file = $files[0];
        self::assertSame(
            ['id' => $receiptId, 'kind' => 'expense_attachment', 'name' => 'recu.pdf', 'parentId' => $expenseId, 'parentLabel' => 'F-2026-118', 'restorePath' => $this->expensePath($expenseId).'/attachments/'.$receiptId.'/restore'],
            array_intersect_key($file, array_flip(['id', 'kind', 'name', 'parentId', 'parentLabel', 'restorePath'])),
        );
        self::assertIsString($file['removedAt']);
        self::assertIsString($file['effectiveAt']);
        self::assertGreaterThan(new \DateTimeImmutable($file['removedAt']), new \DateTimeImmutable($file['effectiveAt']), 'it stays as long as the company keeps a delete');

        $this->postJson($this->stringAt($file, 'restorePath'), null);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT, 'the address the bin names puts it back');
        $this->getJson($this->companyPath().'/removed-files');
        self::assertSame([], $this->jsonList(), 'a file put back leaves the bin');

        $this->sendJson('DELETE', $this->expensePath($expenseId).'/attachments/'.$receiptId);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        $this->getJson($this->companyPath().'/removed-files');
        self::assertCount(1, $this->jsonList(), 'taken off again, it is offered again');
        self::assertSame([], $this->pendingAfter('+25 hours'), 'once the window has passed it is no longer offered');
    }

    /** The time offered when it was taken off is kept with it, as a delete's is: a window changed since moves neither end. */
    public function testAWindowChangedSinceMovesNoFileAlreadyTakenOff(): void
    {
        $this->signedIn('buyer@twes.local', ['expense.read', 'expense.write']);
        [$expenseId, $receiptId] = $this->expenseWithReceipt();
        $this->sendJson('DELETE', $this->expensePath($expenseId).'/attachments/'.$receiptId);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        $this->getJson($this->companyPath().'/removed-files');
        $before = $this->jsonList();

        $this->undoableFor(1);

        $this->getJson($this->companyPath().'/removed-files');
        self::assertSame($before, $this->jsonList());
        self::assertCount(1, $this->pendingAfter('+23 hours'), 'offered for the day it was told');
        self::assertCount(0, $this->pendingAfter('+25 hours'));

        // Taken off under the hour, then the day set back: it keeps its hour.
        $this->postJson($this->expensePath($expenseId).'/attachments/'.$receiptId.'/restore', null);
        $this->sendJson('DELETE', $this->expensePath($expenseId).'/attachments/'.$receiptId);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        $this->undoableFor(24);
        self::assertCount(0, $this->pendingAfter('+2 hours'));
    }

    /** A file taken off before its time was kept with it reads the company's window, as it did. */
    public function testAFileTakenOffBeforeItsTimeWasKeptReadsTheCompanysWindow(): void
    {
        $this->signedIn('buyer@twes.local', ['expense.read', 'expense.write']);
        [$expenseId, $receiptId] = $this->expenseWithReceipt();
        $this->sendJson('DELETE', $this->expensePath($expenseId).'/attachments/'.$receiptId);
        $this->em()->getConnection()->executeStatement('UPDATE attachment SET undoable_until = NULL WHERE id = ?', [$receiptId]);

        self::assertCount(1, $this->pendingAfter('+23 hours'));
        self::assertCount(0, $this->pendingAfter('+25 hours'));
    }

    /** The release before, started again on this schema, writes the removal alone: the next one has its own window. */
    public function testAFileTheReleaseBeforeTookOffAgainDoesNotKeepTheTimeOfItsFirstRemoval(): void
    {
        $this->signedIn('buyer@twes.local', ['expense.read', 'expense.write']);
        [$expenseId, $receiptId] = $this->expenseWithReceipt();
        $this->sendJson('DELETE', $this->expensePath($expenseId).'/attachments/'.$receiptId);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        foreach ([null, self::apiNow('+20 hours')] as $removedAt) {
            $this->em()->getConnection()->executeStatement('UPDATE attachment SET removed_at = ? WHERE id = ?', [$removedAt, $receiptId]);
        }

        self::assertCount(1, $this->pendingAfter('+40 hours'));
        self::assertCount(0, $this->pendingAfter('+45 hours'));
    }

    public function testTheBinShowsAFileOnlyToWhoeverMayPutItBack(): void
    {
        $this->signedIn('buyer@twes.local', ['expense.read', 'expense.write']);
        [$expenseId, $receiptId] = $this->expenseWithReceipt();
        $this->sendJson('DELETE', $this->expensePath($expenseId).'/attachments/'.$receiptId);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        $this->signedIn('reader@twes.local', ['expense.read']);
        $this->getJson($this->companyPath().'/removed-files');
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->jsonList(), 'a reader who may not attach does not see what was taken off');
    }

    public function testAFileOfARecordDeletedGoesBackWithItsRecordNotOnItsOwn(): void
    {
        $this->signedIn('buyer@twes.local', ['expense.read', 'expense.write', 'expense.remove']);
        [$expenseId, $receiptId] = $this->expenseWithReceipt();
        $this->sendJson('DELETE', $this->expensePath($expenseId).'/attachments/'.$receiptId);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        $this->postJson($this->companyPath().'/record-removals', ['subject' => 'expense', 'ids' => [$expenseId]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $this->getJson($this->companyPath().'/removed-files');
        self::assertSame([], $this->jsonList(), 'the draft is in the bin, and its receipt with it');
    }

    /**
     * Read by the bin's own reader: a day later the session has lapsed as well.
     *
     * @return list<RemovedFile>
     */
    private function pendingAfter(string $shift): array
    {
        $this->em()->clear();
        $read = static::getContainer()->get(ReadRemovedFiles::class);
        $company = $this->em()->find(Company::class, $this->company->getId()) ?? self::fail('the company vanished');
        $this->moveClock($shift);
        try {
            return $read->pending($company, $read->owners());
        } finally {
            $this->clockBack();
        }
    }

    private function undoableFor(int $hours): void
    {
        $company = $this->em()->find(Company::class, $this->company->getId()) ?? self::fail('the company vanished');
        static::getContainer()->get(ChangeSettings::class)->change(new SettingContext($company), RecordsUndoSettings::UNDOABLE_FOR, SettingLevel::Company, $hours, null);
    }

    /** @return array{string, string} the draft expense and the receipt attached to it */
    private function expenseWithReceipt(): array
    {
        $tax = $this->em()->getConnection()->fetchOne('SELECT id FROM tax_component WHERE company_id = ? AND code = ?', [$this->company->getId()->toRfc4122(), 'TVA19']);
        self::assertIsString($tax);
        $this->postJson($this->companyPath().'/expenses', [
            'date' => '2026-09-10',
            'reference' => 'F-2026-118',
            'description' => 'Gasoil septembre',
            'vendorId' => $this->vendor->getId()->toRfc4122(),
            'categoryId' => null,
            'lines' => [['amountNet' => '100.005', 'taxComponentIds' => [$tax]]],
            'notes' => null,
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $expenseId = $this->stringAt($this->json(), 'id');
        $this->uploadFile($this->expensePath($expenseId).'/attachments', 'recu.pdf', AttachmentsTest::PDF);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return [$expenseId, $this->stringAt($this->json(), 'id')];
    }

    /** @param list<string> $permissions */
    private function signedIn(string $email, array $permissions): void
    {
        // Found again: a request in between reboots the kernel, and the company it held is no longer managed.
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        $this->createUser($email, 'password-1234', $company, ['company.read', ...$permissions], (string) strstr($email, '@', true));
        $this->login($email, 'password-1234');
        self::assertResponseIsSuccessful();
    }

    private function expensePath(string $expenseId): string
    {
        return $this->companyPath().'/expenses/'.$expenseId;
    }

    private function companyPath(): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122();
    }
}
