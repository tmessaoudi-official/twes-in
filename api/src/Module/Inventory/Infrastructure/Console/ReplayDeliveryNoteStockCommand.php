<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Infrastructure\Console;

use App\Module\DeliveryNotes\Domain\Repository\DeliveryNoteRepository;
use App\Module\DeliveryNotes\Domain\ValueObject\DeliveryNoteStatus;
use App\Module\Inventory\Application\MoveStockForDeliveryNotes;
use App\Module\Inventory\Application\Replay\SettleStockMoveFailures;
use App\Module\Inventory\Domain\Model\StockMovement;
use App\Module\Inventory\Domain\Repository\StockMovementRepository;
use App\Module\Inventory\Infrastructure\Invoices\MoveStockOnInvoices;
use App\ModuleRegistry\Application\ModuleStates;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Uid\Uuid;

/**
 * Moves the stock of one delivery note again, after the notification that its move failed (docs/SPEC.md § 7,
 * 2026-09-16). A person names the note: replaying every note without movements would also move stock for notes
 * validated while the company kept none. Safe to run twice: a note whose stock already moved moves nothing more. A
 * note that still moved nothing is a failure, to the person reading and to a script alike.
 */
#[AsCommand(name: 'app:stock:replay-delivery-note', description: 'Move the stock of one validated or cancelled delivery note again, when its move failed.')]
final class ReplayDeliveryNoteStockCommand extends Command
{
    public function __construct(
        private readonly DeliveryNoteRepository $notes,
        private readonly StockMovementRepository $movements,
        private readonly SettleStockMoveFailures $failures,
        private readonly MoveStockForDeliveryNotes $move,
        private readonly MoveStockOnInvoices $invoices,
        private readonly ModuleStates $modules,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('company', InputArgument::REQUIRED, 'Id of the company')
            ->addArgument('delivery-note', InputArgument::REQUIRED, 'Id of the delivery note, as the notification names it');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        [$companyId, $noteId] = [self::argument($input, 'company'), self::argument($input, 'delivery-note')];
        if (!Uuid::isValid($companyId) || !Uuid::isValid($noteId)) {
            $io->error('The company and the delivery note are named by their ids.');

            return Command::FAILURE;
        }
        $company = Uuid::fromString($companyId);
        $note = $this->notes->ofIdInCompany(Uuid::fromString($noteId), $company);
        if (null === $note) {
            $io->error('No delivery note of this company has this id.');

            return Command::FAILURE;
        }
        $before = \count($this->movements->ofSource(StockMovement::SOURCE_DELIVERY_NOTE, $note->getId(), $company));

        if (DeliveryNoteStatus::Cancelled === $note->getStatus()) {
            foreach ($this->move->cancelled($note->getId(), $company) as $reason) {
                $io->warning($reason);
            }
        } elseif (DeliveryNoteStatus::Draft !== $note->getStatus()) {
            if ($before > 0) {
                $io->success(\sprintf('The stock of %s already moved: nothing to do.', $note->getNumber()));

                $this->failures->replayAllOf($company, $note->getId());

                return Command::SUCCESS;
            }
            foreach ($this->move->validated($note->getId(), $company, $note->getEstablishment()->getId(), $note->deliveredQuantities()) as $reason) {
                $io->warning($reason);
            }
            // A credit note of an invoice built from this note may have run while its stock had not moved.
            $this->invoices->afterDeliveryNoteMoved($company, $note->getId());
        } else {
            $io->error('A draft delivery note moves no stock.');

            return Command::FAILURE;
        }

        $moved = \count($this->movements->ofSource(StockMovement::SOURCE_DELIVERY_NOTE, $note->getId(), $company)) - $before;
        $number = $note->getNumber() ?? $note->getId()->toRfc4122();
        // « Already moved » is read as the goods being out: said only of a note that has a movement.
        if (0 === $moved && DeliveryNoteStatus::Cancelled !== $note->getStatus()) {
            $io->error($this->modules->isEnabled($company, MoveStockForDeliveryNotes::MODULE)
                ? \sprintf('%s moved no stock: its lines keep none, or the move failed again (see above, the log and the stock keepers\' notifications).', $number)
                : \sprintf('%s moved no stock: the company\'s stock module is off, and no stock is kept while it is.', $number));

            return Command::FAILURE;
        }
        $io->success(match (true) {
            0 !== $moved => \sprintf('%s: %d movement%s written.', $number, $moved, 1 === $moved ? '' : 's'),
            0 === $before => \sprintf('%s is cancelled and took nothing out: nothing to bring back.', $number),
            default => \sprintf('The stock of %s already moved: nothing to do.', $number),
        });

        $this->failures->replayAllOf($company, $note->getId());

        return Command::SUCCESS;
    }

    private static function argument(InputInterface $input, string $name): string
    {
        $value = $input->getArgument($name);

        return \is_string($value) ? $value : '';
    }
}
