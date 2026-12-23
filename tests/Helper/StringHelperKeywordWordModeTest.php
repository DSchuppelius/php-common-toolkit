<?php
/*
 * Created on   : Wed Dec 23 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : StringHelperKeywordWordModeTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Helper;

use CommonToolkit\Enums\SearchMode;
use CommonToolkit\Helper\Data\StringHelper;
use CommonToolkit\Helper\FileSystem\File;
use Tests\Contracts\BaseTestCase;

/** Wortanfang- und Wortsuche (SearchMode::WORD_START, WORD) und matchingKeywords(). */
class StringHelperKeywordWordModeTest extends BaseTestCase {
    public function test_word_start_matches_only_at_a_word_boundary(): void {
        $text = 'Neues Release von Laravel und Kolara-Plugin';

        $this->assertTrue(StringHelper::containsKeyword($text, 'lara', SearchMode::WORD_START));
        $this->assertFalse(StringHelper::containsKeyword('Kolara', 'lara', SearchMode::WORD_START));
        $this->assertTrue(StringHelper::containsKeyword('Kolara-Plugin', 'plug', SearchMode::WORD_START), 'Bindestrich ist eine Grenze');
        $this->assertTrue(StringHelper::containsKeyword('(Laravel)', 'Laravel', SearchMode::WORD_START));
    }

    public function test_word_needs_both_boundaries(): void {
        $this->assertFalse(StringHelper::containsKeyword('Laravel 13', 'Lara', SearchMode::WORD));
        $this->assertTrue(StringHelper::containsKeyword('Lara, Laravel', 'Lara', SearchMode::WORD));
        $this->assertTrue(StringHelper::containsKeyword('PHP 8.5 erschienen', 'php 8', SearchMode::WORD));
        $this->assertFalse(StringHelper::containsKeyword('PHP 85', 'php 8', SearchMode::WORD));
    }

    public function test_unicode_letters_count_as_word(): void {
        // ASCII-\b setzte zwischen „ä“ und „r“ eine Grenze
        $this->assertFalse(StringHelper::containsKeyword('Beiträge', 'räge', SearchMode::WORD_START));
        $this->assertTrue(StringHelper::containsKeyword('Übergabe am Montag', 'übergabe', SearchMode::WORD));
        $this->assertTrue(StringHelper::containsKeyword('ÜBERGABE', 'übergabe', SearchMode::WORD));
    }

    public function test_whitespace_in_the_term_matches_any_whitespace(): void {
        $this->assertTrue(StringHelper::containsKeyword("Laravel\nOctane", 'Laravel Octane', SearchMode::WORD_START));
        $this->assertTrue(StringHelper::containsKeyword("Laravel \t Octane", 'Laravel  Octane', SearchMode::WORD));
        $this->assertFalse(StringHelper::containsKeyword('LaravelOctane', 'Laravel Octane', SearchMode::WORD_START));
    }

    public function test_case_sensitive_and_special_characters(): void {
        $this->assertFalse(StringHelper::containsKeyword('laravel', 'Laravel', SearchMode::WORD_START, true));
        $this->assertTrue(StringHelper::containsKeyword('Laravel', 'Laravel', SearchMode::WORD_START, true));
        $this->assertTrue(StringHelper::containsKeyword('Kurs C++ und C#', 'C++', SearchMode::WORD));
        $this->assertTrue(StringHelper::containsKeyword('Pfad a/b (x)', '(x)', SearchMode::WORD_START));
    }

    public function test_file_passes_the_mode_through(): void {
        $path = File::createTemp("Erste Zeile\nKolara und Laravel\n", 'ctk-word-', 'txt');
        try {
            $line = null;
            $this->assertTrue(File::containsKeyword($path, 'lara', $line, SearchMode::WORD_START));
            $this->assertSame('Kolara und Laravel', $line);
            $this->assertFalse(File::containsKeyword($path, 'lara', $line, SearchMode::WORD));
        } finally {
            @unlink($path);
        }
    }

    public function test_matching_keywords_trims_skips_short_and_duplicates(): void {
        $text = 'Release von Laravel 13 und Symfony 8';

        $this->assertSame(
            ['Laravel', 'Symfony'],
            StringHelper::matchingKeywords($text, [' Laravel ', 'ra', 'Symfony', 'Laravel', 'Drupal', ''], SearchMode::WORD_START, minLength: 3)
        );
        $this->assertSame(['ra'], StringHelper::matchingKeywords('Laravel', ['ra'], SearchMode::CONTAINS));
        $this->assertSame([], StringHelper::matchingKeywords('Laravel', ['ra'], SearchMode::WORD_START));
    }

    public function test_matching_keywords_keeps_input_order_and_case_variants(): void {
        $this->assertSame(['symfony', 'Laravel', 'laravel'], StringHelper::matchingKeywords('Laravel und Symfony', ['symfony', 'Laravel', 'laravel'], SearchMode::WORD));
    }

    public function test_matching_keywords_never_throws(): void {
        $this->assertSame([], StringHelper::matchingKeywords('abc', ['/(unclosed', '/[/'], SearchMode::REGEX));
        $this->assertSame(['/b+/'], StringHelper::matchingKeywords('abbc', ['/b+/', 5, null, ['x']], SearchMode::REGEX));
        $this->assertSame([], StringHelper::matchingKeywords("Ung\xFCltig", ['ltig'], SearchMode::WORD_START));
        $this->assertSame([], StringHelper::matchingKeywords('', ['a'], SearchMode::WORD));
    }
}
