<?php
/*
 * Created on   : Sun Dec 27 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : HelperLoggerTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Helper;

use CommonToolkit\Helper\FileSystem\{File, Folder};
use ERRORToolkit\LoggerRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** Der gemeinsame Logger der Helfer aus HelperAbstract endet mit LoggerRegistry::resetLogger(). */
final class HelperLoggerTest extends TestCase {
    protected function setUp(): void {
        LoggerRegistry::resetLogger();
    }

    protected function tearDown(): void {
        LoggerRegistry::resetLogger();
    }

    public function test_reset_takes_back_a_logger_set_on_a_helper(): void {
        $logger = new NullLogger;
        File::setLogger($logger);
        $this->assertSame($logger, Folder::getLogger());
        $this->assertNull(LoggerRegistry::getLogger());

        LoggerRegistry::resetLogger();

        $this->assertNull(File::getLogger());
    }

    public function test_reset_takes_back_the_console_logger(): void {
        File::setLogger();
        $console = File::getLogger();
        $this->assertNotNull($console);
        File::setLogger();
        $this->assertSame($console, File::getLogger());

        LoggerRegistry::resetLogger();

        $this->assertNull(File::getLogger());
    }
}
