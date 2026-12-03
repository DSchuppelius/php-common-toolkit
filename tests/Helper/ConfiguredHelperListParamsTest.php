<?php
/*
 * Created on   : Thu Dec 03 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ConfiguredHelperListParamsTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Helper;

use CommonToolkit\Helper\Shell;
use InvalidArgumentException;
use Tests\Contracts\BaseTestCase;
use Tests\Support\ListParamsProbe;

/**
 * Listen als Platzhalterwert: ein Argument je Element, ohne Deutung des Inhalts -
 * auch dann, wenn ein Element wie eine fertig gequotete Tokenfolge aussieht.
 */
final class ConfiguredHelperListParamsTest extends BaseTestCase {
    /** Sieht aus wie drei fertig gequotete Argumente, ist aber EIN Dateiname. */
    private const LOOKALIKE = "'a' '-o' '/tmp/elsewhere'";

    public function test_command_takes_one_argument_per_list_element(): void {
        $command = ListParamsProbe::command('list-probe', ['[INPUT]' => ['/tmp/a.tif', '/tmp/b c.tif', "/tmp/o'brien.tif"], '[OUTPUT]' => '/tmp/out.tif']);

        self::assertNotNull($command);
        self::assertSame('4', $this->argumentCount($command));
    }

    public function test_command_keeps_a_quoted_looking_list_element_as_one_argument(): void {
        $command = ListParamsProbe::command('list-probe', ['[INPUT]' => [self::LOOKALIKE], '[OUTPUT]' => '/tmp/out.tif']);

        self::assertNotNull($command);
        self::assertStringContainsString(escapeshellarg(self::LOOKALIKE), $command);
        self::assertSame('2', $this->argumentCount($command));
    }

    public function test_argv_spreads_list_and_keeps_elements_verbatim(): void {
        $argv = ListParamsProbe::argv('list-probe', ['[INPUT]' => [self::LOOKALIKE, 'second'], '[OUTPUT]' => 'out']);

        self::assertNotNull($argv);
        self::assertSame(['-r', 'echo $argc - 1;', '--', self::LOOKALIKE, 'second', 'out'], array_slice($argv, 1));
    }

    public function test_argv_rejects_list_in_embedded_placeholder(): void {
        $this->expectException(InvalidArgumentException::class);
        ListParamsProbe::argv('list-embedded', ['[INPUT]' => ['a', 'b']]);
    }

    private function argumentCount(string $command): string {
        $output = [];
        $code = 0;
        self::assertTrue(Shell::executeShellCommand($command, $output, $code, timeout: Shell::TIMEOUT_PROBE));

        return trim(implode("\n", $output));
    }
}
