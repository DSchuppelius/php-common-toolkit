<?php
/*
 * Created on   : Thu Dec 03 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : CodeSymbolGuardTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests;

use CommonToolkit\Helper\FileSystem\File;
use PHPUnit\Framework\TestCase;

/**
 * Keine Symbole in Code und Kommentaren (Regel vom 17.09.2026, Scan
 * 03.12.2026 K3-16): Pfeile, Rahmenzeichen, Haken, Kreuze, Warnzeichen und
 * Emoji ueberleben Pipes, Logdateien und ASCII-Ziele nicht zuverlaessig -
 * `->` statt Pfeil, Statusworte statt Zeichen.
 *
 * Bewacht sind die Zeichenbereiche ohne Ausnahme. Nicht bewacht: Testdaten
 * unter tests/ (Eingaben, die ein Beleg enthalten kann) und Zeichentabellen
 * in Kommentaren (Faltungstabelle und Mojibake-Beispiel im StringHelper).
 */
final class CodeSymbolGuardTest extends TestCase {
    /** Pfeile, Rahmenzeichen, Symbole/Dingbats (Haken, Kreuz, Warnzeichen, Stern), Emoji. */
    private const FORBIDDEN = '/[\x{2190}-\x{21FF}\x{2500}-\x{257F}\x{2600}-\x{27BF}\x{1F000}-\x{1FFFF}]/u';

    private const DIRECTORIES = ['src', 'bin'];

    public function test_kein_pfeil_haken_oder_emoji_im_code(): void {
        $root = dirname(__DIR__);
        $findings = [];

        foreach (self::DIRECTORIES as $directory) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $directory, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                $source = File::read($file->getPathname());
                if (preg_match(self::FORBIDDEN, $source) !== 1) {
                    continue;
                }
                foreach (explode("\n", $source) as $index => $line) {
                    if (preg_match(self::FORBIDDEN, $line) === 1) {
                        $findings[] = substr($file->getPathname(), strlen($root) + 1) . ':' . ($index + 1);
                    }
                }
            }
        }

        $this->assertSame([], $findings, 'Symbol im Code - "->" statt Pfeil, Statuswort statt Zeichen');
    }
}
