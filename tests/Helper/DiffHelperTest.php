<?php
/*
 * Created on   : Wed Dec 23 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : DiffHelperTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Helper;

use CommonToolkit\Helper\Data\DiffHelper;
use Tests\Contracts\BaseTestCase;

class DiffHelperTest extends BaseTestCase {
    public function test_line_diff_marks_added_and_removed_lines(): void {
        $this->assertSame([
            ['op' => 'same', 'text' => 'a'],
            ['op' => 'del', 'text' => 'b'],
            ['op' => 'add', 'text' => 'B'],
            ['op' => 'same', 'text' => 'c'],
            ['op' => 'add', 'text' => 'd'],
        ], DiffHelper::lines("a\nb\nc", "a\nB\nc\nd"));
    }

    public function test_line_endings_are_equal(): void {
        $this->assertSame([
            ['op' => 'same', 'text' => 'a'],
            ['op' => 'same', 'text' => 'b'],
        ], DiffHelper::lines("a\r\nb", "a\nb"));
    }

    public function test_null_and_empty_are_a_text_without_lines(): void {
        $this->assertSame([], DiffHelper::lines(null, ''));
        $this->assertSame([['op' => 'add', 'text' => 'neu']], DiffHelper::lines(null, 'neu'));
        $this->assertSame([['op' => 'del', 'text' => 'alt']], DiffHelper::lines('alt', null));
    }

    public function test_common_prefix_and_suffix_are_kept_around_the_middle(): void {
        $old = "Kopf\nx\ny\nFuß";
        $new = "Kopf\ny\nz\nFuß";

        $this->assertSame([
            ['op' => 'same', 'text' => 'Kopf'],
            ['op' => 'del', 'text' => 'x'],
            ['op' => 'same', 'text' => 'y'],
            ['op' => 'add', 'text' => 'z'],
            ['op' => 'same', 'text' => 'Fuß'],
        ], DiffHelper::lines($old, $new));
    }

    public function test_too_large_middle_becomes_removed_and_new(): void {
        $this->assertSame([
            ['op' => 'same', 'text' => 'a'],
            ['op' => 'del', 'text' => 'b'],
            ['op' => 'del', 'text' => 'c'],
            ['op' => 'add', 'text' => 'c'],
            ['op' => 'add', 'text' => 'B'],
            ['op' => 'same', 'text' => 'z'],
        ], DiffHelper::lines("a\nb\nc\nz", "a\nc\nB\nz", 3));
    }

    public function test_sequence_returns_indices(): void {
        $this->assertSame([
            ['op' => 'same', 'a' => 0, 'b' => 0],
            ['op' => 'del', 'a' => 1, 'b' => null],
            ['op' => 'same', 'a' => 2, 'b' => 1],
            ['op' => 'add', 'a' => null, 'b' => 2],
        ], DiffHelper::sequence([1, 2, 3], [1, 3, 4]));
    }

    public function test_sequence_compares_strictly_and_reindexes(): void {
        $this->assertSame([
            ['op' => 'del', 'a' => 0, 'b' => null],
            ['op' => 'add', 'a' => null, 'b' => 0],
        ], DiffHelper::sequence(['x' => 1], ['y' => '1']));
        $this->assertSame([], DiffHelper::sequence([], []));
    }

    public function test_large_inputs_with_small_change_stay_exact(): void {
        $old = implode("\n", range(1, 2000));
        $new = str_replace("\n1000\n", "\n1000a\n", $old);

        $rows = DiffHelper::lines($old, $new, 10);
        $changed = array_values(array_filter($rows, static fn (array $row): bool => $row['op'] !== 'same'));

        $this->assertCount(2001, $rows);
        $this->assertSame([['op' => 'del', 'text' => '1000'], ['op' => 'add', 'text' => '1000a']], $changed);
    }
}
