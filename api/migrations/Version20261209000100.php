<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Deleting and merging records took each family's « write » permission until every family had its own « remove », as
 * customers did first: a role a company made for itself and allowed to write a family is granted that family's remove,
 * so it keeps doing what it did. The built-in roles are the seed's to define, so only a company's own are touched.
 * `jsonb_exists` rather than the `?` operator, which DBAL would read as a parameter.
 *
 * Nothing records which roles held a remove permission before, so going down leaves the permissions as they are.
 */
final class Version20261209000100 extends AbstractMigration
{
    /** Each family's write permission and the remove permission split out of it. */
    public const array SPLITS = [
        'vendor.write' => 'vendor.remove',
        'product.write' => 'product.remove',
        'expense.write' => 'expense.remove',
        'invoice.write' => 'invoice.remove',
        'payment.write' => 'payment.remove',
        'quote.write' => 'quote.remove',
        'delivery_note.write' => 'delivery_note.remove',
        'purchase.write' => 'purchase.remove',
        'stock.write' => 'stock.remove',
    ];

    public function getDescription(): string
    {
        return 'A company role that wrote a family keeps deleting and merging its records under that family\'s remove permission.';
    }

    public function up(Schema $schema): void
    {
        foreach (self::SPLITS as $write => $remove) {
            $this->addSql(\sprintf(<<<'SQL'
                UPDATE role SET permissions = permissions || '["%2$s"]'::jsonb
                WHERE company_id IS NOT NULL
                  AND jsonb_exists(permissions, '%1$s')
                  AND NOT jsonb_exists(permissions, '%2$s')
                SQL, $write, $remove));
        }
    }

    public function down(Schema $schema): void
    {
    }
}
