<?php
/*
 * Created on   : Wed Dec 23 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ImageRedactHelper.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\Helper\Media;

use CommonToolkit\Helper\FileSystem\File;
use GdImage;
use Throwable;

/**
 * Schwärzt Bereiche eines Rasterbildes (Bildschirmfoto, Foto): Die Bildpunkte
 * unter den Rechtecken werden schwarz, das Bild neu kodiert — damit fallen auch
 * die Metadaten weg (EXIF, Kommentare). Eine Überdeckung im Browser wäre keine
 * Schwärzung; das Ergebnis ersetzt das Original.
 *
 * Koordinaten sind relativ (0 bis 1) zum aufgerichteten Bild, wie ein Browser
 * es zeigt; die EXIF-Drehung eines JPEG wird deshalb vorher angewandt. Braucht
 * ext-gd (WebP nur, wenn GD es kann), für die Drehung ext-exif — beides wird
 * zur Laufzeit geprüft.
 */
class ImageRedactHelper {
    public const SUPPORTED_MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    public static function supports(?string $mime): bool {
        return in_array(strtolower(trim((string) $mime)), self::SUPPORTED_MIME_TYPES, true);
    }

    /**
     * @param array<mixed> $rects Relative Rechtecke `['x' => …, 'y' => …, 'w' => …, 'h' => …]`; was über das Bild
     *                            hinausragt, wird abgeschnitten, Einträge ohne vier Zahlen entfallen.
     * @param int $jpegQuality Qualität der neuen JPEG-Kodierung (0 bis 100).
     * @return string|null Das neu kodierte Bild; null, wenn GD fehlt, das Format nicht unterstützt ist oder sich das Bild nicht lesen oder schreiben ließ.
     */
    public static function redact(string $bytes, string $mime, array $rects, int $jpegQuality = 92): ?string {
        $mime = strtolower(trim($mime));
        if (!self::supports($mime) || $bytes === '' || !function_exists('imagecreatefromstring')) {
            return null;
        }
        $image = @imagecreatefromstring($bytes);
        if (!$image instanceof GdImage) {
            return null;
        }
        if ($mime === 'image/jpeg') {
            $image = self::orient($image, $bytes);
            if ($image === null) {
                return null;
            }
        }

        // Bei voller Palette lieferte imagecolorallocate() keinen Farbindex für Schwarz.
        if (!imageistruecolor($image)) {
            imagepalettetotruecolor($image);
        }
        imagesavealpha($image, true);

        $width = imagesx($image);
        $height = imagesy($image);
        $black = (int) imagecolorallocate($image, 0, 0, 0);
        foreach ($rects as $rect) {
            if (!is_array($rect) || !is_numeric($rect['x'] ?? null) || !is_numeric($rect['y'] ?? null) || !is_numeric($rect['w'] ?? null) || !is_numeric($rect['h'] ?? null)) {
                continue;
            }
            $x = (float) $rect['x'];
            $y = (float) $rect['y'];
            $x1 = (int) floor(self::unit($x) * $width);
            $y1 = (int) floor(self::unit($y) * $height);
            $x2 = (int) ceil(self::unit($x + (float) $rect['w']) * $width);
            $y2 = (int) ceil(self::unit($y + (float) $rect['h']) * $height);
            if ($x2 > $x1 && $y2 > $y1) {
                imagefilledrectangle($image, $x1, $y1, $x2 - 1, $y2 - 1, $black);
            }
        }

        ob_start();
        try {
            $written = match ($mime) {
                'image/jpeg' => imagejpeg($image, null, max(0, min(100, $jpegQuality))),
                'image/png' => imagepng($image),
                default => function_exists('imagewebp') && imagewebp($image),
            };
        } finally {
            $out = (string) ob_get_clean();
        }

        return $written && $out !== '' ? $out : null;
    }

    private static function unit(float $value): float {
        return is_finite($value) ? max(0.0, min(1.0, $value)) : 0.0;
    }

    /**
     * EXIF-Drehung anwenden, damit die Koordinaten zum gezeigten Bild passen.
     * Ohne ext-exif oder EXIF bleibt das Bild, wie es ist; null nur, wenn die
     * Datei zum Lesen der EXIF-Daten nicht angelegt werden konnte.
     */
    private static function orient(GdImage $image, string $bytes): ?GdImage {
        if (!function_exists('exif_read_data')) {
            return $image;
        }
        try {
            $exif = File::withTemp($bytes, static fn (string $path): array|false => @exif_read_data($path), 'redact-exif-', 'jpg');
        } catch (Throwable) {
            return null;
        }
        $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        }
        $angle = match ($orientation) {
            3, 4 => 180,
            5, 6 => -90,
            7, 8 => 90,
            default => 0,
        };
        if ($angle === 0) {
            return $image;
        }
        $rotated = imagerotate($image, $angle, 0);

        return $rotated instanceof GdImage ? $rotated : $image;
    }
}
