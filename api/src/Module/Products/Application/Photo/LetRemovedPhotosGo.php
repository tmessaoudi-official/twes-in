<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Products\Application\Photo;

use App\Audit\Application\AuditEntry;
use App\Audit\Application\AuditTrail;
use App\Audit\Application\DeclaresAuditActions;
use App\Audit\Domain\ValueObject\AuditScope;
use App\Audit\Domain\ValueObject\Recorded;
use App\Files\Application\DeleteLeftBytes;
use App\Files\Application\Files;
use App\Module\Products\Application\ManageProducts;
use App\Module\Products\Domain\Repository\ProductPhotoRepository;
use App\Module\Products\Domain\ValueObject\PhotoSize;
use App\Shared\Application\Pass\OldestFirst;
use App\Shared\Application\Pass\PassFailures;
use App\Shared\Application\Transactions;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Uid\Uuid;

/**
 * Lets a removed product photo go once it has been out of the gallery for the time the operator keeps one
 * (app.products.removed_photos_kept_for): its row goes, then its three files, which stop counting in what the company keeps, and it
 * can no longer be put back. With no time set, the shipped default, a removed photo is kept as long as its product is.
 * Each photo in a transaction of its own, so one that fails keeps none of the others waiting; running it again lets
 * nothing go twice.
 */
final readonly class LetRemovedPhotosGo implements DeclaresAuditActions
{
    public const string LET_GO = 'product.photo_let_go';
    /** Photos let go per pass, those that fail aside: the next pass, an hour later, takes the rest. */
    private const int BATCH = 200;

    public function __construct(
        private ProductPhotoRepository $photos,
        private Files $files,
        private DeleteLeftBytes $bytes,
        private PassFailures $failures,
        private AuditTrail $audit,
        private Transactions $transactions,
        private ClockInterface $clock,
        #[Autowire(param: 'app.products.removed_photos_kept_for')]
        private ?string $keptFor,
    ) {
    }

    /** @return int how many photos it let go */
    public function handle(): int
    {
        if (null === $this->keptFor) {
            return 0;
        }
        $before = $this->clock->now()->sub(new \DateInterval($this->keptFor));
        $letGo = 0;
        OldestFirst::upTo(
            self::BATCH,
            fn (int $limit, int $past): array => $this->photos->removedBefore($before, $limit, $past),
            /** @param array{company: Uuid, product: Uuid, id: Uuid} $photo */
            function (array $photo) use ($before, &$letGo): bool {
                ['company' => $company, 'product' => $product, 'id' => $id] = $photo;
                try {
                    $keys = $this->letGo($company, $product, $id, $before);
                } catch (\Throwable $failure) {
                    $this->failures->letGo($failure, 'The removed photo {photo} of {company} could not go: {reason}', ['photo' => $id->toRfc4122(), 'company' => $company->toRfc4122()]);

                    return false;
                }
                if (null !== $keys) {
                    // The bytes once their records are gone for good: bytes without a record are only unused.
                    $this->bytes->under($keys);
                    ++$letGo;
                }

                return true;
            },
        );

        return $letGo;
    }

    /** @return list<string>|null where the bytes of its files are; null when it is not to go any more */
    private function letGo(Uuid $company, Uuid $product, Uuid $id, \DateTimeImmutable $before): ?array
    {
        return $this->transactions->run(function () use ($company, $product, $id, $before): ?array {
            // The product's row first, as a restore holds it: a restore waiting on it then finds the photo gone.
            $this->photos->lockProduct($product);
            $photo = $this->photos->lockedRemoved($company, $id);
            $removedAt = $photo?->getRemovedAt();
            // Put back, or removed again later, since the list was read.
            if (null === $photo || null === $removedAt || $removedAt >= $before) {
                return null;
            }
            $files = \array_map(static fn (PhotoSize $size): Uuid => $photo->file($size)->getId(), PhotoSize::cases());
            $productId = $photo->getProduct()->getId();
            $this->photos->delete($photo);
            $this->audit->record(new AuditEntry(ManageProducts::ENTITY_TYPE, $productId, self::LET_GO, null, ['fields' => ['photos']], $company));

            // The photo's own three files: each upload stores its own, and no other row names them.
            return $this->files->forget($company, $files);
        });
    }

    public function auditActions(): array
    {
        return [
            self::LET_GO => new Recorded(ManageProducts::ENTITY_TYPE, AuditScope::Company),
        ];
    }
}
