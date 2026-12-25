<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ParseLineLinearTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Helper\CSV;

use CommonToolkit\Helper\Data\CSV\StringHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Contracts\BaseTestCase;

/**
 * parseLineToFields() liest eine Zeile in linearer Zeit und zerlegt sie wie
 * die frühere Fassung, die je Enclosure Feldanfang und Zeilenrest neu prüfte.
 * Auch ein offenes Feld über viele physische Zeilen kostet lineare Zeit.
 */
class ParseLineLinearTest extends BaseTestCase {
    /**
     * @return array<string, array{0: string}>
     */
    public static function longLines(): array {
        return [
            'verdoppelte Enclosures' => ['"a' . str_repeat('""', 500_000) . '";b'],
            'Enclosure vor Umbruch' => ['"a' . str_repeat("\"\"\n", 330_000) . '";b'],
            'Enclosure vor Leerraum' => ['"a' . str_repeat('"" ', 330_000) . '";b'],
            'Enclosure vor Trennzeichen' => ['"a' . str_repeat('"";', 330_000) . '";b'],
            'lange öffnende Folge' => [str_repeat('"', 400_001) . 'a' . str_repeat(' "";', 150_000) . '";b'],
            'Leerraum vor dem Feld' => [str_repeat(' ', 500_000) . '"' . str_repeat('""', 250_000) . '"'],
        ];
    }

    #[DataProvider('longLines')]
    public function test_long_line_is_read_in_linear_time(string $line): void {
        $start = self::cpuSeconds();
        $fields = StringHelper::parseLineToFields($line, ';', '"');
        $seconds = self::cpuSeconds() - $start;

        $this->assertSame($line, implode(';', $fields));
        $this->assertLessThan(2.0, $seconds);
    }

    public function test_open_field_over_many_lines_is_joined_in_linear_time(): void {
        $lines = ['a;"offen', ...array_fill(0, 40_000, 'Zeile mit ""Text"";1'), 'Ende";b', 'c;d'];

        $start = self::cpuSeconds();
        $logical = iterator_to_array(StringHelper::iterateLogicalLines($lines, ';'), false);
        $seconds = self::cpuSeconds() - $start;

        $this->assertSame([implode("\n", array_slice($lines, 0, -1)), 'c;d'], $logical);
        $this->assertLessThan(3.0, $seconds);
    }

    public function test_joined_lines_match_check_of_the_whole_buffer(): void {
        mt_srand(4180);
        $alphabet = ['"', '"', '"', ';', ',', ' ', 'a', '1'];
        for ($run = 0; $run < 3_000; $run++) {
            $lines = [];
            for ($count = mt_rand(1, 6); $count > 0; $count--) {
                $line = '';
                for ($i = mt_rand(0, 7); $i > 0; $i--) {
                    $line .= $alphabet[mt_rand(0, count($alphabet) - 1)];
                }
                $lines[] = $line;
            }

            $expected = [];
            $buffer = '';
            foreach ($lines as $line) {
                $buffer .= ($buffer !== '' ? "\n" : '') . $line;
                if (!StringHelper::hasMultilineFields($buffer, ';')) {
                    $expected[] = $buffer;
                    $buffer = '';
                }
            }
            if (trim($buffer) !== '') {
                $expected[] = $buffer;
            }

            $this->assertSame($expected, iterator_to_array(StringHelper::iterateLogicalLines($lines, ';'), false), (string) json_encode($lines));
        }
    }

    public function test_result_matches_char_by_char_reference(): void {
        mt_srand(20261225);
        $alphabet = ['"', '"', '"', '"', ';', ';', ',', "\t", ' ', ' ', "\n", "\r", 'a', '1', "'", "\0", 'ü'];
        $delimiters = [';', ';', ';', ',', "\t", ' '];
        $valid = 0;
        for ($run = 0; $run < 30_000; $run++) {
            $line = '';
            for ($i = mt_rand(0, mt_rand(0, 1) === 1 ? 9 : 22); $i > 0; $i--) {
                $line .= $alphabet[mt_rand(0, count($alphabet) - 1)];
            }
            $delimiter = $delimiters[mt_rand(0, count($delimiters) - 1)];
            if (preg_match('/(?:^|[' . $delimiter . '])[ \t]*"(?:"")+(?!")/', $line) === 1) {
                continue; // ungerade Folge ab drei: zuerst nach RFC 4180 gelesen (DecodeTest)
            }

            $expected = $this->referenceFields($line, $delimiter, '"');
            try {
                $actual = StringHelper::parseLineToFields($line, $delimiter, '"');
                $valid++;
            } catch (RuntimeException) {
                $actual = null;
            }
            $this->assertSame($expected, $actual, 'Zeile ' . json_encode($line) . ' Trennzeichen ' . json_encode($delimiter));
        }
        $this->assertGreaterThan(5_000, $valid);
    }

    public function test_messages_do_not_quote_the_line(): void {
        $message = null;
        try {
            StringHelper::parseLineToFields('Erika Muster;Geheim"text;1', ';', '"');
        } catch (RuntimeException $e) {
            $message = $e->getMessage();
        }

        $this->assertNotNull($message);
        $this->assertStringContainsString('Index 19', $message);
        $this->assertStringNotContainsString('Geheim', $message);
        $this->assertStringNotContainsString('text', $message);
    }

    /**
     * Die Zerlegung Zeichen für Zeichen bis v2.25.1; null = Zeile abgelehnt.
     *
     * @return list<string>|null
     */
    private function referenceFields(string $line, string $delimiter, string $enclosure): ?array {
        $result = [];
        $current = '';
        $inQuotes = false;
        $openedAt = -1;
        $outerSpace = str_replace($delimiter, '', " \t");
        $closingRun = static function (int $i, int $openedAt) use ($line, $enclosure): bool {
            $trailing = 0;
            for ($j = $i; $j >= $openedAt && $line[$j] === $enclosure; $j--) {
                $trailing++;
            }

            return $j < $openedAt || strspn($line, $enclosure, $openedAt) % 2 === 0 || $trailing % 2 === 1;
        };
        for ($i = 0, $len = strlen($line); $i < $len; $i++) {
            $char = $line[$i];
            $next = $line[$i + 1] ?? '';
            $prev = $i > 0 ? $line[$i - 1] : '';
            $current .= $char;
            if ($char === $enclosure) {
                if (!$inQuotes && ($prev === '' || $prev === $delimiter || trim(substr($current, 0, -1), $outerSpace) === '')) {
                    $inQuotes = true;
                    $openedAt = $i;
                    continue;
                }
                $rest = substr($line, $i + 1);
                $afterSpace = ltrim($rest, $outerSpace);
                $atEnd = $next === $delimiter || $next === '' || (($next === "\r" || $next === "\n") && trim($rest) === '');
                $atEnd = $atEnd || (str_contains($outerSpace, $next) && (str_starts_with($afterSpace, $delimiter) || trim($afterSpace) === ''));
                if ($inQuotes && $atEnd && $closingRun($i, $openedAt)) {
                    $inQuotes = false;
                    continue;
                }
                if ($inQuotes ? $prev === $delimiter && $next !== $enclosure : $prev !== $delimiter) {
                    return null;
                }
            }
            if ($char === $delimiter && !$inQuotes) {
                $result[] = substr($current, 0, -1);
                $current = '';
            }
        }
        if ($inQuotes) {
            return null;
        }
        if ($current !== '' || str_ends_with($line, $delimiter)) {
            $result[] = $current;
        }

        return $result;
    }
}
