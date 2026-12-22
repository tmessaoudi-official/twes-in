<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Application;

use App\Module\DeliveryNotes\Domain\ValueObject\DeliveredQuantity;
use App\Module\Inventory\Application\Location\ManageStockLocations;
use App\Module\Inventory\Application\Returns\GoodsReturned;
use App\Module\Inventory\Application\StockSettings\StockPlaceSettings;
use App\Module\Inventory\Domain\Exception\InvalidStockMovement;
use App\Module\Inventory\Domain\Model\ProductHomeLocation;
use App\Module\Inventory\Domain\Model\StockLocation;
use App\Module\Inventory\Domain\Model\StockLot;
use App\Module\Inventory\Domain\Model\StockMovement;
use App\Module\Inventory\Domain\Repository\ProductHomeLocationRepository;
use App\Module\Inventory\Domain\Repository\StockLotRepository;
use App\Module\Inventory\Domain\Repository\StockMovementRepository;
use App\Module\Inventory\Domain\ValueObject\LotOnHand;
use App\Module\Inventory\Domain\ValueObject\LotPicking;
use App\Module\Inventory\Domain\ValueObject\StockLocationKind;
use App\Module\Inventory\Domain\ValueObject\StockMovementKind;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\Repository\ProductRepository;
use App\Module\Products\Domain\ValueObject\ProductTracking;
use App\ModuleRegistry\Application\ModuleStates;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\SettingContext;
use App\Shared\Application\LiveChange;
use App\Shared\Application\LiveChanges;
use App\Shared\Application\ShortSales\LineInAnotherUnit;
use App\Shared\Application\ShortSales\LinesRefused;
use App\Shared\Application\ShortSales\RefusedLine;
use App\Shared\Application\ShortSales\ShortLine;
use App\Shared\Application\ShortSales\SoldLine;
use App\Shared\Application\Transactions;
use App\Tenancy\Domain\Model\Establishment;
use App\Tenancy\Domain\Repository\EstablishmentRepository;
use BcMath\Number;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * What a delivery note does to stock (the goods leave with validation). A validated note
 * takes each product it delivers out of the places the product lives in at its establishment, the main home first and
 * then the next in order, then the default location (or that first, stock.exit_order), never more than a place holds
 * while another still holds goods and what none holds going on the main place (or the default location,
 * stock.shortage_place), while the company has inventory on and keeps stock of that product; a
 * product with no home leaves from the default location alone. A line counted in another unit than its product moves
 * nothing and is said, because no unit converts into another. A product tracked by lot or serial number leaves from its lots, the first
 * to expire first, and never from an expired lot nobody released; what no lot in date holds is said and not moved
 *. A cancelled note returns exactly what its validation took out, to the lots it
 * took it from, whatever the tracking or the module say since. Both are idempotent: an event handled twice moves
 * nothing the second time. An invoice's own product lines, those no delivery note handed over, leave through the same
 * path under their own source, which is why one class holds both.
 */
final readonly class MoveStockForDeliveryNotes
{
    public const string MODULE = 'inventory';

    public function __construct(
        private StockMovementRepository $movements,
        private ManageStockLocations $locations,
        private EstablishmentRepository $establishments,
        private ProductRepository $products,
        private KeepStock $stock,
        private ModuleStates $modules,
        private Transactions $transactions,
        private ClockInterface $clock,
        private ProductHomeLocationRepository $homes,
        private StockLotRepository $lots,
        private LiveChanges $liveChanges,
        private CancelledDeliveryNotes $cancelledNotes,
        private ReadSetting $settings,
        private ?RaiseStockAlerts $alerts = null,
    ) {
    }

    /**
     * @param list<DeliveredQuantity> $lines
     *
     * @return list<string> why a line of a product whose stock is kept moved nothing
     */
    public function validated(Uuid $deliveryNoteId, Uuid $companyId, Uuid $establishmentId, array $lines): array
    {
        return $this->takeOut(StockMovement::SOURCE_DELIVERY_NOTE, $deliveryNoteId, $companyId, $establishmentId, $lines);
    }

    /**
     * What an issued invoice sold that no delivery note handed over leaves the same way a delivery does, once, and for
     * the same reasons a line may move nothing.
     *
     * @param list<DeliveredQuantity> $lines
     *
     * @return list<string> why a line of a product whose stock is kept moved nothing
     */
    public function invoiced(Uuid $invoiceId, Uuid $companyId, Uuid $establishmentId, array $lines): array
    {
        return $this->takeOut(StockMovement::SOURCE_INVOICE, $invoiceId, $companyId, $establishmentId, $lines);
    }

    /**
     * A sale taken out inside its document's own transaction (SaleStock::takeOut), where its rule refuses or asks confirmed a
     * sale beyond the stock: `$refuse` is handed what the lines take short, read again once every place they leave from is
     * locked, and throws to refuse the sale before anything is written. What is written then is what the move after the
     * commit would write; that move finds it and takes nothing more, so what it left out is answered here to be told. When
     * it wrote nothing, the move after the commit takes it all again and tells it: nothing is answered, nothing told twice.
     * Where the company refuses a named lot that cannot hand over what its line says (stock.named_lot_unavailable), that is
     * read under the same locks and the whole sale refused, its lines named; another lot is never taken in its place.
     *
     * @param list<SoldLine>                         $lines
     * @param (\Closure(list<ShortLine>): void)|null $refuse none where the rule lets any sale through
     *
     * @return list<string> why a line of a product whose stock is kept moved nothing
     *
     * @throws LinesRefused when a named lot is refused
     */
    public function soldUnderLocks(string $sourceType, Uuid $sourceId, Uuid $companyId, Uuid $establishmentId, array $lines, ?\Closure $refuse, bool $refuseNamedLots = false): array
    {
        // The sold lines go in as they are, so a refusal names each by its index on the document.
        $skipped = $this->takeOut($sourceType, $sourceId, $companyId, $establishmentId, $lines, null === $refuse ? null : fn () => $refuse($this->shortOf($companyId, $establishmentId, $lines)), $refuseNamedLots);

        // Nothing written: the move after the commit runs again, finds the same lines in no lot and says so itself.
        return [] === $this->movements->ofSource($sourceType, $sourceId, $companyId) ? [] : $skipped;
    }

    /**
     * @param list<DeliveredQuantity|SoldLine> $lines
     * @param (\Closure(): void)|null          $underLocks      run once the places are locked, before anything is written
     * @param bool                             $refuseNamedLots a named lot short or expired refuses the sale rather than be said
     *
     * @return list<string>
     *
     * @throws LinesRefused
     */
    private function takeOut(string $sourceType, Uuid $sourceId, Uuid $companyId, Uuid $establishmentId, array $lines, ?\Closure $underLocks = null, bool $refuseNamedLots = false): array
    {
        if (!$this->modules->isEnabled($companyId, self::MODULE) || [] !== $this->movements->ofSource($sourceType, $sourceId, $companyId)) {
            return [];
        }
        // A note cancelled before this move ran takes nothing out, nor says a line was left out: asked again under the locks.
        if ($this->cancelledNote($sourceType, $sourceId, $companyId)) {
            return [];
        }

        [$out, $skipped] = $this->grouped($companyId, $lines);
        if ([] === $out) {
            return $skipped;
        }
        $establishment = $this->establishments->ofIdInCompany($establishmentId, $companyId);
        if (null === $establishment) {
            return [...$skipped, 'its establishment is not one of its company\'s, so it moved no stock'];
        }

        $now = $this->clock->now();
        // Named lots go first, in the note's order, so the first-to-expire pick cannot take the stock a line named; locks
        // are taken product by product in a fixed order all the same.
        $named = array_filter($out, static fn (string $key): bool => str_contains($key, "\0"), \ARRAY_FILTER_USE_KEY);
        $unnamed = array_diff_key($out, $named);
        ksort($unnamed);
        $out = [...$named, ...$unnamed];
        // The company's day decides which lots have expired: a lot used by today still leaves today, wherever the server is.
        $today = $now->setTimezone(new \DateTimeZone($establishment->getCompany()->getTimezone()));

        return $this->transactions->run(function () use ($establishment, $companyId, $out, $sourceType, $sourceId, $now, $today, $skipped, $underLocks, $refuseNamedLots): array {
            $default = $this->locations->defaultOf($establishment);
            $products = [];
            foreach ($out as [$product]) {
                $products[$product->getId()->toRfc4122()] = $product;
            }
            ksort($products);
            [$places, $shortAt] = $this->placesOf($products, $establishment, $companyId, $default);
            // Every place a product may leave from is locked, in one fixed order, before anything is read at any of them.
            $locks = [];
            foreach ($products as $productId => $product) {
                foreach ($places[$productId] as $place) {
                    $locks[$productId.' '.$place->getId()->toRfc4122()] = [$product->getId(), $place->getId()];
                }
            }
            ksort($locks);
            foreach ($locks as [$lockedProduct, $lockedPlace]) {
                $this->movements->lockStockOf($lockedProduct, $lockedPlace);
            }
            // Asked again under the locks: another run of the same document that held them first has moved the stock.
            if ([] !== $this->movements->ofSource($sourceType, $sourceId, $companyId)) {
                return [];
            }
            // A note cancelled before this move ran: its cancellation's move found nothing taken, so nothing may leave now,
            // whichever of the two ran first.
            if ($this->cancelledNote($sourceType, $sourceId, $companyId)) {
                return [];
            }
            if (null !== $underLocks) {
                $underLocks();
            }
            // One movement a product, place and lot, however many lines end there: the unique source key holds each once.
            $leaving = [];
            $leave = static function (Product $product, StockLocation $place, Number $quantity, ?StockLot $lot) use (&$leaving): void {
                $key = $product->getId()->toRfc4122().' '.$place->getId()->toRfc4122().' '.($lot?->getId()->toRfc4122() ?? '-');
                $leaving[$key] = [$product, $place, ($leaving[$key][2] ?? new Number('0.000'))->add($quantity), $lot];
            };
            $taking = [];
            $refused = [];
            foreach ($out as [$product, $quantity, $named, $index]) {
                $list = $places[$product->getId()->toRfc4122()];
                $counted = $shortAt[$product->getId()->toRfc4122()]->getCode();
                if (ProductTracking::None === $product->getTracking()) {
                    foreach (self::shared($this->movements, $product, $list, $quantity, $shortAt[$product->getId()->toRfc4122()]) as [$place, $leaves]) {
                        $leave($product, $place, $leaves, null);
                    }
                    continue;
                }
                // Read after the lock, as a count reads: what is picked is what no other delivery is taking. What an
                // earlier group of this note took is not on hand any more, though it is not saved yet. Each place is
                // read in the order of the homes, so the main home empties before the next is touched.
                $short = $quantity->value;
                $first = null;
                foreach ($list as $place) {
                    if (1 !== new Number($short)->compare(0)) {
                        break;
                    }
                    $onHand = self::less($this->movements->lotsAt($product->getId(), $place->getId()), $taking, $place);
                    $first ??= $onHand;
                    $picked = null === $named
                        ? LotPicking::firstExpiring($onHand, $short, $today)
                        : LotPicking::named($onHand, $named, $short, $today);
                    foreach ($picked->taken as [$lot, $taken]) {
                        $leave($product, $place, new Number($taken), $lot);
                        $key = $lot->getId()->toRfc4122().' '.$place->getId()->toRfc4122();
                        $taking[$key] = ($taking[$key] ?? new Number(0))->add($taken);
                    }
                    $short = $picked->short;
                }
                if (1 === new Number($short)->compare(0) && null !== $named && $refuseNamedLots) {
                    $refused[] = self::namedRefused($index, $short, $product, $named, $counted, LotPicking::find($first ?? [], $named), $today);
                } elseif (1 === new Number($short)->compare(0)) {
                    $skipped[] = null === $named
                        ? \sprintf('%s of %s was in no lot in date at %s, so it moved no stock: receive it under its lot, or release an expired one', $short, $product->getReference(), $counted)
                        : self::namedShort($short, $product->getReference(), $named, $counted, LotPicking::find($first ?? [], $named), $today);
                }
            }
            // Refused, nothing of the sale is written, and its transaction rolls back with this one.
            if ([] !== $refused) {
                throw new LinesRefused($refused);
            }
            if ([] !== $leaving) {
                $written = array_values(array_map(static fn (array $out): StockMovement => self::leaving($sourceType, $out[0], $out[1], $out[2]->value, $sourceId, $now, $out[3]), $leaving));
                $this->movements->save(...$written);
                $this->told('stock.sold', $companyId, ...$written);
                $this->alerts?->raise($written);
            }

            return $skipped;
        });
    }

    /**
     * Each product the lines would take more of than the places it leaves from hold, as the move itself would share it
     * out: short where a movement it would write leaves its place below zero, which is what « Sorties sans stock » lists
     * afterwards. Only a product kept without lots or serial numbers: those leave from their lots, and what no lot holds
     * is said and never moved. Read without the move's locks where the rule allows any sale; where it refuses or asks, it is
     * read again under them, inside the sale's transaction (soldUnderLocks), so two sales of the last unit cannot both pass.
     *
     * @param list<SoldLine> $lines
     *
     * @return list<ShortLine>
     */
    public function shortOf(Uuid $companyId, Uuid $establishmentId, array $lines): array
    {
        if (!$this->modules->isEnabled($companyId, self::MODULE)) {
            return [];
        }
        [$out] = $this->grouped($companyId, $lines);
        $out = array_filter($out, static fn (array $group): bool => ProductTracking::None === $group[0]->getTracking());
        $establishment = [] === $out ? null : $this->establishments->ofIdInCompany($establishmentId, $companyId);
        if (null === $establishment) {
            return [];
        }
        $products = [];
        foreach ($out as [$product]) {
            $products[$product->getId()->toRfc4122()] = $product;
        }
        [$places, $shortAt] = $this->placesOf($products, $establishment, $companyId, $this->locations->defaultOf($establishment));
        $short = [];
        foreach ($out as [$product, $quantity, , $index]) {
            $list = $places[$product->getId()->toRfc4122()];
            $held = [];
            foreach ($list as $place) {
                $held[$place->getId()->toRfc4122()] = new Number($this->movements->onHand($product->getId(), $place->getId()));
            }
            $below = array_any(
                self::shared($this->movements, $product, $list, $quantity, $shortAt[$product->getId()->toRfc4122()]),
                static fn (array $leaving): bool => -1 === $held[$leaving[0]->getId()->toRfc4122()]->sub($leaving[1])->compare(0),
            );
            if ($below) {
                $onHand = array_reduce($held, static fn (Number $sum, Number $at): Number => $sum->add($at), new Number(0));
                $unit = $product->getUnit();
                $short[] = new ShortLine($index, $product->getId()->toRfc4122(), $product->getReference(), $product->getDetails()->name, $quantity->value, $onHand->value, $unit->getName(), $shortAt[$product->getId()->toRfc4122()]->getId()->toRfc4122());
            }
        }
        usort($short, static fn (ShortLine $a, ShortLine $b): int => $a->index <=> $b->index);

        return $short;
    }

    /**
     * The lines of products whose stock is kept that are counted in another unit than that stock, in the document's
     * order: they move nothing, as no unit converts into another. None while the stock module is off.
     *
     * @param list<SoldLine> $lines
     *
     * @return list<LineInAnotherUnit>
     */
    public function inAnotherUnit(Uuid $companyId, array $lines): array
    {
        if (!$this->modules->isEnabled($companyId, self::MODULE)) {
            return [];
        }
        $found = [];
        foreach ($lines as $line) {
            $product = null === $line->productId ? null : $this->products->ofIdInCompany($line->productId, $companyId)?->standingFor();
            if (null !== $product && $this->stock->tracked($product) && !$product->getUnit()->getId()->equals($line->unitId)) {
                $found[] = new LineInAnotherUnit($line->index, $product->getReference(), $product->getDetails()->name, $product->getUnit()->getName());
            }
        }
        usort($found, static fn (LineInAnotherUnit $a, LineInAnotherUnit $b): int => $a->index <=> $b->index);

        return $found;
    }

    /**
     * The lines' quantities by what leaves together: a product, or a product's named lot, with the first line naming it,
     * and why a line of a product whose stock is kept moves nothing.
     *
     * @param list<DeliveredQuantity|SoldLine> $lines
     *
     * @return array{array<string, array{Product, Number, ?string, int}>, list<string>}
     */
    private function grouped(Uuid $companyId, array $lines): array
    {
        $skipped = [];
        $out = [];
        foreach ($lines as $at => $line) {
            // A document issued for a product merged away since takes the goods from the product kept, which holds them.
            $product = null === $line->productId ? null : $this->products->ofIdInCompany($line->productId, $companyId)?->standingFor();
            if (null === $product || !$this->stock->tracked($product)) {
                continue;
            }
            if (!$product->getUnit()->getId()->equals($line->unitId)) {
                $skipped[] = \sprintf('a line of %s is counted in another unit than its stock, so it moved no stock', $product->getReference());
                continue;
            }
            if (!is_numeric($line->quantity)) {
                $skipped[] = \sprintf('a line of %s has no quantity, so it moved no stock', $product->getReference());
                continue;
            }
            // A named lot is its own group, taken as named; a line naming none joins its product's first-to-expire group.
            $lot = ProductTracking::None === $product->getTracking() ? null : $line->lotCode;
            $key = $product->getId()->toRfc4122().(null === $lot ? '' : "\0".$lot);
            $out[$key] = [$product, ($out[$key][1] ?? new Number(0))->add($line->quantity), $lot, $out[$key][3] ?? ($line instanceof SoldLine ? $line->index : $at)];
        }

        return [$out, $skipped];
    }

    /**
     * The places each product may leave from in this establishment, by the product's id, in the order they empty: its
     * homes in their order, then the default location, which holds what arrived before any home was named, or the default
     * location first where the company says so (stock.exit_order). Beside them, the place what none holds is counted on:
     * the main home, the first of them, or the default location where the company says so (stock.shortage_place). A
     * product with no home leaves from the default location alone, as it always did.
     *
     * @param array<string, Product> $products by id
     *
     * @return array{array<string, non-empty-list<StockLocation>>, array<string, StockLocation>}
     */
    private function placesOf(array $products, Establishment $establishment, Uuid $companyId, StockLocation $default): array
    {
        $establishmentId = $establishment->getId();
        $company = new SettingContext($establishment->getCompany());
        $defaultFirst = StockPlaceSettings::DEFAULT_FIRST === $this->settings->value($company, StockPlaceSettings::EXIT_ORDER);
        $shortOnDefault = StockPlaceSettings::DEFAULT === $this->settings->value($company, StockPlaceSettings::SHORTAGE_PLACE);
        $homes = $this->homes->ofProducts(array_values(array_map(static fn (Product $product): Uuid => $product->getId(), $products)), $companyId);
        $places = [];
        $shortAt = [];
        foreach (array_keys($products) as $productId) {
            // Goods in quarantine wait for a decision: a delivery never takes them, even from a place that is a home.
            $own = array_values(array_filter($homes[$productId] ?? [], static fn (ProductHomeLocation $home): bool => $home->getEstablishment()->getId()->equals($establishmentId)
                && StockLocationKind::Quarantine !== $home->getLocation()->getKind()));
            usort($own, static fn (ProductHomeLocation $a, ProductHomeLocation $b): int => $a->getPosition() <=> $b->getPosition());
            $list = array_map(static fn (ProductHomeLocation $home): StockLocation => $home->getLocation(), $own);
            $shortAt[$productId] = $shortOnDefault ? $default : ($list[0] ?? $default);
            $others = array_values(array_filter($list, static fn (StockLocation $place): bool => !$place->getId()->equals($default->getId())));
            $places[$productId] = $defaultFirst ? [$default, ...$others] : (\count($others) === \count($list) ? [...$list, $default] : ($list ?: [$default]));
        }

        return [$places, $shortAt];
    }

    /**
     * What an untracked product's delivery takes from each place: what each holds, in the order of the places, never
     * more than it holds, until the delivery is covered. What no place holds goes on the place the shortage is counted
     * on with whatever it gave, as one movement, so the shortage shows where the company counts it and not at some shelf
     * nobody chose. A product with one place to leave from asks nothing of the stock: the whole delivery is its.
     *
     * @param non-empty-list<StockLocation> $places
     *
     * @return list<array{StockLocation, Number}>
     */
    private static function shared(StockMovementRepository $movements, Product $product, array $places, Number $quantity, StockLocation $shortAt): array
    {
        if (1 === \count($places)) {
            return [[$places[0], $quantity]];
        }
        $left = $quantity;
        $by = [];
        foreach ($places as $at => $place) {
            if (1 !== $left->compare(0)) {
                break;
            }
            $held = new Number($movements->onHand($product->getId(), $place->getId()));
            if (1 !== $held->compare(0)) {
                continue;
            }
            $take = -1 === $left->compare($held) ? $left : $held;
            $by[$at] = $take;
            $left = $left->sub($take);
        }
        if (1 === $left->compare(0)) {
            $at = array_find_key($places, static fn (StockLocation $place): bool => $place->getId()->equals($shortAt->getId())) ?? 0;
            $by[$at] = ($by[$at] ?? new Number(0))->add($left);
        }
        ksort($by);

        return array_map(static fn (int $at, Number $leaves): array => [$places[$at], $leaves], array_keys($by), $by);
    }

    /** @throws InvalidStockMovement */
    private static function leaving(string $sourceType, Product $product, StockLocation $location, string $quantity, Uuid $sourceId, \DateTimeImmutable $now, ?StockLot $lot = null): StockMovement
    {
        return StockMovement::SOURCE_INVOICE === $sourceType
            ? StockMovement::sale($product, $location, $quantity, $sourceId, $now, $lot)
            : StockMovement::delivery($product, $location, $quantity, $sourceId, $now, $lot);
    }

    /**
     * The lots on hand less what this note already takes from them.
     *
     * @param list<LotOnHand>       $onHand
     * @param array<string, Number> $taking by lot id and place id: a lot kept at two places is two stocks
     *
     * @return list<LotOnHand>
     */
    private static function less(array $onHand, array $taking, StockLocation $place): array
    {
        return array_map(static function (LotOnHand $each) use ($taking, $place): LotOnHand {
            $taken = $taking[$each->lot->getId()->toRfc4122().' '.$place->getId()->toRfc4122()] ?? null;

            return null === $taken ? $each : new LotOnHand($each->lot, new Number('0.000')->add(new Number($each->quantity)->sub($taken))->value);
        }, $onHand);
    }

    /** What a line naming its lot is refused for, where the company refuses it: its lot expired unreleased, or holds less here. */
    private static function namedRefused(int $index, string $short, Product $product, string $code, string $location, ?LotOnHand $found, \DateTimeImmutable $today): RefusedLine
    {
        $named = ['product' => $product->getReference(), 'name' => $product->getDetails()->name, 'lot' => $code];
        if (null !== $found && !$found->lot->deliverableOn($today)) {
            return new RefusedLine($index, 'lotCode', \sprintf('Lot %s of %s is expired and nobody released it.', $code, $product->getReference()), LinesRefused::LOT_EXPIRED, $named);
        }

        return new RefusedLine($index, 'lotCode', \sprintf('Lot %s of %s lacks %s at %s.', $code, $product->getReference(), $short, $location), LinesRefused::LOT_NOT_HERE, [...$named, 'missing' => $short, 'unit' => $product->getUnit()->getName(), 'location' => $location]);
    }

    /** Why what a line named was not all taken: its lot is not at the location, expired unreleased, or holds less. */
    private static function namedShort(string $short, string $reference, string $code, string $location, ?LotOnHand $found, \DateTimeImmutable $today): string
    {
        if (null !== $found && !$found->lot->deliverableOn($today)) {
            return \sprintf('%s of %s lot %s moved no stock: that lot is expired and nobody released it, so release it or name another lot', $short, $reference, $code);
        }

        return \sprintf('%s of %s lot %s was not at %s, so it moved no stock: receive it under that lot, or name the lot handed over', $short, $reference, $code, $location);
    }

    /**
     * What a credit note returns of an invoice's sale goes back to the lots and the location the sale took it from,
     * worth what it left at, once per credit note, and never more than the sale took out less what earlier credit notes
     * of the same invoice already brought back. Run again, a credit note brings back only what it has not yet: handled
     * while only its delivery notes' share had left, it brings back the invoice's own once that sale is moved, as a
     * return of its own (StockMovement::getSourcePart). An invoice built from delivery notes sold what those notes took
     * out, so their movements count as its sale (docs/SPEC.md § 7, audit 2026-10-06 E-5). Like a cancelled note's
     * return, it does not ask whether the module or the product's tracking are still on: the sale is the proof that
     * stock was kept. A line naming no serial number, while a piece of the sale is in stock already and another is still
     * out, does not say which came back: that is left to whoever keeps the stock.
     *
     * @param list<DeliveredQuantity> $lines           the product lines the person marked as returned
     * @param list<Uuid>              $deliveryNoteIds the delivery notes the corrected invoice was built from
     */
    public function returned(Uuid $creditNoteId, Uuid $invoiceId, Uuid $companyId, array $lines, array $deliveryNoteIds = []): GoodsReturned
    {
        if ([] === $lines) {
            return new GoodsReturned([], true);
        }
        $sources = [$this->movements->ofSource(StockMovement::SOURCE_INVOICE, $invoiceId, $companyId)];
        foreach ($deliveryNoteIds as $deliveryNoteId) {
            $sources[] = $this->movements->ofSource(StockMovement::SOURCE_DELIVERY_NOTE, $deliveryNoteId, $companyId);
        }
        $sales = array_values(array_filter(array_merge(...$sources), static fn (StockMovement $movement): bool => StockMovementKind::Out === $movement->getKind()));

        $skipped = [];
        $asked = [];
        foreach ($lines as $line) {
            // Goods coming back for a product merged away since come back to the product kept.
            $product = null === $line->productId ? null : $this->products->ofIdInCompany($line->productId, $companyId)?->standingFor();
            if (null === $product) {
                continue;
            }
            if (!$product->getUnit()->getId()->equals($line->unitId)) {
                $skipped[] = \sprintf('a line of %s is counted in another unit than its stock, so it returned no stock', $product->getReference());
                continue;
            }
            if (!is_numeric($line->quantity)) {
                $skipped[] = \sprintf('a line of %s has no quantity, so it returned no stock', $product->getReference());
                continue;
            }
            $lot = ProductTracking::None === $product->getTracking() ? null : $line->lotCode;
            $key = $product->getId()->toRfc4122().(null === $lot ? '' : "\0".mb_strtolower($lot));
            $asked[$key] = [$product, ($asked[$key][1] ?? new Number(0))->add($line->quantity), $lot];
        }
        // A line that could not be read may still come back once its document's product is put right.
        $settled = [] === $skipped;
        if ([] === $asked) {
            return new GoodsReturned($skipped, $settled);
        }
        $lined = $asked;
        $asked = self::stillToReturn($lined, $this->movements->ofSource(StockMovement::SOURCE_CREDIT_NOTE, $creditNoteId, $companyId));
        if ([] === $asked) {
            return new GoodsReturned([], $settled);
        }
        $now = $this->clock->now();

        return $this->transactions->run(function () use ($lined, $asked, $sales, $creditNoteId, $invoiceId, $companyId, $now, $skipped, $settled): GoodsReturned {
            // Locked as a sale is, so two credit notes of one invoice cannot both be told the same goods are left to return.
            $locks = [];
            foreach ($sales as $sale) {
                foreach ($asked as [$product]) {
                    if ($sale->getProduct()->standingFor()->getId()->equals($product->getId())) {
                        $locks[$product->getId()->toRfc4122().' '.$sale->getLocation()->getId()->toRfc4122()] = [$product->getId(), $sale->getLocation()->getId()];
                    }
                }
            }
            ksort($locks);
            $this->holdSerials(array_values(array_filter($sales, static fn (StockMovement $sale): bool => array_any($asked, static fn (array $line): bool => $line[0]->getId()->equals($sale->getProduct()->standingFor()->getId())))));
            foreach ($locks as [$productId, $locationId]) {
                $this->movements->lockStockOf($productId, $locationId);
            }
            // Read again under the locks: another run of this credit note may have brought some back meanwhile.
            $given = $this->movements->ofSource(StockMovement::SOURCE_CREDIT_NOTE, $creditNoteId, $companyId);
            $asked = self::stillToReturn($lined, $given);
            if ([] === $asked) {
                return new GoodsReturned([], $settled);
            }
            $parts = array_count_values(array_map(self::stockKey(...), $given));

            // One product at one place and lot may have left through the invoice and several of its notes: one return
            // brings back what they all took there, so what is left to return is counted over all of them.
            $soldAt = [];
            $left = [];
            foreach ($sales as $sale) {
                $key = self::stockKey($sale);
                $soldAt[$key][] = $sale;
                $left[$key] = ($left[$key] ?? new Number(0))->add(new Number($sale->getQuantity())->mul(-1));
            }
            foreach ($this->movements->ofReversing($invoiceId, $companyId) as $back) {
                $key = self::stockKey($back);
                if (isset($left[$key])) {
                    $left[$key] = $left[$key]->sub($back->getQuantity());
                }
            }

            $give = [];
            foreach ($asked as [$product, $quantity, $lot]) {
                $want = $quantity;
                $named = null === $lot ? '' : ' lot '.$lot;
                // A piece in stock already is counted before one still out is brought back, whichever was sold first.
                $inStock = [];
                $out = [];
                foreach ($soldAt as $key => [$sale]) {
                    if (!$sale->getProduct()->standingFor()->getId()->equals($product->getId()) || (null !== $lot && 0 !== strcasecmp((string) $sale->getLot()?->getCode(), $lot)) || 1 !== $left[$key]->compare(0)) {
                        continue;
                    }
                    $why = isset($give[$key]) ? null : $this->alreadyBack($sale);
                    if (null === $why) {
                        $out[$key] = $sale->getLot()?->getCode() ?? 'one sold under no number';
                    } else {
                        $inStock[$key] = $why;
                    }
                }
                $counted = false;
                foreach ([...array_keys($inStock), ...array_keys($out)] as $key) {
                    if (1 !== $want->compare(0)) {
                        break;
                    }
                    $take = 1 === $left[$key]->compare($want) ? $want : $left[$key];
                    $left[$key] = $left[$key]->sub($take);
                    $want = $want->sub($take);
                    if (isset($inStock[$key])) {
                        $counted = true;
                        $skipped[] = $inStock[$key];
                    } else {
                        $give[$key] = ($give[$key] ?? new Number(0))->add($take);
                    }
                }
                // Which piece came back is not known: it may be the one in stock, or one still out, which only whoever
                // holds the goods can say. Nothing is brought in on a guess, and the return is not settled.
                $mayBe = array_filter($out, static fn (string $key): bool => 1 === $left[$key]->compare(0), \ARRAY_FILTER_USE_KEY);
                if (null === $lot && $counted && [] !== $mayBe) {
                    $settled = false;
                    $skipped[] = \sprintf('a line of %s names no serial number, and of the pieces sold %s may be the one that came back: receive it under its number if it is', $product->getReference(), implode(', ', $mayBe));
                }
                if (1 === $want->compare(0)) {
                    $settled = false;
                    $skipped[] = \sprintf('%s of %s%s was not sold by this invoice or its delivery notes, or had already been returned, so it returned no stock', new Number('0.000')->add($want)->value, $product->getReference(), $named);
                }
            }

            if ([] !== $give) {
                $returns = array_map(
                    fn (string $key): StockMovement => StockMovement::returnOfSales($soldAt[$key], new Number('0.000')->add($give[$key])->value, $creditNoteId, $invoiceId, $now, $this->lotKept($soldAt[$key][0]), $parts[$key] ?? 0),
                    array_keys($give),
                );
                $this->movements->save(...$returns);
                $this->told('stock.returned', $companyId, ...$returns);
            }

            return new GoodsReturned($skipped, $settled);
        });
    }

    /**
     * Whether everything a credit note's lines ask back is in stock again: false while a line counted in another unit, or
     * goods no sale is known for, are still missing.
     *
     * @param list<DeliveredQuantity> $lines the product lines the person marked as returned
     */
    public function allBack(Uuid $creditNoteId, Uuid $companyId, array $lines): bool
    {
        [$asked, $skipped] = $this->askedBack($lines, $companyId);

        return [] === $skipped && [] === self::stillToReturn($asked, $this->movements->ofSource(StockMovement::SOURCE_CREDIT_NOTE, $creditNoteId, $companyId));
    }

    /**
     * What a credit note's returned lines ask back, per product and lot, and why a line can ask nothing.
     *
     * @param list<DeliveredQuantity> $lines
     *
     * @return array{array<string, array{Product, Number, ?string}>, list<string>}
     */
    private function askedBack(array $lines, Uuid $companyId): array
    {
        $skipped = [];
        $asked = [];
        foreach ($lines as $line) {
            // Goods coming back for a product merged away since come back to the product kept.
            $product = null === $line->productId ? null : $this->products->ofIdInCompany($line->productId, $companyId)?->standingFor();
            if (null === $product) {
                continue;
            }
            if (!$product->getUnit()->getId()->equals($line->unitId)) {
                $skipped[] = \sprintf('a line of %s is counted in another unit than its stock, so it returned no stock', $product->getReference());
                continue;
            }
            if (!is_numeric($line->quantity)) {
                $skipped[] = \sprintf('a line of %s has no quantity, so it returned no stock', $product->getReference());
                continue;
            }
            $lot = ProductTracking::None === $product->getTracking() ? null : $line->lotCode;
            $key = $product->getId()->toRfc4122().(null === $lot ? '' : "\0".mb_strtolower($lot));
            $asked[$key] = [$product, ($asked[$key][1] ?? new Number(0))->add($line->quantity), $lot];
        }

        return [$asked, $skipped];
    }

    /**
     * What a credit note's lines still ask for once what it already brought back is counted, per product and lot: a line
     * naming its lot is met by that lot's returns first, a line naming none by whatever the product's returns leave.
     * Those naming a lot come first in the answer too: what they ask for can come back to that lot alone, so they are
     * served before a line that any lot can meet.
     *
     * @param array<string, array{Product, Number, ?string}> $asked
     * @param list<StockMovement>                            $given this credit note's returns so far
     *
     * @return array<string, array{Product, Number, ?string}>
     */
    private static function stillToReturn(array $asked, array $given): array
    {
        $back = [];
        foreach ($given as $movement) {
            $product = $movement->getProduct()->standingFor()->getId()->toRfc4122();
            $lot = 'lot:'.mb_strtolower((string) $movement->getLot()?->getCode());
            $back[$product][$lot] = ($back[$product][$lot] ?? new Number(0))->add($movement->getQuantity());
        }
        $want = [];
        foreach ([true, false] as $naming) {
            foreach ($asked as $key => [$product, $quantity, $lot]) {
                if ($naming !== (null !== $lot)) {
                    continue;
                }
                $id = $product->getId()->toRfc4122();
                $still = $quantity;
                foreach (null === $lot ? array_keys($back[$id] ?? []) : ['lot:'.mb_strtolower($lot)] as $bucket) {
                    $had = $back[$id][$bucket] ?? new Number(0);
                    $take = 1 === $had->compare($still) ? $still : $had;
                    $back[$id][$bucket] = $had->sub($take);
                    $still = $still->sub($take);
                }
                $want[$key] = $still;
            }
        }
        $left = [];
        foreach ($want as $key => $still) {
            if (1 === $still->compare(0)) {
                $left[$key] = [$asked[$key][0], $still, $asked[$key][2]];
            }
        }

        return $left;
    }

    /**
     * What a sale and its returns share: the product, the place and the lot its goods are counted under. A sale of a
     * product merged away since and its return to the product kept share the product kept and the lot's code.
     */
    private static function stockKey(StockMovement $movement): string
    {
        return $movement->getProduct()->standingFor()->getId()->toRfc4122().' '.$movement->getLocation()->getId()->toRfc4122().' '.(null === $movement->getLot() ? '-' : '"'.$movement->getLot()->getCode());
    }

    /**
     * The lot of the product kept that the goods of a sale come back to, when the sale's product was merged away since:
     * the merge gave the product kept a lot of each code the other had.
     */
    private function lotKept(StockMovement $sale): ?StockLot
    {
        $lot = $sale->getLot();
        $standing = $sale->getProduct()->standingFor();
        if (null === $lot || $standing === $sale->getProduct()) {
            return null;
        }

        return $this->lots->ofCode($standing->getId(), $lot->getCode())
            ?? throw new \LogicException(\sprintf('%s was merged into %s, which was given no lot %s.', $sale->getProduct()->getReference(), $standing->getReference(), $lot->getCode()));
    }

    private function cancelledNote(string $sourceType, Uuid $sourceId, Uuid $companyId): bool
    {
        return StockMovement::SOURCE_DELIVERY_NOTE === $sourceType && $this->cancelledNotes->isCancelled($sourceId, $companyId);
    }

    /**
     * The serial numbers these movements took, held until the transaction ends, in one order and before any stock is, as a
     * receipt holds them: whether a piece is in stock already is then read once nobody else can bring it in.
     *
     * @param list<StockMovement> $taken
     */
    private function holdSerials(array $taken): void
    {
        $serials = [];
        foreach ($taken as $movement) {
            $product = $movement->getProduct()->standingFor();
            if (null !== $movement->getLot() && ProductTracking::Serial === $product->getTracking()) {
                $serials[$product->getId()->toRfc4122().' '.$movement->getLot()->getCode()] = [$product->getId(), $movement->getLot()->getCode()];
            }
        }
        ksort($serials);
        foreach ($serials as [$productId, $code]) {
            $this->lots->lock($productId, $code);
        }
    }

    /**
     * Why the piece a sale took does not come back: a serial number is in stock once, and it was received again since.
     * None for anything else.
     */
    private function alreadyBack(StockMovement $sale): ?string
    {
        $product = $sale->getProduct()->standingFor();
        $lot = $this->lotKept($sale) ?? $sale->getLot();
        if (null === $lot || ProductTracking::Serial !== $product->getTracking() || 1 !== new Number($this->movements->onHandOfLot($lot->getId()))->compare(0)) {
            return null;
        }

        return \sprintf('the serial number %s of %s is in stock already, so it was not brought back a second time', $lot->getCode(), $product->getReference());
    }

    /**
     * What a cancelled note took comes back, once.
     *
     * @return list<string> why a piece it took did not: received again since, it is in stock already
     */
    public function cancelled(Uuid $deliveryNoteId, Uuid $companyId): array
    {
        $written = $this->movements->ofSource(StockMovement::SOURCE_DELIVERY_NOTE, $deliveryNoteId, $companyId);
        if (array_any($written, static fn (StockMovement $movement): bool => StockMovementKind::In === $movement->getKind())) {
            return [];
        }
        $taken = array_values(array_filter($written, static fn (StockMovement $movement): bool => StockMovementKind::Out === $movement->getKind()));
        if ([] === $taken) {
            return [];
        }

        $now = $this->clock->now();

        return $this->transactions->run(function () use ($taken, $now, $companyId, $deliveryNoteId): array {
            $this->holdSerials($taken);
            // Every place the goods come back to is locked, in one fixed order, then the note's movements are read again:
            // another run of the same cancellation that held the locks first (a retry, a second worker) has returned them.
            $locks = [];
            $takenAt = [];
            foreach ($taken as $delivery) {
                // A product merged away since: the goods come back to the product kept, with those the note took of it.
                $standing = $delivery->getProduct()->standingFor();
                $locks[$standing->getId()->toRfc4122().' '.$delivery->getLocation()->getId()->toRfc4122()] = [$standing->getId(), $delivery->getLocation()->getId()];
                $takenAt[self::stockKey($delivery)][] = $delivery;
            }
            ksort($locks);
            foreach ($locks as [$lockedProduct, $lockedPlace]) {
                $this->movements->lockStockOf($lockedProduct, $lockedPlace);
            }
            $written = $this->movements->ofSource(StockMovement::SOURCE_DELIVERY_NOTE, $deliveryNoteId, $companyId);
            if (array_any($written, static fn (StockMovement $movement): bool => StockMovementKind::In === $movement->getKind())) {
                return [];
            }
            $returns = [];
            $kept = [];
            foreach ($takenAt as $deliveries) {
                $inStock = $this->alreadyBack($deliveries[0]);
                if (null !== $inStock) {
                    $kept[] = $inStock;
                    continue;
                }
                $returns[] = StockMovement::returnOfNote($deliveries, $now, $this->lotKept($deliveries[0]));
            }
            $this->movements->save(...$returns);
            $this->told('stock.cancelled', $companyId, ...$returns);

            return $kept;
        });
    }

    /**
     * The document's own change is said when its transaction commits, before its goods move in a unit of their own: a
     * stock screen reading on that signal may read before the move, so the move says itself, once per product, when it
     * commits. Staged inside the move's unit, it goes out with it, or with the sale's when the move runs under it.
     */
    private function told(string $action, Uuid $companyId, StockMovement ...$written): void
    {
        $products = [];
        foreach ($written as $movement) {
            $products[$movement->getProduct()->getId()->toRfc4122()] = $movement->getProduct()->getId();
        }
        foreach ($products as $productId) {
            $this->liveChanges->stage(new LiveChange('stock', $productId, $action, null, $companyId));
        }
    }
}
