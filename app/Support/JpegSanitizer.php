<?php

namespace App\Support;

use GdImage;
use InvalidArgumentException;

class JpegSanitizer
{
    public function sanitize(string $bytes, ?int $maxDimension = null): string
    {
        [$clean, $orientation, $profiles] = $this->inspect($bytes);
        $image = $this->decode($bytes);
        if ($orientation === 1 && ($maxDimension === null || max(imagesx($image), imagesy($image)) <= $maxDimension)) {
            return $clean;
        }
        if (in_array($orientation, [2, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        } elseif ($orientation === 4) {
            imageflip($image, IMG_FLIP_VERTICAL);
        }
        $angle = match ($orientation) {
            3 => 180,
            5, 8 => 90,
            6, 7 => -90,
            default => 0,
        };
        if ($angle !== 0) {
            $image = imagerotate($image, $angle, 0);
            if (! $image instanceof GdImage) {
                throw new InvalidArgumentException('The JPEG could not be oriented.');
            }
        }
        if ($maxDimension !== null && max(imagesx($image), imagesy($image)) > $maxDimension) {
            $ratio = $maxDimension / max(imagesx($image), imagesy($image));
            $image = imagescale($image, max(1, (int) round(imagesx($image) * $ratio)), max(1, (int) round(imagesy($image) * $ratio)));
            if (! $image instanceof GdImage) {
                throw new InvalidArgumentException('The JPEG could not be resized.');
            }
        }
        ob_start();
        try {
            if (! imagejpeg($image, null, 85)) {
                throw new InvalidArgumentException('The JPEG could not be encoded.');
            }
            $encoded = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
        $encoded = substr($encoded, 0, 2).$profiles.substr($encoded, 2);
        $this->assertSafe($encoded);

        return $encoded;
    }

    public function assertSafe(string $bytes): void
    {
        [$clean] = $this->inspect($bytes);
        if ($clean !== $bytes) {
            throw new InvalidArgumentException('The JPEG contains EXIF metadata.');
        }
        $this->decode($bytes);
    }

    private function decode(string $bytes): GdImage
    {
        $image = @imagecreatefromstring($bytes);
        if (! $image instanceof GdImage) {
            throw new InvalidArgumentException('The JPEG could not be decoded.');
        }

        return $image;
    }

    /**
     * Inspect segments across all scans, preserving entropy data verbatim.
     * Reject trailing bytes rather than allowing appended metadata to bypass inspection.
     *
     * @return array{string, int, string}
     */
    private function inspect(string $bytes): array
    {
        if (! str_starts_with($bytes, "\xff\xd8")) {
            throw new InvalidArgumentException('Invalid JPEG header.');
        }
        $offset = 2;
        $length = strlen($bytes);
        $clean = "\xff\xd8";
        $orientation = null;
        $profiles = '';
        while ($offset < $length) {
            $start = $offset;
            if ($bytes[$offset++] !== "\xff") {
                throw new InvalidArgumentException('Invalid JPEG marker.');
            }
            while ($offset < $length && $bytes[$offset] === "\xff") {
                $offset++;
            }
            if ($offset >= $length) {
                break;
            }
            $marker = ord($bytes[$offset++]);
            if ($marker === 0xD9) {
                if ($offset !== $length) {
                    throw new InvalidArgumentException('Unexpected data after JPEG end.');
                }

                return [$clean.substr($bytes, $start, $offset - $start), $orientation ?? 1, $profiles];
            }
            if ($marker < 0xC0 || $marker === 0xD8 || ($marker >= 0xD0 && $marker <= 0xD7) || $offset + 2 > $length) {
                throw new InvalidArgumentException('Invalid JPEG segment.');
            }
            $size = ord($bytes[$offset]) * 256 + ord($bytes[$offset + 1]);
            if ($size < 2 || $size > $length - $offset) {
                throw new InvalidArgumentException('Truncated JPEG segment.');
            }
            $payload = substr($bytes, $offset + 2, $size - 2);
            $offset += $size;
            $segment = substr($bytes, $start, $offset - $start);
            if ($marker === 0xE1 && str_starts_with($payload, "Exif\0\0")) {
                $current = $this->orientation(substr($payload, 6));
                if ($orientation !== null && $current !== $orientation) {
                    throw new InvalidArgumentException('Conflicting JPEG orientations.');
                }
                $orientation = $current;
            } else {
                $clean .= $segment;
                if ($marker === 0xE2 && str_starts_with($payload, "ICC_PROFILE\0")) {
                    $profiles .= $segment;
                }
            }
            if ($marker === 0xDA) {
                $start = $offset;
                while ($offset < $length) {
                    if ($bytes[$offset] !== "\xff") {
                        $offset++;

                        continue;
                    }
                    $next = $offset + 1;
                    while ($next < $length && $bytes[$next] === "\xff") {
                        $next++;
                    }
                    if ($next >= $length) {
                        break;
                    }
                    $code = ord($bytes[$next]);
                    if ($code !== 0 && ($code < 0xD0 || $code > 0xD7)) {
                        break;
                    }
                    $offset = $next + 1;
                }
                $clean .= substr($bytes, $start, $offset - $start);
            }
        }

        throw new InvalidArgumentException('The JPEG is missing its end marker.');
    }

    private function orientation(string $tiff): int
    {
        $little = str_starts_with($tiff, 'II');
        if (! $little && ! str_starts_with($tiff, 'MM')) {
            throw new InvalidArgumentException('Invalid EXIF byte order.');
        }
        $read = function (int $offset, int $size) use ($tiff, $little): int {
            if ($offset < 0 || $offset + $size > strlen($tiff)) {
                throw new InvalidArgumentException('Truncated EXIF data.');
            }
            $value = unpack($size === 2 ? ($little ? 'v' : 'n') : ($little ? 'V' : 'N'), substr($tiff, $offset, $size));

            if ($value === false) {
                throw new InvalidArgumentException('Invalid EXIF integer.');
            }

            return $value[1];
        };
        if ($read(2, 2) !== 42) {
            throw new InvalidArgumentException('Invalid EXIF header.');
        }
        $directory = $read(4, 4);
        if ($directory < 8) {
            throw new InvalidArgumentException('Invalid EXIF directory.');
        }
        $count = $read($directory, 2);
        $read($directory + 2 + $count * 12, 4);
        $orientation = 1;
        $found = false;
        for ($index = 0; $index < $count; $index++) {
            $entry = $directory + 2 + $index * 12;
            if ($read($entry, 2) !== 0x112) {
                continue;
            }
            if ($found || $read($entry + 2, 2) !== 3 || $read($entry + 4, 4) !== 1) {
                throw new InvalidArgumentException('Invalid EXIF orientation.');
            }
            $orientation = $read($entry + 8, 2);
            if ($orientation < 1 || $orientation > 8) {
                throw new InvalidArgumentException('Invalid EXIF orientation.');
            }
            $found = true;
        }

        return $orientation;
    }
}
