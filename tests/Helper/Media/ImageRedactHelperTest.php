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

use CommonToolkit\Helper\FileSystem\File;
use CommonToolkit\Helper\Media\ImageRedactHelper;
use GdImage;
use Symfony\Component\Process\Process;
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

    /**
     * Rohbild je EXIF-Ausrichtung so gebaut, dass es aufgerichtet immer
     * dasselbe zeigt: 32x16, oben links rot.
     */
    public function test_every_exif_orientation_is_redacted_where_it_is_shown(): void {
        if (!function_exists('exif_read_data')) {
            $this->markTestSkipped('ext-exif fehlt');
        }
        foreach (range(1, 8) as $orientation) {
            [$width, $height] = $orientation < 5 ? [32, 16] : [16, 32];
            $raw = imagecreatetruecolor($width, $height);
            for ($y = 0; $y < 16; $y++) {
                for ($x = 0; $x < 32; $x++) {
                    [$rawX, $rawY] = match ($orientation) {
                        1 => [$x, $y],
                        2 => [$width - 1 - $x, $y],
                        3 => [$width - 1 - $x, $height - 1 - $y],
                        4 => [$x, $height - 1 - $y],
                        5 => [$y, $x],
                        6 => [$y, $height - 1 - $x],
                        7 => [$width - 1 - $y, $height - 1 - $x],
                        8 => [$width - 1 - $y, $x],
                    };
                    imagesetpixel($raw, $rawX, $rawY, $x < 16 && $y < 8 ? 0xFF0000 : 0xFFFFFF);
                }
            }
            ob_start();
            imagejpeg($raw, null, 100);
            $jpeg = $this->withExif((string) ob_get_clean(), $orientation);

            $shown = $this->decode(ImageRedactHelper::redact($jpeg, 'image/jpeg', [], 100));
            $this->assertSame([32, 16], [imagesx($shown), imagesy($shown)], "Ausrichtung $orientation");
            $this->assertGreaterThan(0xE00000, imagecolorat($shown, 4, 4) & 0xFFFFFF, "Ausrichtung $orientation: oben links rot");
            $this->assertLessThan(0x3000, imagecolorat($shown, 4, 4) & 0xFFFF, "Ausrichtung $orientation: oben links rot");

            $pixels = $this->decode(ImageRedactHelper::redact($jpeg, 'image/jpeg', [['x' => 0.0, 'y' => 0.0, 'w' => 0.5, 'h' => 0.5]], 100));
            for ($y = 0; $y < 16; $y++) {
                for ($x = 0; $x < 32; $x++) {
                    $color = imagecolorat($pixels, $x, $y);
                    $this->assertFalse(($color >> 16 & 0xFF) > 0x80 && ($color & 0xFF) < 0x60, "Ausrichtung $orientation: Rest von Rot an $x/$y");
                }
            }
            $this->assertGreaterThan(0xE0E0E0, imagecolorat($pixels, 28, 12) & 0xFFFFFF);
        }
    }

    /**
     * Ohne ext-exif ist die Drehung unbekannt: Ein geschwärztes Bild, dessen Balken an der
     * falschen Stelle sitzt, wäre schlimmer als keins.
     */
    public function test_jpeg_with_exif_is_refused_without_the_extension(): void {
        $jpeg = $this->whiteImage('jpeg');
        $cases = ['mit' => $this->withExif($jpeg, 6), 'ohne' => $jpeg];
        $script = 'require $argv[1];
            if (function_exists("exif_read_data")) { exit(9); }
            $result = CommonToolkit\Helper\Media\ImageRedactHelper::redact(file_get_contents($argv[2]), "image/jpeg", []);
            echo $result === null ? "abgelehnt" : "geschwaerzt";';

        $results = [];
        foreach ($cases as $name => $bytes) {
            $results[$name] = File::withTemp($bytes, function (string $path) use ($script): string {
                $process = new Process([PHP_BINARY, '-d', 'disable_functions=exif_read_data', '-r', $script, dirname(__DIR__, 3) . '/vendor/autoload.php', $path]);
                $process->run();
                $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());

                return $process->getOutput();
            });
        }

        $this->assertSame(['mit' => 'abgelehnt', 'ohne' => 'geschwaerzt'], $results);
    }

    public function test_image_dimensions_are_limited_before_decoding(): void {
        $png = $this->whiteImage('png');

        $this->assertNull(ImageRedactHelper::redact($png, 'image/png', [], 92, 399));
        $this->assertNotNull(ImageRedactHelper::redact($png, 'image/png', [], 92, 400));
        $this->assertNotNull(ImageRedactHelper::redact($png, 'image/png', [], 92, null));

        // Nur der Kopf sagt 30000x30000; dekodiert würden daraus 3,6 GB.
        $header = 'IHDR' . pack('NNC5', 30000, 30000, 8, 2, 0, 0, 0);
        $large = substr($png, 0, 8) . pack('N', 13) . $header . pack('N', crc32($header)) . substr($png, 33);
        $before = memory_get_peak_usage(true);
        $this->assertNull(ImageRedactHelper::redact($large, 'image/png', []));
        $this->assertLessThan(50 * 1024 * 1024, memory_get_peak_usage(true) - $before);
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
