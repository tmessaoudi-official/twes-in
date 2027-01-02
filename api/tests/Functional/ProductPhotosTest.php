<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Audit\Application\AuditTrail;
use App\Files\Application\DeleteLeftBytes;
use App\Files\Application\Files;
use App\Files\Application\FileStorage;
use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Domain\Repository\UnitRepository;
use App\Module\Products\Application\Photo\LetRemovedPhotosGo;
use App\Module\Products\Application\Photo\ProductPhotoSettings;
use App\Module\Products\Domain\Repository\ProductPhotoRepository;
use App\Records\Application\RecordsUndoSettings;
use App\Settings\Application\ChangeSettings;
use App\Settings\Application\SettingContext;
use App\Settings\Domain\Model\Setting;
use App\Settings\Domain\ValueObject\SettingAddress;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Shared\Application\ListLimits;
use App\Shared\Application\Pass\PassFailures;
use App\Shared\Application\Transactions;
use App\Tenancy\Domain\Model\Company;
use App\Tests\Support\MakesPictures;
use App\Tests\Support\RefusedFlush;
use App\Tests\Support\StorageDeletingNothing;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

/**
 * docs/SPEC.md § 7, 2026-10-08 23:02: a product has a gallery of photos with one marked main, put in order, each
 * kept as sent with two copies the server cuts; every limit is a parameter, and the photos count in what the company
 * keeps.
 */
final class ProductPhotosTest extends ApiTestCase
{
    use MakesPictures;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Acme');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
    }

    public function testTheFirstPhotoIsMainAndTheProductSaysWhichItIs(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        $product = $this->aProduct();

        $first = $this->added($product, self::jpeg(1200, 800));
        $second = $this->added($product, self::jpeg(600, 600));

        $this->getJson($this->photos($product));
        self::assertResponseIsSuccessful();
        $gallery = $this->jsonList();
        self::assertSame([$first, $second], \array_map(fn (array $row): string => $this->stringAt($row, 'id'), $gallery));
        self::assertSame([true, false], \array_map(fn (array $row): bool => $this->boolAt($row, 'main'), $gallery));
        self::assertSame([1200, 800, 'image/jpeg'], [$gallery[0]['width'], $gallery[0]['height'], $gallery[0]['mime']]);

        $this->getJson($this->products().'/'.$product);
        self::assertSame($first, $this->stringAt($this->json(), 'mainPhotoId'));
        $this->getJson($this->products());
        self::assertSame($first, $this->stringAt($this->jsonList()[0], 'mainPhotoId'), 'the list names each row\'s main photo');
    }

    public function testTheProductOptionsSayTheLimitsBeforeAPhotoIsSent(): void
    {
        $this->signedIn(['product.read']);

        $this->getJson('/api/companies/'.$this->company->getId()->toRfc4122().'/product-options');

        self::assertResponseIsSuccessful();
        self::assertSame([6, 5242880], [$this->json()['photosPerProduct'] ?? null, $this->json()['photoMaxBytes'] ?? null]);
    }

    public function testAProductWithoutPhotosSaysNone(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        $product = $this->aProduct();

        $this->getJson($this->products().'/'.$product);

        self::assertNull($this->json()['mainPhotoId'] ?? null);
    }

    public function testTheServerCutsTwoCopiesAndKeepsTheOriginalAsSent(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        $product = $this->aProduct();
        $sent = self::jpeg(1200, 800);
        $photo = $this->added($product, $sent);

        $this->getJson($this->photos($product)."/$photo/content?size=small");
        self::assertResponseIsSuccessful();
        self::assertSame('image/webp', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertSame([160, 107], self::sizeOf((string) $this->client->getResponse()->getContent()));
        self::assertSame('nosniff', $this->client->getResponse()->headers->get('X-Content-Type-Options'));
        $cached = $this->client->getResponse()->headers;
        self::assertSame('31536000', $cached->getCacheControlDirective('max-age'), 'the operator\'s year, as shipped');
        self::assertTrue($cached->hasCacheControlDirective('private') && $cached->hasCacheControlDirective('immutable'));

        $this->getJson($this->photos($product)."/$photo/content?size=large");
        self::assertSame([960, 640], self::sizeOf((string) $this->client->getResponse()->getContent()));

        $this->getJson($this->photos($product)."/$photo/content?size=original");
        self::assertSame('image/jpeg', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertSame($sent, $this->client->getResponse()->getContent());

        $this->getJson($this->photos($product)."/$photo/content?size=huge");
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testTheOriginalKeepsWhatItsCameraWroteByDefault(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        $product = $this->aProduct();
        $sent = self::jpegFullOfMetadata(400, 200);
        $photo = $this->added($product, $sent);

        $this->getJson($this->photos($product)."/$photo/content?size=original");

        self::assertSame($sent, $this->client->getResponse()->getContent(), 'as sent, as before the setting existed');
    }

    public function testACompanyMayKeepItsPhotosWithoutWhatTheCameraWroteAboutThem(): void
    {
        $this->stripsMetadata();
        $this->signedIn(['product.read', 'product.write']);
        $product = $this->aProduct();
        $photo = $this->added($product, self::jpegFullOfMetadata(400, 200, orientation: 6));
        $png = $this->added($product, self::pngFullOfMetadata(40, 20));

        $this->getJson($this->photos($product)."/$photo/content?size=original");
        $original = (string) $this->client->getResponse()->getContent();
        self::assertSame('image/jpeg', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertSame([], self::metadataWordsIn($original), 'no place, no XMP, no IPTC, no comment, no thumbnail');
        $this->getJson($this->photos($product)."/$png/content?size=original");
        self::assertSame([], self::metadataWordsIn((string) $this->client->getResponse()->getContent()));

        $this->getJson($this->photos($product));
        self::assertSame([200, 400], [$this->jsonList()[0]['width'], $this->jsonList()[0]['height']], 'still upright');
        $this->getJson($this->photos($product)."/$photo/content?size=small");
        self::assertSame([80, 160], self::sizeOf((string) $this->client->getResponse()->getContent()));
        $kept = $this->em()->getConnection()->fetchOne('SELECT f.size FROM product_photo p JOIN file f ON f.id = p.original_file_id WHERE p.id = ?', [$photo]);
        self::assertEquals(\strlen($original), $kept, 'what the company keeps counts the original as kept');
    }

    public function testAPhotoThatCannotBeReadToItsEndIsRefusedOnlyWhereItsMetadataIsLeftOut(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        $product = $this->aProduct();
        // A JPEG cut before its end marker: its header reads, its scan never ends.
        $cut = substr(self::jpeg(40, 20), 0, -2);
        $this->added($product, $cut);

        $this->stripsMetadata();
        $this->uploadFile($this->photos($product), 'photo.jpg', $cut);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => 'file', 'reason' => 'unreadable', 'params' => []]], $this->refusals());
    }

    public function testAPhoneHeldSidewaysGivesAnUprightPhoto(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        $product = $this->aProduct();
        $photo = $this->added($product, self::jpeg(400, 200, orientation: 6));

        $this->getJson($this->photos($product));
        self::assertSame([200, 400], [$this->jsonList()[0]['width'], $this->jsonList()[0]['height']]);
        $this->getJson($this->photos($product)."/$photo/content?size=small");
        self::assertSame([80, 160], self::sizeOf((string) $this->client->getResponse()->getContent()));
    }

    public function testMarkingAnotherPhotoMainMovesNothing(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        $product = $this->aProduct();
        $first = $this->added($product, self::jpeg(40, 40));
        $second = $this->added($product, self::jpeg(40, 40));

        $this->postJson($this->photos($product)."/$second/main", null);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        $this->getJson($this->photos($product));
        self::assertSame([$first => false, $second => true], $this->mainByPhoto());
        $this->getJson($this->products().'/'.$product);
        self::assertSame($second, $this->stringAt($this->json(), 'mainPhotoId'));
    }

    public function testPhotosArePutInOrderAndAnOrderNamingOtherPhotosIsRefused(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        $product = $this->aProduct();
        $first = $this->added($product, self::jpeg(40, 40));
        $second = $this->added($product, self::jpeg(40, 40));
        $third = $this->added($product, self::jpeg(40, 40));

        $this->postJson($this->photos($product).'/order', ['photoIds' => [$third, $first, $second]]);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        $this->getJson($this->photos($product));
        self::assertSame([$third => false, $first => true, $second => false], $this->mainByPhoto(), 'the order changed and the main photo did not');

        foreach ([
            'one left out' => [$third, $first],
            'one twice' => [$third, $first, $first],
            'one that is not there' => [$third, $first, $second, '0192f3b4-1c2d-7e8f-9a0b-1c2d3e4f5a6b'],
        ] as $why => $ids) {
            $this->postJson($this->photos($product).'/order', ['photoIds' => $ids]);
            self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, $why);
        }

        // As many as a merge may bring are read; past the operator's limit the order is refused before anything is looked up.
        $most = static::getContainer()->getParameter('app.list_limits')[ListLimits::PRODUCT_PHOTOS];
        $ids = \array_map(static fn (): string => Uuid::v7()->toRfc4122(), range(1, $most));
        $this->postJson($this->photos($product).'/order', ['photoIds' => $ids]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        $this->postJson($this->photos($product).'/order', ['photoIds' => [...$ids, $first]]);
        self::assertSame([['propertyPath' => 'photoIds', 'reason' => 'too_many_entries', 'params' => []]], $this->refusals());
    }

    public function testRemovingTheMainPhotoMakesTheNextMainAndPuttingItBackUndoesIt(): void
    {
        $this->signedIn(['company.read', 'product.read', 'product.write']);
        $product = $this->aProduct();
        $first = $this->added($product, self::jpeg(40, 40));
        $second = $this->added($product, self::jpeg(40, 40));

        $this->sendJson('DELETE', $this->photos($product)."/$first");
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        $this->getJson('/api/companies/'.$this->company->getId()->toRfc4122().'/removed-files');
        $bin = $this->jsonList();
        self::assertSame(
            [['id' => $first, 'kind' => 'product_photo', 'name' => 'photo.jpg', 'parentId' => $product, 'parentLabel' => 'Perceuse', 'restorePath' => $this->photos($product)."/$first/restore"]],
            \array_map(static fn (array $row): array => array_intersect_key($row, array_flip(['id', 'kind', 'name', 'parentId', 'parentLabel', 'restorePath'])), $bin),
            'the bin names it under its product and puts it back where the gallery does',
        );
        $company = $this->em()->find(Company::class, $this->company->getId()) ?? self::fail('the company vanished');
        static::getContainer()->get(ChangeSettings::class)->change(new SettingContext($company), RecordsUndoSettings::UNDOABLE_FOR, SettingLevel::Company, 1, null);
        $this->getJson('/api/companies/'.$this->company->getId()->toRfc4122().'/removed-files');
        self::assertSame($bin, $this->jsonList(), 'until the moment it was offered when removed, whatever the window is since');
        $this->getJson($this->photos($product));
        self::assertSame([$second => true], $this->mainByPhoto());
        $this->getJson($this->photos($product)."/$first/content?size=small");
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'a removed photo is shown nowhere');

        $this->postJson($this->photos($product)."/$first/restore", null);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        $this->getJson($this->photos($product));
        self::assertSame([$first => true, $second => false], $this->mainByPhoto(), 'back where it was, main again');
    }

    /** The release before, started again on this schema, writes the removal alone: the next one has its own window. */
    public function testAPhotoTheReleaseBeforeTookOffAgainDoesNotKeepTheTimeOfItsFirstRemoval(): void
    {
        $this->signedIn(['company.read', 'product.read', 'product.write']);
        $product = $this->aProduct();
        $photo = $this->added($product, self::jpeg(40, 40));
        $this->sendJson('DELETE', $this->photos($product)."/$photo");
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        foreach ([null, self::apiNow('+20 hours')] as $removedAt) {
            $this->em()->getConnection()->executeStatement('UPDATE product_photo SET removed_at = ? WHERE id = ?', [$removedAt, $photo]);
        }

        $this->getJson('/api/companies/'.$this->company->getId()->toRfc4122().'/removed-files');

        self::assertSame([self::heldNow()->modify('+44 hours')->getTimestamp()], \array_map(fn (array $row): int => new \DateTimeImmutable($this->stringAt($row, 'effectiveAt'))->getTimestamp(), $this->jsonList()));
    }

    public function testAProductHoldsAtMostSixPhotosAndARemovedOneLeavesItsPlace(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        $product = $this->aProduct();
        $photos = [];
        for ($i = 0; $i < 6; ++$i) {
            $photos[] = $this->added($product, self::jpeg(20, 20));
        }

        $this->uploadFile($this->photos($product), 'seventh.jpg', self::jpeg(20, 20));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => 'file', 'reason' => 'too_many_photos', 'params' => ['max' => 6]]], $this->refusals());

        $this->sendJson('DELETE', $this->photos($product).'/'.$photos[0]);
        $this->added($product, self::jpeg(20, 20));

        $this->postJson($this->photos($product).'/'.$photos[0].'/restore', null);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'the gallery filled up meanwhile');
        self::assertSame([['propertyPath' => '', 'reason' => 'too_many_photos', 'params' => ['max' => 6]]], $this->refusals(), 'said on the whole request: a restore sends no file');
    }

    public function testOnlyARasterPictureIsKept(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        $product = $this->aProduct();

        foreach ([
            'a vector file, which can carry a script' => ['photo.png', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'not_a_picture'],
            'a PDF' => ['photo.jpg', "%PDF-1.4\n1 0 obj<<>>endobj", 'not_a_picture'],
            'a GIF' => ['photo.gif', self::gif(), 'not_a_picture'],
            'bytes that are no picture' => ['photo.jpg', 'not a picture at all', 'not_a_picture'],
            'an empty file' => ['photo.jpg', '', 'empty'],
        ] as $why => [$name, $bytes, $code]) {
            $this->uploadFile($this->photos($product), $name, $bytes);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $why);
            self::assertSame($code, $this->refusalOf('file')[0], $why);
        }
        $this->uploadFile($this->photos($product), 'photo.jpg', self::jpeg(20, 20), 'document');
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'no part named file');
        self::assertSame([['propertyPath' => 'file', 'reason' => 'value_required', 'params' => []]], $this->refusals(), 'no part named file');
        $this->getJson($this->photos($product));
        self::assertSame([], $this->jsonList(), 'a refused file leaves no photo');
    }

    public function testAPhotoTooLargeInBytesOrInPixelsIsRefusedBeforeItIsDecoded(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        $product = $this->aProduct();

        $this->uploadFile($this->photos($product), 'big.jpg', self::jpeg(20, 20).str_repeat("\0", 5 * 1024 * 1024));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => 'file', 'reason' => 'too_large', 'params' => ['maxBytes' => 5242880]]], $this->refusals());

        $this->uploadFile($this->photos($product), 'bomb.png', self::pngClaiming(20000, 20000));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => 'file', 'reason' => 'too_many_pixels', 'params' => ['maxMegapixels' => 16]]], $this->refusals());
    }

    public function testPhotosCountInWhatTheCompanyKeeps(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        $product = $this->aProduct();
        $files = static::getContainer()->get(Files::class);
        $before = $files->bytesUsed($this->company);
        $sent = self::jpeg(1200, 800);

        $this->added($product, $sent);

        $kept = $this->em()->getConnection()->fetchOne('SELECT SUM(f.size) FROM product_photo p JOIN file f ON f.id IN (p.original_file_id, p.small_file_id, p.large_file_id)');
        self::assertIsNumeric($kept);
        $kept = (int) $kept;
        self::assertGreaterThan(\strlen($sent), $kept, 'the original and both copies');
        self::assertSame($before + $kept, $files->bytesUsed($this->company));
    }

    /** Today's way, the shipped default: a removed photo stays restorable however long ago it was removed. */
    public function testARemovedPhotoIsKeptWithoutLimitByDefault(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        $product = $this->aProduct();
        $photo = $this->added($product, self::jpeg(40, 40));
        $this->sendJson('DELETE', $this->photos($product)."/$photo");
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        $this->moveClock('+400 days');
        self::assertSame(0, static::getContainer()->get(LetRemovedPhotosGo::class)->handle());

        // A session started on a clock this far ahead is past its own age: the case's clock goes back to put it back.
        $this->clockBack();
        $this->login('clerk@twes.local', 'password-1234');
        $this->postJson($this->photos($product)."/$photo/restore", null);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
    }

    /**
     * The operator may let a removed photo go once it has been out of the gallery long enough (app.products.removed_photos_kept_for):
     * its three files go with it and stop counting in what the company keeps, and it can no longer be put back.
     */
    public function testARemovedPhotoGoesWithItsFilesOnceTheOperatorsTimeHasPassed(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        $product = $this->aProduct();
        $files = static::getContainer()->get(Files::class);
        $before = $files->bytesUsed($this->company);
        $kept = $this->added($product, self::jpeg(40, 40));
        $gone = $this->added($product, self::jpeg(40, 40));
        $keptBytes = $files->bytesUsed($this->company);
        $this->sendJson('DELETE', $this->photos($product)."/$gone");
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        $letGo = $this->letGoAfterADay();

        $this->moveClock('+23 hours');
        self::assertSame(0, $letGo->handle(), 'not before its time');
        $this->moveClock('+25 hours');
        self::assertSame(1, $letGo->handle());
        self::assertSame(0, $letGo->handle(), 'nothing twice');

        $this->em()->clear();
        self::assertLessThan($keptBytes, $files->bytesUsed($this->company));
        self::assertGreaterThan($before, $files->bytesUsed($this->company), 'the photo kept still counts');
        $this->clockBack();
        $this->login('clerk@twes.local', 'password-1234');
        $this->postJson($this->photos($product)."/$gone/restore", null);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->getJson($this->photos($product));
        self::assertSame([$kept => true], $this->mainByPhoto());
        self::assertEquals(1, $this->em()->getConnection()->fetchOne("SELECT COUNT(*) FROM audit_log WHERE action = 'product.photo_let_go'"));
    }

    /** One photo that fails waits for the next pass and keeps none of the others waiting, bytes the storage keeps included. */
    public function testAPhotoThatCannotGoKeepsNoneOfTheOthersWaiting(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        $product = $this->aProduct();
        foreach ([1, 2, 3] as $_) {
            $photo = $this->added($product, self::jpeg(40, 40));
            $this->sendJson('DELETE', $this->photos($product)."/$photo");
            self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        }
        $this->client->getKernel()->shutdown();
        $this->client->getKernel()->boot();
        $storage = new StorageDeletingNothing();
        static::getContainer()->set(FileStorage::class, $storage);
        $letGo = $this->letGoAfterADay();
        $this->moveClock('+25 hours');

        $waiting = static::getContainer()->get(ProductPhotoRepository::class);
        self::assertEquals(\array_slice($waiting->removedBefore(self::heldNow(), 3), 1), $waiting->removedBefore(self::heldNow(), 3, past: 1), 'read past the one refused');
        self::assertSame(2, RefusedFlush::ofTheFirst(LetRemovedPhotosGo::LET_GO)->during($this->em(), static fn (): int => $letGo->handle()));
        self::assertCount(6, $storage->asked, 'three files each, tried after their rows had gone');
        self::assertSame(1, $letGo->handle(), 'the one refused goes at the next pass');
    }

    public function testEachChangeIsOnRecordOnTheProduct(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        $product = $this->aProduct();
        $first = $this->added($product, self::jpeg(20, 20));
        $second = $this->added($product, self::jpeg(20, 20));
        $this->postJson($this->photos($product)."/$second/main", null);
        $this->postJson($this->photos($product).'/order', ['photoIds' => [$second, $first]]);
        $this->sendJson('DELETE', $this->photos($product)."/$first");
        $this->postJson($this->photos($product)."/$first/restore", null);

        $actions = $this->em()->getConnection()->fetchFirstColumn("SELECT action FROM audit_log WHERE entity_type = 'product' AND entity_id = ? AND action LIKE 'product.%photo%'", [$product]);
        sort($actions);
        self::assertSame(['product.main_photo_changed', 'product.photo_added', 'product.photo_added', 'product.photo_removed', 'product.photo_restored', 'product.photos_reordered'], $actions);
    }

    public function testAReaderSeesPhotosAndChangesNone(): void
    {
        $this->createUser('reader@twes.local', 'password-1234', $this->company, ['product.read'], 'reader');
        $this->signedIn(['product.read', 'product.write']);
        $product = $this->aProduct();
        $photo = $this->added($product, self::jpeg(20, 20));
        $this->login('reader@twes.local', 'password-1234');

        $this->getJson($this->photos($product));
        self::assertCount(1, $this->jsonList());
        $this->getJson($this->photos($product)."/$photo/content?size=small");
        self::assertResponseIsSuccessful();

        $this->uploadFile($this->photos($product), 'photo.jpg', self::jpeg(20, 20));
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->sendJson('DELETE', $this->photos($product)."/$photo");
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->postJson($this->photos($product)."/$photo/main", null);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->postJson($this->photos($product).'/order', ['photoIds' => [$photo]]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testAnotherCompanysPhotosAreNotFound(): void
    {
        $other = $this->createCompany('Other');
        static::getContainer()->get(ProvisionCompany::class)->handle($other);
        $this->createUser('stranger@twes.local', 'password-1234', $other, ['product.read', 'product.write'], 'stranger');
        $this->signedIn(['product.read', 'product.write']);
        $product = $this->aProduct();
        $photo = $this->added($product, self::jpeg(20, 20));
        $this->login('stranger@twes.local', 'password-1234');
        $theirs = '/api/companies/'.$other->getId()->toRfc4122()."/products/$product/photos";

        $this->getJson($this->photos($product));
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->getJson("$theirs/$photo/content?size=original");
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'their product path does not reach our product');
        $this->uploadFile($theirs, 'photo.jpg', self::jpeg(20, 20));
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testTheMainPhotoShowsWhereverTheProductIsPickedOrScanned(): void
    {
        $this->signedIn(['product.read', 'product.write', 'invoice.read', 'delivery_note.read', 'quote.read']);
        $product = $this->aProduct();
        $this->sendJson('PUT', $this->products()."/$product/barcodes", ['version' => $this->storedVersion('product', $product), 'barcodes' => [['role' => 'unit', 'code' => '3017620422003', 'quantity' => 1]]]);
        self::assertResponseIsSuccessful();
        $company = '/api/companies/'.$this->company->getId()->toRfc4122();
        $pickers = ["$company/invoice-options/products", "$company/delivery-note-options/products", "$company/quote-options/products"];

        foreach ($pickers as $picker) {
            $this->getJson("$picker?ids[]=$product");
            self::assertResponseIsSuccessful($picker);
            self::assertArrayHasKey('mainPhotoId', $this->jsonList()[0], $picker);
            self::assertNull($this->jsonList()[0]['mainPhotoId'], "$picker: no photo yet");
        }

        $first = $this->added($product, self::jpeg(40, 40));
        $second = $this->added($product, self::jpeg(40, 40));
        $this->postJson($this->photos($product)."/$second/main", null);

        foreach ($pickers as $picker) {
            $this->getJson("$picker?q=Perceuse");
            self::assertSame($second, $this->stringAt($this->jsonList()[0], 'mainPhotoId'), "$picker, by words");
            $this->getJson("$picker?ids[]=$product");
            self::assertSame($second, $this->stringAt($this->jsonList()[0], 'mainPhotoId'), "$picker, by id");
        }
        $this->getJson("$company/product-scan?code=3017620422003");
        self::assertResponseIsSuccessful();
        self::assertSame($second, $this->stringAt($this->json(), 'mainPhotoId'), 'the scan card');
        self::assertNotSame($first, $second);
    }

    public function testTheLockedCustomerScreenReadsTheMainPhotoAndNothingElseOfTheGallery(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        $product = $this->aProduct();
        $main = $this->added($product, self::jpeg(1200, 800));
        $other = $this->added($product, self::jpeg(40, 40));
        $screen = '/api/companies/'.$this->company->getId()->toRfc4122().'/customer-screen';

        $this->getJson("$screen/products?q=Perceuse");
        self::assertResponseIsSuccessful();
        $items = $this->arrayAt($this->json(), 'items');
        self::assertIsArray($items[0]);
        self::assertSame($main, $items[0]['photoId'] ?? null, 'the screen is told which photo to show');

        $this->postJson("$screen/lock", null);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        $this->getJson("$screen/products/$product/photos/$main?size=small");
        self::assertResponseIsSuccessful('the locked screen reads the main photo');
        self::assertSame('image/webp', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertSame([160, 107], self::sizeOf((string) $this->client->getResponse()->getContent()));
        self::assertSame('nosniff', $this->client->getResponse()->headers->get('X-Content-Type-Options'));
        $this->getJson("$screen/products/$product/photos/$main");
        self::assertSame([960, 640], self::sizeOf((string) $this->client->getResponse()->getContent()), 'the large copy by default');

        $this->getJson("$screen/products/$product/photos/$main?size=original");
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'never the original as sent');
        $this->getJson("$screen/products/$product/photos/$other?size=small");
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'never another photo of the gallery');
        $this->getJson($this->photos($product)."/$main/content?size=small");
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN, 'the gallery itself stays the clerk\'s');
    }

    public function testASignedOutCallerGetsNothing(): void
    {
        $this->getJson('/api/companies/'.$this->company->getId()->toRfc4122().'/products/0192f3b4-1c2d-7e8f-9a0b-1c2d3e4f5a6b/photos');

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    /** The pass as an installation keeping a removed photo a day runs it. */
    private function letGoAfterADay(): LetRemovedPhotosGo
    {
        return new LetRemovedPhotosGo(
            static::getContainer()->get(ProductPhotoRepository::class),
            static::getContainer()->get(Files::class),
            static::getContainer()->get(DeleteLeftBytes::class),
            static::getContainer()->get(PassFailures::class),
            static::getContainer()->get(AuditTrail::class),
            static::getContainer()->get(Transactions::class),
            static::getContainer()->get(ClockInterface::class),
            'PT24H',
        );
    }

    private function added(string $product, string $bytes): string
    {
        $this->uploadFile($this->photos($product), 'photo.jpg', $bytes);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->stringAt($this->json(), 'id');
    }

    /** @return array<string, bool> whether each photo of the gallery is main, in the gallery's order */
    private function mainByPhoto(): array
    {
        $main = [];
        foreach ($this->jsonList() as $row) {
            $main[$this->stringAt($row, 'id')] = $this->boolAt($row, 'main');
        }

        return $main;
    }

    private function stripsMetadata(): void
    {
        $company = $this->em()->find(Company::class, $this->company->getId()) ?? $this->company;
        $this->em()->persist(new Setting(SettingAddress::company($company), ProductPhotoSettings::STRIP_METADATA, true, self::heldNow()));
        $this->em()->flush();
    }

    private function aProduct(): string
    {
        $unit = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $this->company->getId());
        self::assertNotNull($unit);
        $this->postJson($this->products(), [
            'reference' => 'ART-'.bin2hex(random_bytes(3)), 'name' => 'Perceuse', 'description' => null, 'kind' => 'goods',
            'unitId' => $unit->getId()->toRfc4122(), 'unitPriceNet' => '10', 'costPrice' => null, 'categoryId' => null,
            'defaultTaxComponentIds' => [], 'customFields' => [], 'isActive' => true,
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->stringAt($this->json(), 'id');
    }

    /** @param list<string> $permissions */
    private function signedIn(array $permissions): void
    {
        $this->createUser('clerk@twes.local', 'password-1234', $this->company, $permissions, 'clerk');
        $this->login('clerk@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
    }

    private function products(): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122().'/products';
    }

    private function photos(string $product): string
    {
        return $this->products()."/$product/photos";
    }
}
