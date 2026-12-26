<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : TestLocationGuardTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests;

use CommonToolkit\Helper\FileSystem\Files;
use PHPUnit\Framework\TestCase;

/**
 * Die Suite schließt tests/Contracts aus, weil dort nur Basisklassen und
 * Traits liegen. Eine Testklasse in diesem Ordner liefe nie.
 */
final class TestLocationGuardTest extends TestCase {
    public function test_no_test_class_lies_in_the_excluded_directory(): void {
        $this->assertNotSame([], Files::get(__DIR__ . '/Contracts', true, ['php']));
        $this->assertSame([], Files::get(__DIR__ . '/Contracts', true, ['php'], '/Test\.php$/'));
    }
}
