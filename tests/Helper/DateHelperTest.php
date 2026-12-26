<?php
/*
 * Created on   : Wed Apr 02 2025
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : DateHelperTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Helper;

use CommonToolkit\Enums\{CountryCode, DateTimeFormat, Month, Weekday};
use CommonToolkit\Helper\Data\DateHelper;
use DateInterval;
use DateTime;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\BaseTestCase;

class DateHelperTest extends BaseTestCase {
    public function test_get_last_day(): void {
        $this->assertEquals(31, DateHelper::getLastDay(2024, 1));
        $this->assertEquals(29, DateHelper::getLastDay(2024, 2)); // Schaltjahr
        $this->assertEquals(30, DateHelper::getLastDay(2024, 6));
    }

    public function test_is_leap_year(): void {
        $this->assertTrue(DateHelper::isLeapYear(2024));
        $this->assertFalse(DateHelper::isLeapYear(2023));
    }

    public function test_is_date(): void {
        $format = null;
        $this->assertTrue(DateHelper::isDate("2024-01-01", $format));
        $this->assertEquals(DateTimeFormat::ISO, $format);
        $this->assertFalse(DateHelper::isDate("29.02.2025 01:02", $format));
        $this->assertNull($format);
        $this->assertTrue(DateHelper::isDate("20250101", $format));
        $this->assertEquals(DateTimeFormat::ISO, $format);
        $this->assertTrue(DateHelper::isDate("01.01.2024", $format));
        $this->assertEquals(DateTimeFormat::DE, $format);
        $this->assertTrue(DateHelper::isDate("12/13/2024", $format));
        $this->assertEquals(DateTimeFormat::US, $format);
        $this->assertTrue(DateHelper::isDate("12/13/2024 01:02", $format));
        $this->assertEquals(DateTimeFormat::US, $format);
        $this->assertTrue(DateHelper::isDate("12/12/2024", $format));
        $this->assertEquals(DateTimeFormat::DE, $format);
        $this->assertFalse(DateHelper::isDate("invalid-date", $format));
        $this->assertNull($format);
    }

    public function test_is_valid_date(): void {
        $this->assertTrue(DateHelper::isValidDate('2024-02-29')); // Schaltjahr
        $this->assertFalse(DateHelper::isValidDate('2024-02-31')); // Ungültiger Tag
    }

    public function test_fix_date(): void {
        $this->assertEquals("01.01.2024", DateHelper::fixDate("1.1.2024"));
    }

    public function test_parse_flexible(): void {
        $this->assertInstanceOf(DateTimeImmutable::class, DateHelper::parseFlexible("01.01.2024"));
        $this->assertNull(DateHelper::parseFlexible("invalid"));
    }

    #[DataProvider('flexibleShortYearProvider')]
    public function test_parse_flexible_expands_a_two_digit_year(string $value, ?string $expected): void {
        $this->assertSame($expected, DateHelper::parseFlexible($value)?->format('Y-m-d'));
    }

    /** @return iterable<string, array{string, string|null}> */
    public static function flexibleShortYearProvider(): iterable {
        yield 'Punkte' => ['03.02.26', '2026-02-03'];
        yield 'Punkte ohne Nullfüllung' => ['3.2.26', '2026-02-03'];
        yield 'Schrägstriche' => ['03/02/26', '2026-02-03'];
        yield 'Bindestriche' => ['03-02-26', '2026-02-03'];
        yield 'ohne Trennzeichen' => ['030226', '2026-02-03'];
        yield 'voriges Jahrhundert' => ['31.12.99', '1999-12-31'];
        yield 'Jahrhundertwechsel' => ['01.01.00', '2000-01-01'];
        yield 'dreistelliges Jahr ist kein Datum' => ['03.02.026', null];
        yield 'einstelliges Jahr ist kein Datum' => ['03.02.6', null];
        yield 'unmöglicher Tag' => ['31.02.26', null];
        yield 'zwei Trennzeichen' => ['03.02-26', null];
        yield 'vierstellig, Punkte' => ['03.02.2026', '2026-02-03'];
        yield 'vierstellig, Schrägstriche' => ['03/02/2026', '2026-02-03'];
        yield 'vierstellig, Bindestriche' => ['03-02-2026', '2026-02-03'];
        yield 'vierstellig ohne Trennzeichen' => ['03022026', '2026-02-03'];
        yield 'ISO' => ['2026-02-03', '2026-02-03'];
        yield 'ISO ohne Trennzeichen' => ['20260203', '2026-02-03'];
    }

    /** Dieselbe Deutung wie parseDateTime(), nicht noch eine eigene. */
    public function test_parse_flexible_reads_short_years_like_parse_date_time(): void {
        foreach (['03.02.26', '31.12.69', '01.01.70', '31.12.99', '03-02-26'] as $value) {
            $this->assertSame(DateHelper::parseDateTime($value)?->format('Y-m-d'), DateHelper::parseFlexible($value)?->format('Y-m-d'), $value);
        }
    }

    public function test_parse_english_month_date(): void {
        $this->assertEquals('30.06.2025', DateHelper::parseEnglishMonthDate('30 JUN 2025')?->format('d.m.Y'));
        $this->assertEquals('01.06.2025', DateHelper::parseEnglishMonthDate('01 jun 2025')?->format('d.m.Y'));
        $this->assertEquals('01.06.2025', DateHelper::parseEnglishMonthDate('1 June 2025')?->format('d.m.Y'));
        $this->assertEquals('15.12.2024', DateHelper::parseEnglishMonthDate('15-Dec-2024')?->format('d.m.Y'));
        // Überlauf, unbekannter Monat, unvollständig und Leerwert -> null
        $this->assertNull(DateHelper::parseEnglishMonthDate('32 JUN 2025'));
        $this->assertNull(DateHelper::parseEnglishMonthDate('30 XYZ 2025'));
        $this->assertNull(DateHelper::parseEnglishMonthDate('01 JUN'));
        $this->assertNull(DateHelper::parseEnglishMonthDate(''));
    }

    public function test_add_subtract_days(): void {
        $date = new DateTimeImmutable('2024-01-01');
        $this->assertEquals('2024-01-06', DateHelper::addDays($date, 5)->format('Y-m-d'));
        $this->assertEquals('2023-12-27', DateHelper::subtractDays($date, 5)->format('Y-m-d'));
    }

    public function test_is_weekend(): void {
        $this->assertTrue(DateHelper::isWeekend(new DateTimeImmutable('2024-03-30'))); // Samstag
        $this->assertFalse(DateHelper::isWeekend(new DateTimeImmutable('2024-03-27'))); // Mittwoch
    }

    public function test_get_day_of_week(): void {
        $this->assertEquals("Monday", DateHelper::getDayOfWeek(new DateTimeImmutable('2024-04-01')));
    }

    public function test_diff_in_days(): void {
        $start = new DateTimeImmutable('2024-04-01');
        $end = new DateTimeImmutable('2024-04-06');
        $this->assertEquals(5, DateHelper::diffInDays($start, $end));
    }

    public function test_is_future_past_today(): void {
        $today = new DateTimeImmutable;
        $past = $today->sub(new DateInterval('P1D'));
        $future = $today->add(new DateInterval('P1D'));

        $this->assertTrue(DateHelper::isFuture($future));
        $this->assertTrue(DateHelper::isPast($past));
        $this->assertTrue(DateHelper::isToday($today));
    }

    public function test_german_to_iso(): void {
        $this->assertEquals("2024-01-01", DateHelper::formatDate("01.01.2024", DateTimeFormat::ISO));
        $this->assertEquals("2024-01-01", DateHelper::formatDate("01.01.2024 01:02", DateTimeFormat::ISO));
        $this->assertEquals("2024-01-01", DateHelper::formatDate("01.01.2024 01:02", DateTimeFormat::ISO, DateTimeFormat::DE, true));
        $this->assertEquals("2024-01-01T01:02:00", DateHelper::formatDate("01.01.2024 01:02", DateTimeFormat::ISO_DATETIME, DateTimeFormat::DE, true));
        $this->assertEquals("2024-01-01", DateHelper::germanToIso("01.01.2024 01:02:03"));
        $this->assertFalse(DateHelper::germanToIso("12/13/2024"));
    }

    public function test_iso_to_german(): void {
        $this->assertEquals("01.01.2024", DateHelper::formatDate("2024-01-01", DateTimeFormat::DE));
        $this->assertEquals("01.01.2024", DateHelper::formatDate("2024-01-01 01:02", DateTimeFormat::DE));
        $this->assertEquals("01.01.2024 01:02", DateHelper::formatDate("2024-01-01T01:02:03", DateTimeFormat::DE, DateTimeFormat::DE, true));
        $this->assertEquals("01.01.2024 01:02", DateHelper::isoToGerman("2024-01-01T01:02:03", true));
        $this->assertEquals("01.01.2024", DateHelper::isoToGerman("2024-01-01T01:02:03", false));
        $this->assertEquals("01.01.2024 00:00", DateHelper::isoToGerman("2024-01-01", true));
        $this->assertFalse(DateHelper::isoToGerman("01.02.2024 01:02", true));
    }

    public function test_add_to_date(): void {
        $this->assertEquals("2024-02-01", DateHelper::addToDate("2024-01-01", 0, 1, 0));
    }

    public function test_diff_detailed(): void {
        $start = new DateTimeImmutable('2024-01-01');
        $end = new DateTimeImmutable('2025-03-01');
        $diff = DateHelper::diffDetailed($start, $end);

        $this->assertEquals(1, $diff['years']);
        $this->assertEquals(2, $diff['months']);
        $this->assertEquals(0, $diff['days']);
        $this->assertEquals(425, $diff['total_days']);
        $this->assertEquals(60, $diff['weeks']);
    }

    public function test_is_between(): void {
        $start = new DateTimeImmutable('2024-01-01');
        $end = new DateTimeImmutable('2024-12-31');
        $this->assertTrue(DateHelper::isBetween(new DateTimeImmutable('2024-06-15'), $start, $end));
        $this->assertFalse(DateHelper::isBetween(new DateTimeImmutable('2023-12-31'), $start, $end));
    }

    public function test_get_month_and_weekday_enums(): void {
        $date = new DateTime('2024-04-16');
        $this->assertEquals(Month::APRIL, DateHelper::getMonth($date));
        $this->assertEquals(Weekday::TUESDAY, DateHelper::getWeekday($date));
    }

    public function test_get_localized_month_name(): void {
        $date = new DateTime('2024-04-16');
        $this->assertEquals('April', DateHelper::getLocalizedMonthName($date, 'de'));
    }

    // === Neue Tests für verschobene DateTime-Funktionen ===

    public function test_parse_date_time(): void {
        // ISO Format
        $result = DateHelper::parseDateTime('2024-12-22');
        $this->assertInstanceOf(\DateTimeImmutable::class, $result);
        $this->assertEquals('2024-12-22', $result->format('Y-m-d'));

        // Deutsche Formate
        $result = DateHelper::parseDateTime('22.12.2024');
        $this->assertInstanceOf(\DateTimeImmutable::class, $result);
        $this->assertEquals('2024-12-22', $result->format('Y-m-d'));

        $result = DateHelper::parseDateTime('22.12.2024 15:30:45');
        $this->assertInstanceOf(\DateTimeImmutable::class, $result);
        $this->assertEquals('2024-12-22 15:30:45', $result->format('Y-m-d H:i:s'));

        // Unix Timestamp
        $result = DateHelper::parseDateTime('1734800123');
        $this->assertInstanceOf(\DateTimeImmutable::class, $result);

        // Ungültiges Format
        $result = DateHelper::parseDateTime('invalid-date');
        $this->assertNull($result);
    }

    /**
     * Tag/Monat ohne Nullfüllung: Round-Trip bleibt exakt (auch gemischt gefüllt),
     * die Länderlogik (Germany -> Tag zuerst, USA -> Monat zuerst) bleibt erhalten,
     * und ungültige Kalendertage fallen weiterhin durch.
     */
    public function test_parse_date_time_accepts_time_without_seconds(): void {
        $this->assertSame('2026-02-01 10:30:00', DateHelper::parseDateTime('01.02.2026 10:30')?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-02-01 10:30:00', DateHelper::parseDateTime('1.2.2026 10:30', CountryCode::Germany)?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-02-01 10:30:00', DateHelper::parseDateTime('2026-02-01 10:30')?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-02-01 10:30:00', DateHelper::parseDateTime('01.02.26 10:30')?->format('Y-m-d H:i:s'));
        $this->assertNull(DateHelper::parseDateTime('01.02.2026 10:3'), 'Minuten brauchen zwei Stellen');
        $this->assertNull(DateHelper::parseDateTime('31.02.2026 10:30'), 'Ueberlauf bleibt ungueltig');
    }

    public function test_parse_date_time_accepts_single_digit_day_and_month(): void {
        $this->assertSame('2026-02-03', DateHelper::parseDateTime('3.2.2026')?->format('Y-m-d'));
        $this->assertSame('2026-02-03', DateHelper::parseDateTime('03.2.2026')?->format('Y-m-d'));
        $this->assertSame('2026-02-03', DateHelper::parseDateTime('3.02.2026')?->format('Y-m-d'));
        $this->assertSame('2026-02-03', DateHelper::parseDateTime('3/2/2026', CountryCode::Germany)?->format('Y-m-d'));
        $this->assertSame('2026-02-03', DateHelper::parseDateTime('2/3/2026', CountryCode::UnitedStatesOfAmerica)?->format('Y-m-d'));
        $this->assertSame('2026-02-03', DateHelper::parseDateTime('3.2.26')?->format('Y-m-d'));
        $this->assertSame('2026-02-03 09:05:07', DateHelper::parseDateTime('3.2.2026 09:05:07')?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-02-03', DateHelper::parseDateTime('2026-2-3')?->format('Y-m-d'));

        // Erkanntes Format reproduziert den Wert exakt (CSV-Originalformat-Rückformatierung)
        $this->assertSame('j.n.Y', DateHelper::detectDateTimeFormat('3.2.2026'));
        $this->assertSame('d.n.Y', DateHelper::detectDateTimeFormat('03.2.2026'));
        $this->assertSame('j/n/Y', DateHelper::detectDateTimeFormat('3/2/2026', CountryCode::Germany));
        $this->assertSame('n/j/Y', DateHelper::detectDateTimeFormat('2/3/2026', CountryCode::UnitedStatesOfAmerica));
        $this->assertSame('d.m.Y', DateHelper::detectDateTimeFormat('03.02.2026'), 'Nullgefüllt bleibt beim bisherigen Format');
        $this->assertTrue(DateHelper::isDateTime('3.2.2026'));

        // Ungültige Kalendertage bleiben null (kein Überlauf zum 3. März), Zeitteil ohne Nullfüllung nicht unterstützt
        $this->assertNull(DateHelper::parseDateTime('31.02.2026'));
        $this->assertNull(DateHelper::parseDateTime('31.2.2026'));
        $this->assertNull(DateHelper::detectDateTimeFormat('3.2.2026 9:05:07'));
        foreach (['07.03.2', '1.234,56', '1.2.3', '12.345', '3.2', '1.2.3456.7'] as $value) {
            $this->assertNull(DateHelper::parseDateTime($value), "'$value' ist kein Datum");
        }
    }

    public function test_parse_date_time_with_country_code(): void {
        // Deutschland: dd/mm/yyyy
        $result = DateHelper::parseDateTime('22/12/2024', CountryCode::Germany);
        $this->assertInstanceOf(\DateTimeImmutable::class, $result);
        $this->assertEquals('2024-12-22', $result->format('Y-m-d'));

        // USA: mm/dd/yyyy
        $result = DateHelper::parseDateTime('12/22/2024', CountryCode::UnitedStatesOfAmerica);
        $this->assertInstanceOf(\DateTimeImmutable::class, $result);
        $this->assertEquals('2024-12-22', $result->format('Y-m-d'));
    }

    public function test_detect_date_time_format(): void {
        // Standard Formate
        $this->assertEquals('Y-m-d', DateHelper::detectDateTimeFormat('2024-12-22'));
        $this->assertEquals('Y-m-d H:i:s', DateHelper::detectDateTimeFormat('2024-12-22 15:30:45'));
        $this->assertEquals('d.m.Y', DateHelper::detectDateTimeFormat('22.12.2024'));
        $this->assertEquals('d.m.Y H:i:s', DateHelper::detectDateTimeFormat('22.12.2024 15:30:45'));

        // Unix Timestamp
        $this->assertEquals('U', DateHelper::detectDateTimeFormat('1734800123'));

        // Unbekannt
        $this->assertNull(DateHelper::detectDateTimeFormat('invalid-date'));
    }

    public function test_detect_date_time_format_with_country_code(): void {
        // Deutschland: d/m/Y interpretiert als europäisch
        $format = DateHelper::detectDateTimeFormat('22/12/2024', CountryCode::Germany);
        $this->assertEquals('d/m/Y', $format);

        // USA: m/d/Y interpretiert als amerikanisch
        $format = DateHelper::detectDateTimeFormat('12/22/2024', CountryCode::UnitedStatesOfAmerica);
        $this->assertEquals('m/d/Y', $format);
    }

    public function test_is_date_time_string(): void {
        // Gültige DateTime-Strings
        $this->assertTrue(DateHelper::isDateTime('2024-12-22'));
        $this->assertTrue(DateHelper::isDateTime('22.12.2024'));
        $this->assertTrue(DateHelper::isDateTime('22.12.2024 15:30:45'));
        $this->assertTrue(DateHelper::isDateTime('1734800123'));

        // Mit spezifischem Format
        $this->assertTrue(DateHelper::isDateTime('22.12.2024', 'd.m.Y'));
        $this->assertFalse(DateHelper::isDateTime('2024-12-22', 'd.m.Y'));

        // Ungültige DateTime-Strings
        $this->assertFalse(DateHelper::isDateTime('invalid-date'));
        $this->assertFalse(DateHelper::isDateTime(''));
    }

    public function test_is_date_time_with_country_code(): void {
        // Deutschland
        $this->assertTrue(DateHelper::isDateTime('22/12/2024', null, CountryCode::Germany));

        // USA
        $this->assertTrue(DateHelper::isDateTime('12/22/2024', null, CountryCode::UnitedStatesOfAmerica));
    }

    public function test_expand_year(): void {
        $currentYear = (int) date('Y');
        $currentTwoDigit = $currentYear % 100;
        $pivot = ($currentTwoDigit + 50) % 100;
        $currentCentury = (int) floor($currentYear / 100) * 100;

        // Aktuelles Jahr
        $this->assertEquals($currentYear, DateHelper::expandYear($currentTwoDigit));

        // Jahre im 50-Jahres-Fenster (Zukunft)
        if ($pivot > $currentTwoDigit) {
            $this->assertEquals($currentCentury + ($pivot - 1), DateHelper::expandYear($pivot - 1));
            $this->assertEquals(($currentCentury - 100) + $pivot, DateHelper::expandYear($pivot));
        }

        // Bereits vierstellige Jahre werden unverändert zurückgegeben
        $this->assertEquals(2024, DateHelper::expandYear(2024));
        $this->assertEquals(-5, DateHelper::expandYear(-5));
    }

    public function test_expand_short_year_german_format(): void {
        // Deutsches Format mit zweistelligem Jahr
        $result = DateHelper::expandShortYear('1.1.26');
        $this->assertMatchesRegularExpression('/^\d{2}\.\d{2}\.\d{4}$/', $result);
        $this->assertEquals('01.01.2026', $result);

        $result = DateHelper::expandShortYear('15.03.85');
        $this->assertEquals('15.03.1985', $result);

        // Bereits vierstelliges Jahr
        $result = DateHelper::expandShortYear('20.12.2024');
        $this->assertEquals('20.12.2024', $result);
    }

    public function test_expand_short_year_iso_format(): void {
        // ISO Format bleibt unverändert
        $this->assertEquals('2024-12-20', DateHelper::expandShortYear('2024-12-20'));
    }

    public function test_expand_short_year_slash_format(): void {
        // Slash-Format
        $this->assertEquals('01/01/2026', DateHelper::expandShortYear('01/01/26'));
        $this->assertEquals('15/03/2024', DateHelper::expandShortYear('15/03/2024'));
    }

    public function test_expand_short_year_compact_format(): void {
        // Kompaktes Format ohne Trennzeichen
        $this->assertEquals('20241220', DateHelper::expandShortYear('20241220'));

        // 6 Ziffern: DDMMYY -> expandiert
        $result = DateHelper::expandShortYear('260115');
        $this->assertEquals('26012015', $result);
    }

    public function test_expand_short_year_invalid_input(): void {
        $this->expectException(InvalidArgumentException::class);
        DateHelper::expandShortYear('invalid');
    }

    public function test_expand_short_year_normalizes_leading_zeros(): void {
        // Einstellige Tage/Monate werden auf zweistellig normalisiert
        $this->assertEquals('01.01.2026', DateHelper::expandShortYear('1.1.26'));
        $this->assertEquals('05.03.2024', DateHelper::expandShortYear('5.3.24'));
    }

    public function test_parse_duration_to_minutes(): void {
        $this->assertSame(60, DateHelper::parseDurationToMinutes('1h'));
        $this->assertSame(90, DateHelper::parseDurationToMinutes('1,5h'));
        $this->assertSame(90, DateHelper::parseDurationToMinutes('1.5h'));
        $this->assertSame(30, DateHelper::parseDurationToMinutes('30min'));
        $this->assertSame(90, DateHelper::parseDurationToMinutes('90m'));
        $this->assertSame(120, DateHelper::parseDurationToMinutes('2std'));
        $this->assertSame(120, DateHelper::parseDurationToMinutes('2 Std'));
        $this->assertSame(90, DateHelper::parseDurationToMinutes('1h 30min'));
        $this->assertSame(90, DateHelper::parseDurationToMinutes('1h30'));
        $this->assertSame(45, DateHelper::parseDurationToMinutes('  45 min '));
    }

    public function test_parse_duration_to_minutes_rejects_invalid(): void {
        $this->assertNull(DateHelper::parseDurationToMinutes(''));
        $this->assertNull(DateHelper::parseDurationToMinutes('keine Dauer'));
        $this->assertNull(DateHelper::parseDurationToMinutes('12345'));
    }

    public function test_parse_clock_time_shorthand(): void {
        $this->assertSame([8, 0], DateHelper::parseClockTimeShorthand('8h'));
        $this->assertSame([8, 0], DateHelper::parseClockTimeShorthand('8 Uhr'));
        $this->assertSame([8, 30], DateHelper::parseClockTimeShorthand('8:30'));
        $this->assertSame([8, 15], DateHelper::parseClockTimeShorthand('08.15'));
        $this->assertSame([17, 5], DateHelper::parseClockTimeShorthand('17:05'));
        $this->assertSame([17, 5], DateHelper::parseClockTimeShorthand('17:05h'));
    }

    public function test_parse_clock_time_shorthand_rejects_invalid(): void {
        $this->assertNull(DateHelper::parseClockTimeShorthand(''));
        $this->assertNull(DateHelper::parseClockTimeShorthand('25h'));
        $this->assertNull(DateHelper::parseClockTimeShorthand('8:75'));
        $this->assertNull(DateHelper::parseClockTimeShorthand('seit 8h'));
        $this->assertNull(DateHelper::parseClockTimeShorthand('830'));
    }

    /**
     * Der Vorfilter in detectDateTimeFormat() darf kein unterstuetztes Format
     * ausschliessen: jedes Format aus Basisliste und Laendergruppen muss fuer
     * formatierte Beispielwerte weiterhin erkannt werden.
     */
    public function test_detect_date_time_format_prefilter_keeps_every_supported_format(): void {
        $baseFormats = ['Y-m-d H:i:s', 'Y-m-d\\TH:i:s', 'Y-m-d\\TH:i:sP', 'Y-m-d', 'd.m.Y', 'd.m.Y H:i:s', 'd.m.y', 'd.m.y H:i:s'];
        $samples = [new DateTimeImmutable('2026-03-07 10:11:12'), new DateTimeImmutable('2001-01-01 00:00:00'), new DateTimeImmutable('1999-12-31 23:59:59')];

        foreach (CountryCode::cases() as $country) {
            $formats = array_unique(array_merge($baseFormats, $country->getDateTimeFormatGroup()->getFormats()));
            foreach ($formats as $format) {
                foreach ($samples as $sample) {
                    $value = $sample->format($format);
                    $this->assertNotNull(DateHelper::detectDateTimeFormat($value, $country), "Format $format ($value, {$country->name}) muss erkannt werden");
                    $this->assertNotNull(DateHelper::parseDateTime($value, $country), "Format $format ($value, {$country->name}) muss geparst werden");
                }
            }
        }
        $this->assertSame('U', DateHelper::detectDateTimeFormat('1700000000'));
    }

    public function test_detect_date_time_format_rejects_non_dates_before_trying_formats(): void {
        foreach (['', 'Some text here', 'BA816VF14189641OGHXC92W75', '1036119_fee Transaction fee', '07.03.2', '12345678', '-902.36', '1.234,56', "07.03.2026\0", ' 07.03.2026', 'x7.03.2026'] as $value) {
            $this->assertNull(DateHelper::detectDateTimeFormat($value), "'$value' ist kein Datum");
            $this->assertNull(DateHelper::parseDateTime($value), "'$value' ist kein Datum");
        }
    }

    public function test_detect_date_time_format_is_stable_across_repeated_calls(): void {
        // Zweiter Durchlauf: dieselben Werte kommen aus dem Format-Cache.
        foreach ([1, 2] as $run) {
            $this->assertSame('d.m.Y', DateHelper::detectDateTimeFormat('07.03.2026'), "Durchlauf $run");
            $this->assertNull(DateHelper::detectDateTimeFormat('07.03.2026x'), "Durchlauf $run");
        }
        $this->assertSame('m/d/Y', DateHelper::detectDateTimeFormat('03/07/2026', CountryCode::UnitedStatesOfAmerica));
        $this->assertSame('d/m/Y', DateHelper::detectDateTimeFormat('03/07/2026', CountryCode::Germany));
    }

    public function test_normalize_to_iso_keeps_rfc3339_timestamps_with_their_zone(): void {
        $this->assertSame('2026-02-01T10:00:00+02:00', DateHelper::normalizeToIso('2026-02-01T10:00:00+02:00'));
        $this->assertSame('2026-02-01T10:00:00+00:00', DateHelper::normalizeToIso('2026-02-01T10:00:00Z'));
        $this->assertSame('2026-02-01T10:00:00+02:00', DateHelper::normalizeToIso('2026-02-01T10:00:00.5+0200'));
        $this->assertTrue(DateHelper::isDate('2026-02-01T10:00Z'));
    }

    public function test_normalize_to_iso_rejects_overflow_and_relative_dates(): void {
        $this->assertNull(DateHelper::normalizeToIso('2026-02-31T10:00:00Z'));
        $this->assertNull(DateHelper::normalizeToIso('2026-02-01T24:30:00Z'));
        $this->assertNull(DateHelper::normalizeToIso('31.02.2026'));
        $this->assertNull(DateHelper::normalizeToIso('next monday'));
        $this->assertSame('2026-02-01', DateHelper::normalizeToIso('01/02/2026', DateTimeFormat::DE));
    }

    public function test_two_digit_years_are_read_as_this_century_not_as_year_zero(): void {
        $this->assertSame('2026-06-15', DateHelper::normalizeToIso('15.06.26'));
        $this->assertSame('2026-02-01', DateHelper::normalizeToIso('1.2.26'));
        $this->assertSame('2028-06-30 14:30:00', DateHelper::normalizeToIso('30.06.28 14:30'));
        $this->assertSame('2026-06-15', DateHelper::normalizeToIso('06/15/26'));
        $this->assertSame('1975-06-15', DateHelper::normalizeToIso('15.06.75'));
        $this->assertNull(DateHelper::normalizeToIso('31.02.26'));

        // Dreistellige Jahre sind kein Datum.
        $this->assertFalse(DateHelper::isDate('15.06.202'));
        $this->assertNull(DateHelper::normalizeToIso('15.06.202'));
    }

    /** Der Tag ist der geschriebene, auch wenn kein festes Format passt (Nachscan 25.12.2026, N4-01). */
    public function test_parse_date_time_keeps_the_written_day_and_zone(): void {
        $previous = date_default_timezone_get();
        date_default_timezone_set('Europe/Berlin');
        try {
            foreach ([
                '2026-07-01T00:30' => '2026-07-01T00:30:00+02:00',
                '2026-07-01 00:30:00.000' => '2026-07-01T00:30:00+02:00',
                '2026-07-01 00:30:00 +0200' => '2026-07-01T00:30:00+02:00',
                '2026-07-01T00:30:00.250+02:00' => '2026-07-01T00:30:00+02:00',
                '2026-07-01T00:30:00Z' => '2026-07-01T00:30:00+00:00',
                '2026-06-30T23:30:00.000-05:00' => '2026-06-30T23:30:00-05:00',
                // Unverändert: Formate mit und ohne Zone, Unix-Zeitstempel
                '2026-07-01T00:30:00+02:00' => '2026-07-01T00:30:00+02:00',
                '2026-07-01 00:30:00' => '2026-07-01T00:30:00+02:00',
                '1782858600' => '2026-06-30T22:30:00+00:00',
            ] as $value => $expected) {
                $parsed = DateHelper::parseDateTime((string) $value);
                $this->assertNotNull($parsed, (string) $value);
                $this->assertSame($expected, $parsed->format('Y-m-d\TH:i:sP'), (string) $value);
            }
            $this->assertSame(strtotime('2026-07-01T00:30'), DateHelper::parseDateTime('2026-07-01T00:30')?->getTimestamp());
        } finally {
            date_default_timezone_set($previous);
        }
    }

    /** @return iterable<string, array{string, bool}> */
    public static function isoLikeValues(): iterable {
        foreach ([
            '2024-02-30', '2024-06-31', '2023-02-29', '0000-00-00', '0000-00-00 00:00:00', '2024-02-30T10:00:00Z',
            '2024-01-01 24:00:00', '2024-01-01 10:00:60',
            '2024-01-01 tomorrow', '2024-01-01 +1 week', '2024-01-01 next year', '2024-01-01 1 day ago', '2024-01-01 Monday',
            '2024-01-01 10:00 yesterday', '2024-01-01 +0 days', '2024-01-01 noon', '2024-01-01 today', '2024-01-01 now', '2024-01-01 1999',
        ] as $value) {
            yield $value => [$value, false];
        }
        foreach ([
            '2024-02-29', '2024-01-01T10:00:00Z', '2024-01-01T10:00:00.123456789Z', '2024-01-01 10:00:00.5', '2024-01-01T10:00', '2024-01-01 9:05',
            '2024-01-01 10:00 PM', '2024-01-01 10:00:00 CET', '2024-01-01 10:00:00 Europe/Berlin', '2024-01-01 10:00:00 +0000 UTC', '2024-01-01+02:00',
        ] as $value) {
            yield $value => [$value, true];
        }
    }

    #[DataProvider('isoLikeValues')]
    public function test_overflow_and_relative_parts_are_no_date(string $value, bool $expected): void {
        $this->assertSame($expected, DateHelper::isDateTime($value));
        $this->assertSame($expected ? substr($value, 0, 10) : null, DateHelper::parseDateTime($value)?->format('Y-m-d'));
    }

    public function test_is_date_time_with_format_rejects_overflow(): void {
        foreach ([
            ['31.02.2024', 'd.m.Y'], ['2024-02-31', 'Y-m-d'], ['2024-13-01', 'Y-m-d'], ['01.02.24', 'd.m.Y'], ['24-01-02', 'Y-m-d'],
            ['2024-01-01 24:30', 'Y-m-d H:i'], ['2024-01-01 tomorrow', 'Y-m-d'], ['31.02.2024', '!d.m.Y'], ['', 'Y-m-d'],
        ] as [$value, $format]) {
            $this->assertFalse(DateHelper::isDateTime($value, $format), "$value als $format");
        }
        foreach ([
            ['29.02.2024', 'd.m.Y'], ['1.2.2024', 'd.m.Y'], ['1.2.2024', 'j.n.Y'], ['01.02.24', 'd.m.y'], ['2024-01-01', '!Y-m-d'],
            ['2024-01-01T10:00:00Z', DATE_ATOM], ['2024-01-01 10:00:00.5', 'Y-m-d H:i:s.u'], ['0024-01-02', 'Y-m-d'],
        ] as [$value, $format]) {
            $this->assertTrue(DateHelper::isDateTime($value, $format), "$value als $format");
        }
    }

    public function test_country_preference_rejects_overflow(): void {
        $this->assertNull(DateHelper::parseWithCountryPreference('31.02.2026', CountryCode::Germany));
        $this->assertNull(DateHelper::parseWithCountryPreference('01.02.026', CountryCode::Germany));
        $this->assertSame('2026-02-01', DateHelper::parseWithCountryPreference('01.02.2026', CountryCode::Germany)?->format('Y-m-d'));
        $this->assertSame('2026-02-01', DateHelper::parseWithCountryPreference('2/1/2026', CountryCode::UnitedStatesOfAmerica)?->format('Y-m-d'));
    }

    public function test_date_without_time_starts_at_midnight(): void {
        foreach (['2024-05-31', '31.05.2024', '31.05.24', '310524', '20240531'] as $value) {
            $this->assertSame('2024-05-31 00:00:00.000000', DateHelper::parseFlexible($value)?->format('Y-m-d H:i:s.u'), $value);
        }
        foreach (['2024-05-31', '31.05.2024', '31.05.24'] as $value) {
            $this->assertSame('2024-05-31 00:00:00.000000', DateHelper::parseDateTime($value)?->format('Y-m-d H:i:s.u'), $value);
            $this->assertSame('2024-05-31 00:00:00.000000', DateHelper::parseWithCountryPreference($value, CountryCode::Germany)?->format('Y-m-d H:i:s.u'), $value);
        }
    }

    public function test_two_digit_year_names_the_short_format(): void {
        $this->assertSame('d.m.y', DateHelper::getValidDateFormat('01.02.24'));
        $this->assertSame('d/m/y', DateHelper::getValidDateFormat('01/02/24'));
        $this->assertSame('d-m-y', DateHelper::getValidDateFormat('01-02-24'));
        $this->assertSame('dmy', DateHelper::getValidDateFormat('010224'));
        $this->assertSame('d.m.Y', DateHelper::getValidDateFormat('01.02.2024'));
        $this->assertSame('Ymd', DateHelper::getValidDateFormat('20240201'));
        $this->assertNull(DateHelper::getValidDateFormat('01.02.24', ['Y-m-d', 'd.m.Y']));
        $this->assertNull(DateHelper::getValidDateFormat('01.02.024'));
        $this->assertTrue(DateHelper::isValidDate('01.02.24'));
    }

    public function test_fix_date_expands_a_two_digit_year(): void {
        $this->assertSame('01.02.2024', DateHelper::fixDate('1.2.24'));
        $this->assertSame('31.12.1999', DateHelper::fixDate('31.12.99'));
        $this->assertSame('01.02.2024', DateHelper::fixDate('1.2.2024 10:30'));

        $this->expectException(InvalidArgumentException::class);
        DateHelper::fixDate('1.2.024');
    }
}
