<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency;

use App\Module\Products\Application\Photo\ProductPhotos;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tenancy\Domain\Model\Company;
use App\Tests\Concurrency\Support\Outcome;
use App\Tests\Concurrency\Support\Race;
use App\Tests\Concurrency\Support\SaleRaceTestCase;
use App\Tests\Concurrency\Support\Steps\RestoreOrLetGoPhoto;
use App\Tests\Support\MakesPictures;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Uid\Uuid;

/**
 * A removed product photo put back while the hourly pass lets it go: both hold the product's row first, so the one that
 * comes second reads what the first left. Put back first, the pass finds it in the gallery and keeps it; let go first,
 * the restore finds nothing and says so. Never a restore answering done on a photo that is gone: removing the product's
 * lock from `LetRemovedPhotosGo` lets the restore read the photo before the pass's delete commits, write over a row
 * that is gone, and answer done (the sabotage of this test).
 */
final class PhotoRaceTest extends SaleRaceTestCase
{
    use MakesPictures;

    protected function saleWithoutStock(): string
    {
        return 'allow';
    }

    protected function onHand(): string
    {
        return '1';
    }

    /** @return iterable<string, array{string, string, int, bool}> */
    public static function orders(): iterable
    {
        yield 'put back first' => ['restore', 'restored', 0, true];
        yield 'let go first' => ['sweep', 'not_found', 1, false];
    }

    #[DataProvider('orders')]
    public function testARemovedPhotoPutBackWhileItIsLetGoIsEitherKeptOrSaidGone(string $first, string $restore, int $letGo, bool $kept): void
    {
        $photo = $this->removedPhoto();

        $outcomes = Race::run(RestoreOrLetGoPhoto::class, 2, [
            'company' => $this->company->getId()->toRfc4122(), 'product' => $this->productId, 'photo' => $photo,
            'first' => $first, 'lingerMs' => 600, 'signal' => random_int(1, 2_147_483_647),
        ]);

        $described = implode("\n", \array_map(static fn (Outcome $outcome): string => $outcome->describe(), $outcomes));
        foreach ($outcomes as $outcome) {
            self::assertSame(Outcome::OK, $outcome->kind, $described);
        }
        [$restored, $passed] = 'restore' === $first ? [$outcomes[0], $outcomes[1]] : [$outcomes[1], $outcomes[0]];
        self::assertSame($restore, $restored->value, "the restore\n$described");
        self::assertSame($letGo, $passed->value, "the pass\n$described");
        $row = $this->em()->getConnection()->fetchAssociative('SELECT removed_at FROM product_photo WHERE id = ?', [$photo]);
        self::assertSame($kept, false !== $row, 'the photo is there exactly when the restore said it was put back');
        if (false !== $row) {
            self::assertNull($row['removed_at'], 'and back in the gallery');
        }
    }

    /** A photo of the race's product, removed a day ago, as the hourly pass would let it go. */
    private function removedPhoto(): string
    {
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        $photos = static::getContainer()->get(ProductPhotos::class);
        $photo = $photos->add($company, Uuid::fromString($this->productId), 'perceuse.jpg', self::jpeg(64, 48), null)->getId()->toRfc4122();
        $photos->remove($company, Uuid::fromString($this->productId), Uuid::fromString($photo), null);
        $this->em()->getConnection()->executeStatement('UPDATE product_photo SET removed_at = ? WHERE id = ?', [self::apiNow('-1 day'), $photo]);
        self::assertSame(1, Rows::int($this->em()->getConnection()->fetchOne('SELECT count(*) FROM product_photo WHERE id = ? AND removed_at IS NOT NULL', [$photo])));

        return $photo;
    }
}
