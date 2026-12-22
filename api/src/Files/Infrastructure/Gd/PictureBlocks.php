<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Files\Infrastructure\Gd;

/**
 * A picture's blocks walked one by one and kept only when drawing it needs them: what a camera, a phone or an editor
 * writes beside the pixels (EXIF and its GPS position, XMP, IPTC, comments, texts, a thumbnail of what the picture was,
 * the time, bytes after its end) is left out by not being on the list, so a kind nobody thought of is left out too.
 * The pixels are copied as they came, never decoded. Each format is read to its own end marker; a length that runs
 * past the bytes, or a block where one is due, gives null rather than a picture kept half read.
 */
final class PictureBlocks
{
    /** What drawing a PNG may need beside its critical chunks: transparency, colour, density, animation. */
    private const array PNG_DRAWN = ['tRNS', 'gAMA', 'cHRM', 'sRGB', 'iCCP', 'sBIT', 'bKGD', 'pHYs', 'cICP', 'mDCV', 'cLLI', 'acTL', 'fcTL', 'fdAT'];

    /** What drawing a WebP may need: its header, its pixels, their transparency, its animation and its colour profile. */
    private const array WEBP_DRAWN = ['VP8X', 'VP8 ', 'VP8L', 'ALPH', 'ANIM', 'ANMF', 'ICCP'];

    /** The extended WebP header's flags saying it holds EXIF (0x08) and XMP (0x04). */
    private const int WEBP_METADATA_FLAGS = 0x08 | 0x04;

    /** How the phone was held, written back alone when it is not upright as stored, so the photo still shows upright. */
    public static function jpeg(string $bytes, int $orientation): ?string
    {
        if ("\xFF\xD8" !== substr($bytes, 0, 2)) {
            return null;
        }
        [$out, $at, $scanned, $heldWritten] = ["\xFF\xD8", 2, false, 1 === $orientation];
        while (true) {
            $marker = self::jpegMarker($bytes, $at);
            if (null === $marker) {
                return null;
            }
            [$code, $at] = $marker;
            if (0xD9 === $code) {
                return $scanned ? $out."\xFF\xD9" : null;
            }
            // A restart or a temporary marker belongs inside a scan, never between blocks.
            if (0x01 === $code || ($code >= 0xD0 && $code <= 0xD7) || $at + 2 > \strlen($bytes)) {
                return null;
            }
            $size = self::u16($bytes, $at);
            if ($size < 2 || $at + $size > \strlen($bytes)) {
                return null;
            }
            $kept = self::jpegBlock($code, substr($bytes, $at + 2, $size - 2));
            $at += $size;
            if (null !== $kept) {
                if (!$heldWritten && 0xE0 !== $code) {
                    $out .= self::jpegSegment(0xE1, self::orientationExif($orientation));
                    $heldWritten = true;
                }
                $out .= self::jpegSegment($code, $kept);
            }
            if (0xDA === $code) {
                $next = self::scanEnd($bytes, $at);
                if (null === $next) {
                    return null;
                }
                $out .= substr($bytes, $at, $next - $at);
                [$at, $scanned] = [$next, true];
            }
        }
    }

    public static function png(string $bytes): ?string
    {
        if ("\x89PNG\r\n\x1a\n" !== substr($bytes, 0, 8)) {
            return null;
        }
        [$out, $at] = [substr($bytes, 0, 8), 8];
        while ($at + 12 <= \strlen($bytes)) {
            $size = self::u32be($bytes, $at);
            $type = substr($bytes, $at + 4, 4);
            if ($size > 0x7FFFFFFF || $at + 12 + $size > \strlen($bytes) || 1 !== preg_match('/^[A-Za-z]{4}$/D', $type)) {
                return null;
            }
            // A critical chunk (its first letter upper case) is what the picture is; an ancillary one only if drawn.
            if (strtoupper($type[0]) === $type[0] || \in_array($type, self::PNG_DRAWN, true)) {
                $out .= substr($bytes, $at, 12 + $size);
            }
            $at += 12 + $size;
            if ('IEND' === $type) {
                return $out;
            }
        }

        return null;
    }

    public static function webp(string $bytes): ?string
    {
        if ('RIFF' !== substr($bytes, 0, 4) || 'WEBP' !== substr($bytes, 8, 4)) {
            return null;
        }
        $end = 8 + self::u32le($bytes, 4);
        if ($end > \strlen($bytes) || $end < 12) {
            return null;
        }
        [$body, $at] = ['', 12];
        while ($at < $end) {
            if ($at + 8 > $end) {
                return null;
            }
            $type = substr($bytes, $at, 4);
            $size = self::u32le($bytes, $at + 4);
            if ($at + 8 + $size > $end) {
                return null;
            }
            $data = substr($bytes, $at + 8, $size);
            $at += 8 + $size + $size % 2;
            if (!\in_array($type, self::WEBP_DRAWN, true)) {
                continue;
            }
            if ('VP8X' === $type && '' !== $data) {
                $data[0] = \chr(\ord($data[0]) & ~self::WEBP_METADATA_FLAGS);
            }
            $body .= $type.pack('V', $size).$data.(1 === $size % 2 ? "\x00" : '');
        }

        return 'RIFF'.pack('V', 4 + \strlen($body)).'WEBP'.$body;
    }

    /** A JPEG block's data to keep, or null: the frame, its tables and scans; JFIF without its thumbnail; ICC; Adobe's colour transform. */
    private static function jpegBlock(int $code, string $data): ?string
    {
        return match (true) {
            0xE0 === $code => str_starts_with($data, "JFIF\x00") && \strlen($data) >= 14 ? substr($data, 0, 12)."\x00\x00" : null,
            0xE2 === $code => str_starts_with($data, "ICC_PROFILE\x00") ? $data : null,
            0xEE === $code => str_starts_with($data, 'Adobe') ? $data : null,
            // SOF0-15 with DHT, JPG and DAC among them; then SOS, DQT, DNL, DRI, DHP, EXP.
            $code >= 0xC0 && $code <= 0xCF, $code >= 0xDA && $code <= 0xDF => $data,
            default => null,
        };
    }

    /**
     * @return array{int<0, 255>, int}|null the marker's code and where its block starts, fill bytes passed over; null when no
     *                                      marker is where one is due
     */
    private static function jpegMarker(string $bytes, int $at): ?array
    {
        if ($at >= \strlen($bytes) || "\xFF" !== $bytes[$at]) {
            return null;
        }
        while ($at < \strlen($bytes) && "\xFF" === $bytes[$at]) {
            ++$at;
        }

        return $at < \strlen($bytes) ? [\ord($bytes[$at]), $at + 1] : null;
    }

    /** Where the scan starting here ends: the first 0xFF opening a marker that is not a stuffed byte or a restart. */
    private static function scanEnd(string $bytes, int $at): ?int
    {
        while (false !== ($ff = strpos($bytes, "\xFF", $at))) {
            if ($ff + 1 >= \strlen($bytes)) {
                return null;
            }
            $next = \ord($bytes[$ff + 1]);
            if (0xFF === $next) {
                $at = $ff + 1;
            } elseif (0x00 === $next || ($next >= 0xD0 && $next <= 0xD7)) {
                $at = $ff + 2;
            } else {
                return $ff;
            }
        }

        return null;
    }

    /** @param int<0, 255> $code */
    private static function jpegSegment(int $code, string $data): string
    {
        return "\xFF".\chr($code).pack('n', \strlen($data) + 2).$data;
    }

    /** An EXIF block holding one tag, how the phone was held: big-endian TIFF, one IFD entry, no next IFD. */
    private static function orientationExif(int $orientation): string
    {
        return "Exif\x00\x00MM\x00\x2A".pack('N', 8).pack('n', 1).pack('nnN', 0x0112, 3, 1).pack('nn', $orientation, 0).pack('N', 0);
    }

    private static function u16(string $bytes, int $at): int
    {
        return \ord($bytes[$at]) << 8 | \ord($bytes[$at + 1]);
    }

    private static function u32be(string $bytes, int $at): int
    {
        return self::u16($bytes, $at) << 16 | self::u16($bytes, $at + 2);
    }

    private static function u32le(string $bytes, int $at): int
    {
        return \ord($bytes[$at]) | \ord($bytes[$at + 1]) << 8 | \ord($bytes[$at + 2]) << 16 | \ord($bytes[$at + 3]) << 24;
    }
}
