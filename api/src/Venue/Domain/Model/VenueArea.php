<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Venue\Domain\Model;

use App\Files\Domain\Model\StoredFile;
use App\Shared\Domain\Service\CompanyOwned;
use App\Shared\Domain\Service\TypedText;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Establishment;
use App\Venue\Domain\Exception\InvalidVenue;
use App\Venue\Domain\ValueObject\PlanRect;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * One drawable floor of an establishment (docs/SPEC.md § 4 venue_area; § 7, 2026-09-14): the ground floor, an upper
 * floor, a mezzanine. The area IS the canvas — a site or a building is never drawn, only the floor is — and what
 * stands on it are spots, which consumers bind to their own records.
 *
 * A floor plan behind the drawing is optional and is a file like any other. Two things are kept with it: how opaque
 * to show it, and how many metres wide the image really is, which is the only honest way to place a rectangle in
 * metres over a photograph nobody measured.
 */
#[ORM\Entity]
#[ORM\Table(name: 'venue_area')]
#[ORM\Index(name: 'idx_venue_area_company', columns: ['company_id'])]
#[ORM\Index(name: 'idx_venue_area_establishment', columns: ['establishment_id'])]
#[ORM\Index(name: 'idx_venue_area_image_file', columns: ['image_file_id'])]
#[ORM\UniqueConstraint(name: 'uniq_venue_area_establishment_level', columns: ['establishment_id', 'level'])]
class VenueArea implements CompanyOwned
{
    public const int NAME_MAX = 120;
    /** The ground is the lowest level drawn, and the highest is bounded so an ordering column cannot run away. */
    public const int LEVEL_MIN = 0;
    public const int LEVEL_MAX = 200;

    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'company_id', nullable: false, onDelete: 'CASCADE')]
    private Company $company;

    #[ORM\ManyToOne(targetEntity: Establishment::class)]
    #[ORM\JoinColumn(name: 'establishment_id', nullable: false, onDelete: 'CASCADE')]
    private Establishment $establishment;

    #[ORM\Column(length: self::NAME_MAX)]
    private string $name;

    /** Which floor, from the ground up; it orders the tabs and stacks the 3D view. */
    #[ORM\Column]
    private int $level;

    #[ORM\ManyToOne(targetEntity: StoredFile::class)]
    #[ORM\JoinColumn(name: 'image_file_id', nullable: true)]
    private ?StoredFile $imageFile = null;

    /** How much of the plan shows through, 0 to 100: a scan is a guide, never the drawing. */
    #[ORM\Column(options: ['default' => 35])]
    private int $imageOpacity = 35;

    /** What the whole image spans on the ground, in metres — the scale the drawing is placed against. */
    #[ORM\Column(type: Types::DECIMAL, precision: 9, scale: PlanRect::SCALE, nullable: true)]
    private ?string $imageMetresWide = null;

    /**
     * The floor's own size in metres, which the board frames and outlines. Null on a floor drawn before it was asked
     * (docs/SPEC.md § 7, 2026-09-22, findings E and H): the board then frames what is drawn on it.
     */
    #[ORM\Column(type: Types::DECIMAL, precision: 9, scale: PlanRect::SCALE, nullable: true)]
    private ?string $widthMetres = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 9, scale: PlanRect::SCALE, nullable: true)]
    private ?string $depthMetres = null;

    /** Doctrine counts each save, so an editor of an older version is told rather than overwriting it. */
    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 1])]
    private int $version = 1;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    private function __construct(Establishment $establishment, \DateTimeImmutable $now)
    {
        $this->id = Uuid::v7();
        $this->company = $establishment->getCompany();
        $this->establishment = $establishment;
        $this->createdAt = $now;
        $this->updatedAt = $now;
    }

    /** @throws InvalidVenue */
    public static function create(Establishment $establishment, string $name, int $level, \DateTimeImmutable $now): self
    {
        $area = new self($establishment, $now);
        $area->name = self::name($name);
        $area->level = self::level($level);

        return $area;
    }

    /**
     * @return bool whether anything changed
     *
     * @throws InvalidVenue
     */
    public function rename(string $name, int $level, \DateTimeImmutable $now): bool
    {
        $name = self::name($name);
        $level = self::level($level);
        if ($name === $this->name && $level === $this->level) {
            return false;
        }
        $this->name = $name;
        $this->level = $level;
        $this->updatedAt = $now;

        return true;
    }

    /**
     * The plan behind the drawing, or none. Its width in metres comes with it: without a scale an image cannot be
     * placed under rectangles measured in metres, so the two are set together or not at all.
     *
     * @return bool whether anything changed
     *
     * @throws InvalidVenue
     */
    public function showPlan(?StoredFile $image, ?string $metresWide, int $opacity, \DateTimeImmutable $now): bool
    {
        if ($opacity < 0 || $opacity > 100) {
            throw new InvalidVenue('imageOpacity', 'An opacity is a whole number from 0 to 100.', 'whole_number_between', ['min' => 0, 'max' => 100]);
        }
        $width = null;
        if (null !== $image) {
            if (null === $metresWide) {
                throw new InvalidVenue('imageMetresWide', 'A plan is placed by saying how many metres wide it really is.', 'value_required');
            }
            // A rectangle of that width is exactly what the scale means, so the same rule measures it, said on the
            // plan's own field.
            try {
                $width = new PlanRect('0', '0', $metresWide, '0.001', 0, '0')->width;
            } catch (InvalidVenue $refused) {
                throw new InvalidVenue('imageMetresWide', $refused->getMessage(), $refused->reason, $refused->params);
            }
        }
        // Measured after normalizing, so re-saving an unchanged form says nothing: it is the same plan at the same
        // scale, and an audit row for it would tell every other open plan to read itself again for nothing.
        if ([$image?->getId()->toRfc4122(), $width, $opacity] === [$this->imageFile?->getId()->toRfc4122(), $this->imageMetresWide, $this->imageOpacity]) {
            return false;
        }
        $this->imageFile = $image;
        $this->imageMetresWide = $width;
        $this->imageOpacity = $opacity;
        $this->updatedAt = $now;

        return true;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    public function getCompany(): Company
    {
        return $this->company;
    }

    public function getEstablishment(): Establishment
    {
        return $this->establishment;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getLevel(): int
    {
        return $this->level;
    }

    public function getImageFileId(): ?Uuid
    {
        return $this->imageFile?->getId();
    }

    public function getImageOpacity(): int
    {
        return $this->imageOpacity;
    }

    public function getImageMetresWide(): ?string
    {
        return $this->imageMetresWide;
    }

    public function getWidthMetres(): ?string
    {
        return $this->widthMetres;
    }

    public function getDepthMetres(): ?string
    {
        return $this->depthMetres;
    }

    /**
     * The floor's width and depth, set together: a floor with one side is not a surface. Measured by the rule every
     * rectangle on it follows — more than zero, under the limit, at most three decimals — and refused on the side at
     * fault.
     *
     * @return bool whether anything changed
     *
     * @throws InvalidVenue
     */
    public function measure(string $width, string $depth, \DateTimeImmutable $now): bool
    {
        [$width, $depth] = self::size($width, $depth);
        if ([$width, $depth] === [$this->widthMetres, $this->depthMetres]) {
            return false;
        }
        $this->widthMetres = $width;
        $this->depthMetres = $depth;
        $this->updatedAt = $now;

        return true;
    }

    /**
     * A floor's width and depth as measure() would keep them, or refused on the side at fault. Public so a step that
     * changes the floor with many other things can refuse a size before the first of them is written.
     *
     * @return array{string, string}
     *
     * @throws InvalidVenue naming `widthMetres` or `depthMetres`
     */
    public static function size(string $width, string $depth): array
    {
        try {
            $width = new PlanRect('0', '0', $width, '0.001', 0, '0')->width;
        } catch (InvalidVenue $refused) {
            throw new InvalidVenue('widthMetres', $refused->getMessage(), $refused->reason, $refused->params);
        }
        try {
            $depth = new PlanRect('0', '0', '0.001', $depth, 0, '0')->depth;
        } catch (InvalidVenue $refused) {
            throw new InvalidVenue('depthMetres', $refused->getMessage(), $refused->reason, $refused->params);
        }

        return [$width, $depth];
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /** @throws InvalidVenue */
    private static function name(string $name): string
    {
        $trimmed = TypedText::trimmed($name);
        if ('' === $trimmed) {
            throw new InvalidVenue('name', 'An area is named.', 'value_required');
        }
        if (mb_strlen($trimmed) > self::NAME_MAX) {
            throw new InvalidVenue('name', \sprintf('An area is named in at most %d characters.', self::NAME_MAX), 'invalid_text', ['max' => self::NAME_MAX]);
        }

        return $trimmed;
    }

    /** @throws InvalidVenue */
    private static function level(int $level): int
    {
        if ($level < self::LEVEL_MIN || $level > self::LEVEL_MAX) {
            throw new InvalidVenue('level', \sprintf('A level is a whole number from %d to %d, the ground being %d.', self::LEVEL_MIN, self::LEVEL_MAX, self::LEVEL_MIN), 'whole_number_between', ['min' => self::LEVEL_MIN, 'max' => self::LEVEL_MAX]);
        }

        return $level;
    }
}
