<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Support;

/** Pictures made for a test, so what a thumbnail must look like is known from how the picture was drawn. */
trait MakesPictures
{
    /**
     * A JPEG of this size, its left half red and its right half blue.
     *
     * @param int<1, max> $width
     * @param int<1, max> $height
     */
    private static function jpeg(int $width, int $height, ?int $orientation = null): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefilledrectangle($image, 0, 0, intdiv($width, 2), $height - 1, (int) imagecolorallocate($image, 255, 0, 0));
        imagefilledrectangle($image, intdiv($width, 2) + 1, 0, $width - 1, $height - 1, (int) imagecolorallocate($image, 0, 0, 255));
        ob_start();
        imagejpeg($image, null, 90);
        $bytes = (string) ob_get_clean();

        return null === $orientation ? $bytes : self::withOrientation($bytes, $orientation);
    }

    /**
     * A PNG of this size, fully transparent.
     *
     * @param int<1, max> $width
     * @param int<1, max> $height
     */
    private static function transparentPng(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, (int) imagecolorallocatealpha($image, 0, 0, 0, 127));
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    /** A GIF: a picture, but not one of the types a photo is kept in. */
    private static function gif(): string
    {
        $image = imagecreatetruecolor(4, 4);
        ob_start();
        imagegif($image);

        return (string) ob_get_clean();
    }

    /**
     * A PNG whose header claims this size and holds no pixels: what a decompression bomb looks like before it is
     * decoded. The header's checksum is right, so only the size gives it away.
     */
    private static function pngClaiming(int $width, int $height): string
    {
        $header = 'IHDR'.pack('NNCCCCC', $width, $height, 8, 6, 0, 0, 0);

        return "\x89PNG\r\n\x1a\n".pack('N', 13).$header.pack('N', crc32($header)).pack('N', 0).'IEND'.pack('N', crc32('IEND'));
    }

    /** The JPEG with an EXIF segment saying how a phone held it: 6 is turned a quarter clockwise, 8 counter-clockwise. */
    private static function withOrientation(string $jpeg, int $orientation): string
    {
        // Big-endian TIFF with one IFD entry: tag 0x0112 Orientation, type SHORT, count 1, the value, no next IFD.
        $tiff = "MM\x00\x2A".pack('N', 8).pack('n', 1).pack('nnN', 0x0112, 3, 1).pack('nn', $orientation, 0).pack('N', 0);
        $segment = "Exif\x00\x00".$tiff;

        return substr($jpeg, 0, 2)."\xFF\xE1".pack('n', \strlen($segment) + 2).$segment.substr($jpeg, 2);
    }

    /**
     * The words every metadata block of the pictures below carries, one per block, so a test reads which survived from
     * the bytes alone. None of them is anything a picture needs to be drawn.
     */
    private const array METADATA_WORDS = ['Rue-des-Lilas', 'xmp-where', 'iptc-who', 'comment-what', 'after-the-end', 'thumbnail-of-before'];

    /**
     * A JPEG as a phone or an editor leaves one: a JFIF header carrying a thumbnail of its own, an EXIF block naming a
     * place and holding a GPS position (and how the phone was held), an XMP block, an IPTC block, a comment, an ICC
     * profile, and bytes after the picture's end.
     *
     * @param int<1, max> $width
     * @param int<1, max> $height
     */
    private static function jpegFullOfMetadata(int $width, int $height, int $orientation = 1): string
    {
        $plain = self::jpeg($width, $height);
        // What GD writes first is its JFIF header: read past it, so the blocks below come in a phone's order.
        $afterJfif = 2 + 2 + (\ord($plain[4]) << 8 | \ord($plain[5]));
        $jfif = 'JFIF'."\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00";
        $jfxx = 'JFXX'."\x00\x13".'thumbnail-of-before';
        $segments = [
            [0xE0, $jfif],
            [0xE0, $jfxx],
            [0xE1, "Exif\x00\x00".self::tiffWithPosition($orientation)],
            [0xE1, "http://ns.adobe.com/xap/1.0/\x00<x:xmpmeta>xmp-where</x:xmpmeta>"],
            [0xE2, "ICC_PROFILE\x00\x01\x01".'icc-bytes'],
            [0xED, "Photoshop 3.0\x00".'8BIM iptc-who'],
            [0xFE, 'comment-what'],
        ];
        $blocks = '';
        foreach ($segments as [$marker, $data]) {
            $blocks .= "\xFF".\chr($marker).pack('n', \strlen($data) + 2).$data;
        }

        return "\xFF\xD8".$blocks.substr($plain, $afterJfif).'after-the-end';
    }

    /**
     * A big-endian TIFF block: IFD0 says the place in its description, how the phone was held, and where its GPS IFD
     * is; the GPS IFD says a latitude's hemisphere.
     */
    private static function tiffWithPosition(int $orientation): string
    {
        $description = "Rue-des-Lilas\x00";
        $ifd0At = 8;
        $dataAt = $ifd0At + 2 + 3 * 12 + 4;
        $gpsAt = $dataAt + \strlen($description);

        return "MM\x00\x2A".pack('N', $ifd0At)
            .pack('n', 3)
            .pack('nnNN', 0x010E, 2, \strlen($description), $dataAt)
            .pack('nnN', 0x0112, 3, 1).pack('nn', $orientation, 0)
            .pack('nnNN', 0x8825, 4, 1, $gpsAt)
            .pack('N', 0)
            .$description
            .pack('n', 1).pack('nnN', 0x0001, 2, 2)."N\x00\x00\x00".pack('N', 0);
    }

    /**
     * A PNG with text, international text, compressed text, EXIF and a time in it, and bytes after its end.
     *
     * @param int<1, max> $width
     * @param int<1, max> $height
     */
    private static function pngFullOfMetadata(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, (int) imagecolorallocate($image, 255, 0, 0));
        ob_start();
        imagepng($image);
        $plain = (string) ob_get_clean();

        $chunk = static fn (string $type, string $data): string => pack('N', \strlen($data)).$type.$data.pack('N', crc32($type.$data));
        $metadata = $chunk('tEXt', "Location\x00Rue-des-Lilas")
            .$chunk('iTXt', "XML:com.adobe.xmp\x00\x00\x00\x00\x00xmp-where")
            .$chunk('zTXt', "Author\x00\x00".(string) gzcompress('iptc-who'))
            .$chunk('eXIf', self::tiffWithPosition(1))
            .$chunk('tIME', pack('nCCCCC', 2026, 12, 2, 17, 50, 0));
        // After the header, before the pixels: where an editor writes them.
        $afterHeader = 8 + 4 + 4 + 13 + 4;

        return substr($plain, 0, $afterHeader).$metadata.substr($plain, $afterHeader).'after-the-end';
    }

    /**
     * A WebP in its extended form, saying it holds EXIF and XMP, with both blocks after the pixels, and bytes after
     * the RIFF's end.
     *
     * @param int<1, max> $width
     * @param int<1, max> $height
     */
    private static function webpFullOfMetadata(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, (int) imagecolorallocate($image, 0, 0, 255));
        ob_start();
        imagewebp($image, null, 90);
        $plain = (string) ob_get_clean();
        // GD writes the simple form: RIFF, its size, WEBP, then one VP8 chunk.
        $pixels = substr($plain, 12);

        $chunk = static fn (string $type, string $data): string => $type.pack('V', \strlen($data)).$data.(1 === \strlen($data) % 2 ? "\x00" : '');
        $canvas = substr(pack('V', $width - 1), 0, 3).substr(pack('V', $height - 1), 0, 3);
        $body = 'WEBP'.$chunk('VP8X', \chr(0x08 | 0x04)."\x00\x00\x00".$canvas).$pixels.$chunk('EXIF', self::tiffWithPosition(1)).$chunk('XMP ', '<x:xmpmeta>xmp-where</x:xmpmeta>');

        return 'RIFF'.pack('V', \strlen($body)).$body.'after-the-end';
    }

    /** @return list<string> the metadata words still found in these bytes */
    private static function metadataWordsIn(string $bytes): array
    {
        return array_values(array_filter(self::METADATA_WORDS, static fn (string $word): bool => str_contains($bytes, $word)));
    }

    /** @return array{int, int} width and height of what the bytes decode to */
    private static function sizeOf(string $bytes): array
    {
        $size = getimagesizefromstring($bytes);
        if (false === $size) {
            throw new \LogicException('not a picture');
        }

        return [$size[0], $size[1]];
    }
}
