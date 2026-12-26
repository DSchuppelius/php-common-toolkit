<?php

declare(strict_types=1);

namespace Tests\Entities\CSV;

use CommonToolkit\Entities\CSV\{DataField, DataLine};
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\BaseTestCase;

final class TypedFieldTest extends BaseTestCase {
    public function test_integer_detection_and_conversion(): void {
        $field = new DataField('42');

        $this->assertFalse($field->isQuoted());
        $this->assertTrue($field->isInt());
        $this->assertEquals(42, $field->getTypedValue());
        $this->assertTrue($field->isFloat()); // Integer sind auch gültige Floats
        $this->assertFalse($field->isBool());
        $this->assertFalse($field->isDateTime());
    }

    public function test_float_detection_and_conversion(): void {
        $field = new DataField('3.14');

        $this->assertFalse($field->isQuoted());
        $this->assertTrue($field->isFloat());
        $this->assertEquals(3.14, $field->getTypedValue());
        $this->assertFalse($field->isInt());
        $this->assertFalse($field->isBool());
    }

    public function test_float_with_german_decimal_separator(): void {
        $field = new DataField('3,14');

        $this->assertTrue($field->isFloat());
        $this->assertEquals(3.14, $field->getTypedValue());
    }

    public function test_boolean_detection_and_conversion(): void {
        $trueValues = ['true', 'TRUE', 'yes', 'YES', 'on', 'ON'];
        $falseValues = ['false', 'FALSE', 'no', 'NO', 'off', 'OFF'];

        foreach ($trueValues as $value) {
            $field = new DataField($value);
            $this->assertTrue($field->isBool(), "'{$value}' should be detected as boolean");
            $this->assertTrue($field->getTypedValue(), "'{$value}' should convert to true");
        }

        foreach ($falseValues as $value) {
            $field = new DataField($value);
            $this->assertTrue($field->isBool(), "'{$value}' should be detected as boolean");
            $this->assertFalse($field->getTypedValue(), "'{$value}' should convert to false");
        }

        // Numerische Werte werden als Integer erkannt, nicht als Boolean
        $numericField = new DataField('1');
        $this->assertTrue($numericField->isInt());
        $this->assertFalse($numericField->isBool());
        $this->assertSame(1, $numericField->getTypedValue());

        $zeroField = new DataField('0');
        $this->assertTrue($zeroField->isInt());
        $this->assertFalse($zeroField->isBool());
        $this->assertSame(0, $zeroField->getTypedValue());
    }

    public function test_date_time_detection_and_conversion(): void {
        // ISO und deutsche Formate mit Standard (Germany)
        $germanTestCases = [
            '2025-12-22 15:30:00' => 'Y-m-d H:i:s',
            '2025-12-22T15:30:00' => 'Y-m-d\TH:i:s',
            '2025-12-22' => 'Y-m-d',
            '22.12.2025' => 'd.m.Y',
            '22.12.2025 15:30:00' => 'd.m.Y H:i:s',
            '22/12/2025' => 'd/m/Y',
        ];

        foreach ($germanTestCases as $value => $expectedFormat) {
            $field = new DataField($value);
            $this->assertTrue($field->isDateTime(), "'{$value}' should be detected as datetime");

            $dateTime = $field->getTypedValue();
            $this->assertInstanceOf(DateTimeImmutable::class, $dateTime);
        }

        // US-Format (m/d/Y) benötigt CountryCode::UnitedStatesOfAmerica
        $usField = new DataField('12/22/2025', '"', \CommonToolkit\Enums\CountryCode::UnitedStatesOfAmerica);
        $this->assertTrue($usField->isDateTime(), "'12/22/2025' should be detected as datetime with US locale");
        $this->assertInstanceOf(DateTimeImmutable::class, $usField->getTypedValue());
    }

    public function test_unix_timestamp_detection(): void {
        $timestamp = '1735225800'; // 2024-12-26 15:30:00 UTC (10-stelliger Timestamp)
        $field = new DataField($timestamp);

        $this->assertTrue($field->isDateTime());
        $dateTime = $field->getTypedValue();
        $this->assertInstanceOf(DateTimeImmutable::class, $dateTime);
        $this->assertEquals('2024-12-26', $dateTime->format('Y-m-d'));

        // Normale Integer (nicht Timestamp-Länge)
        $normalInt = new DataField('123');
        $this->assertTrue($normalInt->isInt());
        $this->assertFalse($normalInt->isDateTime());

        // Standard DateTime-Format
        $dateField = new DataField('2024-12-26');
        $this->assertTrue($dateField->isDateTime());
        $this->assertInstanceOf(DateTimeImmutable::class, $dateField->getTypedValue());
    }

    public function test_quoted_fields_return_null(): void {
        $field = new DataField('"42"');

        $this->assertTrue($field->isQuoted());
        $this->assertEquals('42', $field->getValue()); // String value bleibt verfügbar

        // Quoted Fields bleiben als Literal-String erhalten (keine Typisierung)
        $this->assertFalse($field->isInt());
        $this->assertFalse($field->isFloat());
        $this->assertFalse($field->isBool());
        $this->assertFalse($field->isDateTime());
    }

    public function test_empty_fields_return_null(): void {
        $field = new DataField('');

        $this->assertFalse($field->isQuoted());
        $this->assertTrue($field->isEmpty());

        // Type detection gibt false zurück für leere Fields
        $this->assertFalse($field->isInt());
        $this->assertFalse($field->isFloat());
        $this->assertFalse($field->isBool());
        $this->assertFalse($field->isDateTime());
    }

    public function test_custom_date_time_format(): void {
        $field = new DataField('26-12-2025');

        // strtotime erkennt dieses Format, also wird es als DateTime erkannt
        $this->assertTrue($field->isDateTime());
        $this->assertTrue($field->isDateTime('d-m-Y')); // Und auch mit custom Format

        $dateTime = $field->getTypedValue();
        $this->assertInstanceOf(DateTimeImmutable::class, $dateTime);
        $this->assertEquals('2025-12-26', $dateTime->format('Y-m-d'));
    }

    public function test_mixed_type_field(): void {
        // "1" wird als Integer erkannt (höchste Priorität)
        $field = new DataField('1');

        $this->assertTrue($field->isInt());     // Primärer Typ
        $this->assertTrue($field->isFloat());   // Integer sind auch gültige Floats
        $this->assertFalse($field->isBool());  // Wird nicht als Boolean erkannt (Integer hat Vorrang)

        $this->assertSame(1, $field->getTypedValue());

        // Echter Boolean-Wert
        $boolField = new DataField('true');
        $this->assertTrue($boolField->isBool());
        $this->assertFalse($boolField->isInt());
        $this->assertTrue($boolField->getTypedValue());
    }

    public function test_invalid_values(): void {
        $field = new DataField('not-a-number');

        $this->assertFalse($field->isInt());
        $this->assertFalse($field->isFloat());
        $this->assertFalse($field->isBool());
        $this->assertFalse($field->isDateTime());
    }

    public function test_typed_value_direct_access(): void {
        // Integer
        $field = new DataField('42');
        $this->assertSame(42, $field->getTypedValue());
        $this->assertTrue($field->isInt());

        // Float
        $field = new DataField('3.14');
        $this->assertSame(3.14, $field->getTypedValue());
        $this->assertTrue($field->isFloat());

        // German decimal
        $field = new DataField('3,14');
        $this->assertSame(3.14, $field->getTypedValue());

        // Boolean
        $field = new DataField('true');
        $this->assertSame(true, $field->getTypedValue());
        $this->assertTrue($field->isBool());

        // DateTime
        $field = new DataField('2025-12-22');
        $this->assertInstanceOf(DateTimeImmutable::class, $field->getTypedValue());

        // Quoted fields bleiben als Literal-String erhalten
        $field = new DataField('"42"');
        $this->assertSame('42', $field->getTypedValue());
        $this->assertFalse($field->isInt());

        // String fallback
        $field = new DataField('not-a-type');
        $this->assertSame('not-a-type', $field->getTypedValue());
        $this->assertTrue($field->isString());
    }

    // ==================== Zeitpunkte ohne passendes date()-Format (Nachscan 25.12.2026, N4-01) ====================

    /** @return array<string, array{string}> */
    public static function timestampsWithoutFormatProvider(): array {
        $values = [
            '2026-07-01 08:00:00 +0200',
            '2026-07-01T08:00:00Z',
            '2026-07-01T08:00:00+0200',
            '2026-07-01T08:00:00.000+02:00',
            '2026-07-01T08:00:00.123456789Z',
            '2026-07-01 08:00:00.5',
            '2026-07-01T08:00',
            '2026-07-01 08:00:00 UTC',
            '2026-07-01 08:00:00 CEST',
            '2026-07-01 Europe/Berlin',
            '2026-07-01 08:00 PM',
            // Belegnummer: strtotime() liest eine Zone
            '2026-07-01-15',
        ];

        return array_combine($values, array_map(static fn (string $value): array => [$value], $values));
    }

    #[DataProvider('timestampsWithoutFormatProvider')]
    public function test_a_timestamp_without_matching_format_keeps_its_text(string $value): void {
        $field = new DataField($value);

        $this->assertInstanceOf(DateTimeImmutable::class, $field->getTypedValue());
        $this->assertSame($value, $field->getValue());
        $this->assertSame(" {$value}\t", (new DataField(" {$value}\t"))->toString());
        $this->assertSame("\"{$value}\"", $field->withQuoted(true)->toString());
        $this->assertSame($value, $field->withQuoted(true)->withQuoted(false)->toString());
        $this->assertSame($value, (new DataField('x'))->withValue($value)->toString());

        $changed = new DataField('01.07.2026');
        $changed->setValue($value);
        $this->assertSame($value, $changed->toString());

        $line = "7;{$value};1,50;\"{$value}\"";
        $this->assertSame($line, DataLine::fromString($line, ';')->toString());
        $this->assertSame($line, (new DataLine(['7', $value, '1,50', "\"{$value}\""], ';'))->toString());
    }

    public function test_an_impossible_date_stays_text(): void {
        foreach (['2026-02-31', '2026-07-01T24:00:00', '2026-07-01 +1 week', '0000-00-00'] as $value) {
            $field = new DataField($value);
            $this->assertTrue($field->isString(), $value);
            $this->assertSame($value, $field->getValue());
        }
        $this->assertFalse((new DataField('"31.02.2026"'))->isDateTime('d.m.Y'));
        $this->assertTrue((new DataField('"28.02.2026"'))->isDateTime('d.m.Y'));
    }

    public function test_the_kept_text_does_not_outlive_its_value(): void {
        $field = new DataField('2026-07-01T08:00:00Z');

        $this->assertSame('02.07.2026', $field->withValue('02.07.2026')->getValue());
        $this->assertSame('Text', $field->withValue('Text')->getValue());
        $this->assertSame('2026-08-02 09:30:00', $field->withTypedValue(new DateTimeImmutable('2026-08-02 09:30:00'))->getValue());
        $this->assertSame('2026-07-01T08:00:00Z', $field->getValue());
    }

    /** Bisher stand dort die Uhrzeit des Laufs ("2026-07-01 14:41:22"). */
    public function test_a_date_with_excel_text_prefix_keeps_its_format(): void {
        $this->assertSame('2026-07-01', (new DataField("'2026-07-01"))->getValue());
        $this->assertSame('01.07.2026', (new DataField("'01.07.2026'"))->getValue());
        $this->assertSame('01.07.2026', (new DataField('x'))->withValue(' 01.07.2026 ')->getValue());
    }
}
