<?php
/*
 * Created on   : Wed Dec 23 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ImageRedactHelperTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Helper\Media;

use CommonToolkit\Helper\Media\ImageRedactHelper;
use GdImage;
use Tests\Contracts\BaseTestCase;

/**
 * Schwärzen mit GD. Probe: 20x20 weiß; die Rechtecke sind relativ.
 */
class ImageRedactHelperTest extends BaseTestCase {
    protected function setUp(): void {
        parent::setUp();

        if (!function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('GD fehlt');
        }
    }

    public function test_supported_mime_types(): void {
        $this->assertTrue(ImageRedactHelper::supports('image/png'));
        $this->assertTrue(ImageRedactHelper::supports(' IMAGE/JPEG '));
        $this->assertTrue(ImageRedactHelper::supports('image/webp'));
        $this->assertFalse(ImageRedactHelper::supports('image/gif'));
        $this->assertFalse(ImageRedactHelper::supports(null));
    }

    public function test_png_area_becomes_black_and_the_rest_stays(): void {
        $redacted = ImageRedactHelper::redact($this->whiteImage('png'), 'image/png', [['x' => 0.0, 'y' => 0.0, 'w' => 0.5, 'h' => 0.5]]);

        $pixels = $this->decode($redacted);
        $this->assertSame(0, imagecolorat($pixels, 1, 1) & 0xFFFFFF, 'Der geschwärzte Bereich ist schwarz.');
        $this->assertSame(0, imagecolorat($pixels, 9, 9) & 0xFFFFFF);
        $this->assertSame(0xFFFFFF, imagecolorat($pixels, 10, 10) & 0xFFFFFF);
        $this->assertSame(0xFFFFFF, imagecolorat($pixels, 15, 15) & 0xFFFFFF, 'Außerhalb bleibt das Bild unverändert.');
    }

    public function test_rectangles_are_clamped_to_the_image(): void {
        $redacted = ImageRedactHelper::redact($this->whiteImage('png'), 'image/png', [
            ['x' => 0.75, 'y' => -0.5, 'w' => 2.0, 'h' => 0.75],
            ['x' => 0.5, 'y' => 0.5, 'w' => 0.0, 'h' => 0.5],
            ['x' => 'links', 'y' => 0.0, 'w' => 1.0, 'h' => 1.0],
            'kein Rechteck',
        ]);

        $pixels = $this->decode($redacted);
        $this->assertSame(0, imagecolorat($pixels, 19, 0) & 0xFFFFFF);
        $this->assertSame(0, imagecolorat($pixels, 15, 4) & 0xFFFFFF);
        $this->assertSame(0xFFFFFF, imagecolorat($pixels, 15, 5) & 0xFFFFFF);
        $this->assertSame(0xFFFFFF, imagecolorat($pixels, 5, 5) & 0xFFFFFF, 'Leere und ungültige Rechtecke schwärzen nichts.');
    }

    public function test_palette_png_is_redacted_black(): void {
        $image = imagecreate(20, 20);
        $this->assertInstanceOf(GdImage::class, $image);
        for ($i = 0; $i < 256; $i++) {
            imagecolorallocate($image, 255, $i, 255 - $i);
        }
        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();

        $pixels = $this->decode(ImageRedactHelper::redact($png, 'image/png', [['x' => 0, 'y' => 0, 'w' => 1, 'h' => 1]]));
        $this->assertSame(0, imagecolorat($pixels, 10, 10) & 0xFFFFFF);
    }

    public function test_jpeg_is_reencoded_without_metadata(): void {
        $jpeg = $this->withExif($this->whiteImage('jpeg'), 1);
        $this->assertStringContainsString('Exif', $jpeg);

        $redacted = ImageRedactHelper::redact($jpeg, 'image/jpeg', [['x' => 0.0, 'y' => 0.0, 'w' => 0.5, 'h' => 0.5]], 100);

        $this->assertNotNull($redacted);
        $this->assertStringNotContainsString('Exif', $redacted);
        $pixels = $this->decode($redacted);
        $this->assertLessThan(0x202020, imagecolorat($pixels, 2, 2) & 0xFFFFFF);
        $this->assertGreaterThan(0xE0E0E0, imagecolorat($pixels, 17, 17) & 0xFFFFFF);
    }

    public function test_exif_rotation_is_applied_before_redacting(): void {
        if (!function_exists('exif_read_data')) {
            $this->markTestSkipped('ext-exif fehlt');
        }
        // Rohbild 40x20 quer; Orientierung 6 zeigt es 20x40 hochkant.
        $image = imagecreatetruecolor(40, 20);
        imagefilledrectangle($image, 0, 0, 39, 19, (int) imagecolorallocate($image, 255, 255, 255));
        ob_start();
        imagejpeg($image, null, 100);
        $jpeg = $this->withExif((string) ob_get_clean(), 6);

        $pixels = $this->decode(ImageRedactHelper::redact($jpeg, 'image/jpeg', [['x' => 0.0, 'y' => 0.0, 'w' => 1.0, 'h' => 0.25]], 100));

        $this->assertSame([20, 40], [imagesx($pixels), imagesy($pixels)], 'Das Ergebnis ist aufgerichtet.');
        $this->assertLessThan(0x202020, imagecolorat($pixels, 10, 4) & 0xFFFFFF, 'Oberes Viertel des gezeigten Bildes ist schwarz.');
        $this->assertGreaterThan(0xE0E0E0, imagecolorat($pixels, 10, 30) & 0xFFFFFF);
    }

    public function test_webp_when_gd_supports_it(): void {
        if (!function_exists('imagewebp')) {
            $this->markTestSkipped('GD ohne WebP');
        }
        $pixels = $this->decode(ImageRedactHelper::redact($this->whiteImage('webp'), 'image/webp', [['x' => 0.0, 'y' => 0.0, 'w' => 0.5, 'h' => 0.5]]));

        $this->assertLessThan(0x202020, imagecolorat($pixels, 2, 2) & 0xFFFFFF);
    }

    public function test_unreadable_or_unsupported_input_gives_null(): void {
        $this->assertNull(ImageRedactHelper::redact('kein Bild', 'image/png', []));
        $this->assertNull(ImageRedactHelper::redact('', 'image/png', []));
        $this->assertNull(ImageRedactHelper::redact($this->whiteImage('png'), 'image/gif', []));
    }

    private function whiteImage(string $format): string {
        $image = imagecreatetruecolor(20, 20);
        imagefilledrectangle($image, 0, 0, 19, 19, (int) imagecolorallocate($image, 255, 255, 255));
        ob_start();
        match ($format) {
            'jpeg' => imagejpeg($image, null, 100),
            'webp' => imagewebp($image),
            default => imagepng($image),
        };

        return (string) ob_get_clean();
    }

    /** Minimales EXIF-APP1 direkt hinter SOI: TIFF-Kopf, ein Eintrag Orientation. */
    private function withExif(string $jpeg, int $orientation): string {
        $tiff = 'MM' . pack('n', 42) . pack('N', 8) . pack('n', 1)
            . pack('nnNnn', 0x0112, 3, 1, $orientation, 0) . pack('N', 0);
        $payload = "Exif\0\0" . $tiff;

        return substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload . substr($jpeg, 2);
    }

    private function decode(?string $bytes): GdImage {
        $this->assertNotNull($bytes);
        $image = imagecreatefromstring($bytes);
        $this->assertInstanceOf(GdImage::class, $image);

        return $image;
    }
}
