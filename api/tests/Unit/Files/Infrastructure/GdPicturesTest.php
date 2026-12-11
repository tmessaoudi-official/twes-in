<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Files\Infrastructure;

use App\Files\Infrastructure\Gd\GdPictures;
use App\Tests\Support\MakesPictures;
use PHPUnit\Framework\TestCase;

/** A picture is read from its bytes and cut on the server, upright, never enlarged, its transparency kept. */
final class GdPicturesTest extends TestCase
{
    use MakesPictures;

    public function testAPictureIsReadForItsTypeAndSize(): void
    {
        $picture = new GdPictures(82)->inspect(self::jpeg(300, 200));

        self::assertNotNull($picture);
        self::assertSame(['image/jpeg', 300, 200], [$picture->mime, $picture->width, $picture->height]);
    }

    public function testOnlyAJpegAPngOrAWebpIsAPicture(): void
    {
        $pictures = new GdPictures(82);

        foreach ([
            'a GIF' => self::gif(),
            'a vector file, which can carry a script' => '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
            'a PDF' => "%PDF-1.4\n1 0 obj<<>>endobj",
            'bytes that are no picture' => 'not a picture at all',
            'nothing' => '',
        ] as $why => $bytes) {
            self::assertNull($pictures->inspect($bytes), $why);
        }
        self::assertSame('image/png', $pictures->inspect(self::transparentPng(2, 2))?->mime);
    }

    public function testASizeIsReadFromTheHeaderWithoutDecodingThePixels(): void
    {
        $picture = new GdPictures(82)->inspect(self::pngClaiming(20000, 20000));

        self::assertSame([20000, 20000], [$picture?->width, $picture?->height]);
    }

    public function testAPictureIsFittedWithinItsLongestSideAndKeepsItsShape(): void
    {
        $fitted = new GdPictures(82)->fitted(self::jpeg(1200, 800), 300);

        self::assertSame('image/webp', new \finfo(\FILEINFO_MIME_TYPE)->buffer($fitted));
        self::assertSame([300, 200], self::sizeOf($fitted));
    }

    public function testASmallPictureIsNeverEnlarged(): void
    {
        self::assertSame([100, 50], self::sizeOf(new GdPictures(82)->fitted(self::jpeg(100, 50), 300)));
    }

    public function testAPhotoIsTurnedUprightAsThePhoneThatTookItSays(): void
    {
        $pictures = new GdPictures(82);
        $held = self::jpeg(400, 200, orientation: 6);

        $picture = $pictures->inspect($held);
        self::assertSame([200, 400], [$picture?->width, $picture?->height], 'the size said is the upright one');

        $fitted = $pictures->fitted($held, 100);
        self::assertSame([50, 100], self::sizeOf($fitted));
        // Turned a quarter clockwise, the red left half becomes the top: the top is red, the bottom blue.
        $image = imagecreatefromstring($fitted);
        self::assertNotFalse($image);
        self::assertSame('red', self::colourAt($image, 25, 10));
        self::assertSame('blue', self::colourAt($image, 25, 90));
    }

    public function testATransparentPictureStaysTransparent(): void
    {
        $image = imagecreatefromstring(new GdPictures(82)->fitted(self::transparentPng(400, 400), 100));

        self::assertNotFalse($image);
        self::assertSame(127, (imagecolorat($image, 50, 50) >> 24) & 0x7F);
    }

    public function testAJpegLosesWhatItsCameraWroteAndKeepsItsPixelsAsSent(): void
    {
        $sent = self::jpegFullOfMetadata(400, 200);
        $kept = new GdPictures(82)->withoutMetadata($sent);

        self::assertNotNull($kept);
        self::assertSame([], self::metadataWordsIn($kept), 'no place, no XMP, no IPTC, no comment, no thumbnail, nothing after the end');
        self::assertSame(['image/jpeg', 400, 200], [new GdPictures(82)->inspect($kept)?->mime, new GdPictures(82)->inspect($kept)?->width, new GdPictures(82)->inspect($kept)?->height]);
        self::assertSame(self::scanOf($sent), self::scanOf($kept), 'the pixels are the bytes sent, never encoded again');
        self::assertStringContainsString('ICC_PROFILE', $kept, 'the colours keep their profile');
        $exif = self::exifOf($kept);
        self::assertArrayNotHasKey('GPSLatitudeRef', $exif);
        self::assertArrayNotHasKey('ImageDescription', $exif);
    }

    public function testAJpegKeepsHowThePhoneWasHeldAndNothingElseOfItsExif(): void
    {
        $kept = new GdPictures(82)->withoutMetadata(self::jpegFullOfMetadata(400, 200, orientation: 6));

        self::assertNotNull($kept);
        self::assertSame([200, 400], [new GdPictures(82)->inspect($kept)?->width, new GdPictures(82)->inspect($kept)?->height], 'still read upright');
        $exif = self::exifOf($kept);
        self::assertSame(6, $exif['Orientation'] ?? null);
        self::assertArrayNotHasKey('GPSLatitudeRef', $exif);
        self::assertSame([], self::metadataWordsIn($kept));
    }

    public function testAPngLosesItsTextsItsExifAndItsTime(): void
    {
        $sent = self::pngFullOfMetadata(40, 20);
        $kept = new GdPictures(82)->withoutMetadata($sent);

        self::assertNotNull($kept);
        self::assertSame([], self::metadataWordsIn($kept));
        self::assertSame([], array_values(array_intersect(self::pngChunksOf($kept), ['tEXt', 'iTXt', 'zTXt', 'eXIf', 'tIME'])));
        self::assertSame(array_values(array_diff(self::pngChunksOf($sent), ['tEXt', 'iTXt', 'zTXt', 'eXIf', 'tIME'])), self::pngChunksOf($kept), 'every other chunk kept, in its order');
        self::assertSame([40, 20], self::sizeOf($kept));
    }

    public function testAWebpLosesItsExifAndXmpAndSaysItHoldsNeither(): void
    {
        $kept = new GdPictures(82)->withoutMetadata(self::webpFullOfMetadata(40, 20));

        self::assertNotNull($kept);
        self::assertSame([], self::metadataWordsIn($kept));
        self::assertSame(['VP8X', 'VP8 '], self::webpChunksOf($kept));
        self::assertSame(0, \ord($kept[20]) & (0x08 | 0x04), 'the extended header no longer says EXIF or XMP');
        self::assertSame(\strlen($kept) - 8, self::number('V', substr($kept, 4, 4)), 'the RIFF says its new length');
        self::assertSame(['image/webp', 40, 20], [new GdPictures(82)->inspect($kept)?->mime, new GdPictures(82)->inspect($kept)?->width, new GdPictures(82)->inspect($kept)?->height]);
    }

    public function testAPictureWhoseBlocksDoNotAddUpIsNotWalkedPast(): void
    {
        $pictures = new GdPictures(82);
        $jpeg = self::jpegFullOfMetadata(40, 20);
        // The EXIF block's length now runs far past the end.
        $exifAt = (int) strpos($jpeg, "\xFF\xE1");
        $cut = substr($jpeg, 0, $exifAt + 2)."\xFF\xF0".substr($jpeg, $exifAt + 4);
        $png = self::pngFullOfMetadata(40, 20);
        // The first block after the header, its length now past the end.
        $pngCut = substr($png, 0, 33).pack('N', 0x7FFFFFF0).substr($png, 37);

        self::assertNull($pictures->withoutMetadata($cut), 'a JPEG');
        self::assertNull($pictures->withoutMetadata($pngCut), 'a PNG');
        self::assertNull($pictures->withoutMetadata(substr(self::webpFullOfMetadata(40, 20), 0, 30)), 'a WebP');
        // Its scan cut before the end marker: still a picture to inspect(), never one walked to its end.
        $unended = substr($jpeg, 0, (int) strrpos($jpeg, "\xFF\xD9"));
        self::assertNotNull($pictures->inspect($unended), 'a JPEG cut short is still seen as a picture');
        self::assertNull($pictures->withoutMetadata($unended), 'a JPEG cut short');
    }

    /** The entropy-coded picture, from its first scan to its end marker. */
    private static function scanOf(string $jpeg): string
    {
        $from = (int) strpos($jpeg, "\xFF\xDA");

        return substr($jpeg, $from, (int) strrpos($jpeg, "\xFF\xD9") + 2 - $from);
    }

    /** @return array<mixed> what exif_read_data reads, none for a picture holding no EXIF */
    private static function exifOf(string $jpeg): array
    {
        $stream = fopen('php://memory', 'r+');
        self::assertNotFalse($stream);
        fwrite($stream, $jpeg);
        rewind($stream);
        $exif = @exif_read_data($stream);
        fclose($stream);

        return \is_array($exif) ? $exif : [];
    }

    /** @return list<string> the PNG's chunk types, in order */
    private static function pngChunksOf(string $png): array
    {
        $types = [];
        for ($at = 8; $at + 8 <= \strlen($png); $at += 12 + self::number('N', substr($png, $at, 4))) {
            $types[] = substr($png, $at + 4, 4);
            if ('IEND' === end($types)) {
                break;
            }
        }

        return $types;
    }

    /** @return list<string> the WebP's chunk types, in order */
    private static function webpChunksOf(string $webp): array
    {
        [$types, $size] = [[], 0];
        for ($at = 12; $at + 8 <= \strlen($webp); $at += 8 + $size + $size % 2) {
            $types[] = substr($webp, $at, 4);
            $size = self::number('V', substr($webp, $at + 4, 4));
        }

        return $types;
    }

    private static function number(string $format, string $bytes): int
    {
        $read = unpack($format, $bytes);
        self::assertIsArray($read);
        self::assertIsInt($read[1] ?? null);

        return $read[1];
    }

    private static function colourAt(\GdImage $image, int $x, int $y): string
    {
        $rgb = imagecolorat($image, $x, $y);
        [$red, $blue] = [($rgb >> 16) & 0xFF, $rgb & 0xFF];

        return $red > 200 && $blue < 60 ? 'red' : ($blue > 200 && $red < 60 ? 'blue' : \sprintf('#%06x', $rgb & 0xFFFFFF));
    }
}
