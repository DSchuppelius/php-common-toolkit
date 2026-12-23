<?php
/*
 * Created on   : Wed Dec 23 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : DiffHelper.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\Helper\Data;

/**
 * Vergleich zweier Fassungen über die längste gemeinsame Teilfolge (LCS).
 *
 * Gemeinsamer Anfang und gemeinsames Ende werden vorab abgeschnitten; die
 * Tabelle braucht nur der geänderte Mittelteil. Hätte sie mehr als
 * `$maxCells` Zellen, erscheint der Mittelteil grob als ganz entfernt und
 * ganz neu — lieber grob als ein Speicherüberlauf. Bei gleich langen Wegen
 * steht das Entfernte vor dem Neuen.
 */
class DiffHelper {
    public const OP_SAME = 'same';

    public const OP_ADD = 'add';

    public const OP_DEL = 'del';

    /** Höchstzahl der Zellen der Vergleichstabelle des Mittelteils. */
    public const DEFAULT_MAX_CELLS = 250000;

    /**
     * Zeilenvergleich zweier Texte; „\r\n“, „\r“ und „\n“ gelten gleich.
     * null und "" sind ein Text ohne Zeilen.
     *
     * @return list<array{op: 'same'|'add'|'del', text: string}>
     */
    public static function lines(?string $old, ?string $new, int $maxCells = self::DEFAULT_MAX_CELLS): array {
        $a = StringHelper::lines((string) $old);
        $b = StringHelper::lines((string) $new);

        $rows = [];
        foreach (self::sequence($a, $b, $maxCells) as $step) {
            $rows[] = ['op' => $step['op'], 'text' => $step['op'] === self::OP_ADD ? $b[(int) $step['b']] : $a[(int) $step['a']]];
        }

        return $rows;
    }

    /**
     * Vergleich zweier Folgen (Werte strikt verglichen). Je Schritt der Index in
     * `$a` (same, del) und in `$b` (same, add), der andere ist null.
     *
     * @param array<mixed> $a
     * @param array<mixed> $b
     * @return list<array{op: 'same'|'add'|'del', a: ?int, b: ?int}>
     */
    public static function sequence(array $a, array $b, int $maxCells = self::DEFAULT_MAX_CELLS): array {
        $a = array_values($a);
        $b = array_values($b);
        $n = count($a);
        $m = count($b);

        $prefix = 0;
        while ($prefix < $n && $prefix < $m && $a[$prefix] === $b[$prefix]) {
            $prefix++;
        }
        $suffix = 0;
        while ($suffix < $n - $prefix && $suffix < $m - $prefix && $a[$n - 1 - $suffix] === $b[$m - 1 - $suffix]) {
            $suffix++;
        }

        $steps = [];
        for ($i = 0; $i < $prefix; $i++) {
            $steps[] = ['op' => self::OP_SAME, 'a' => $i, 'b' => $i];
        }
        array_push($steps, ...self::middle($a, $b, $prefix, $n - $suffix, $prefix, $m - $suffix, $maxCells));
        for ($i = 0; $i < $suffix; $i++) {
            $steps[] = ['op' => self::OP_SAME, 'a' => $n - $suffix + $i, 'b' => $m - $suffix + $i];
        }

        return $steps;
    }

    /**
     * LCS über $a[$fromA..$toA) und $b[$fromB..$toB).
     *
     * @param list<mixed> $a
     * @param list<mixed> $b
     * @return list<array{op: 'same'|'add'|'del', a: ?int, b: ?int}>
     */
    private static function middle(array $a, array $b, int $fromA, int $toA, int $fromB, int $toB, int $maxCells): array {
        $n = $toA - $fromA;
        $m = $toB - $fromB;
        $steps = [];
        if ($n === 0 || $m === 0 || $n * $m > $maxCells) {
            for ($i = $fromA; $i < $toA; $i++) {
                $steps[] = ['op' => self::OP_DEL, 'a' => $i, 'b' => null];
            }
            for ($j = $fromB; $j < $toB; $j++) {
                $steps[] = ['op' => self::OP_ADD, 'a' => null, 'b' => $j];
            }

            return $steps;
        }

        // LCS-Längen von hinten, eine Zeile je Index von $a.
        $lengths = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $lengths[$i][$j] = $a[$fromA + $i] === $b[$fromB + $j]
                    ? $lengths[$i + 1][$j + 1] + 1
                    : max($lengths[$i + 1][$j], $lengths[$i][$j + 1]);
            }
        }

        $i = 0;
        $j = 0;
        while ($i < $n && $j < $m) {
            if ($a[$fromA + $i] === $b[$fromB + $j]) {
                $steps[] = ['op' => self::OP_SAME, 'a' => $fromA + $i, 'b' => $fromB + $j];
                $i++;
                $j++;
            } elseif ($lengths[$i + 1][$j] >= $lengths[$i][$j + 1]) {
                $steps[] = ['op' => self::OP_DEL, 'a' => $fromA + $i, 'b' => null];
                $i++;
            } else {
                $steps[] = ['op' => self::OP_ADD, 'a' => null, 'b' => $fromB + $j];
                $j++;
            }
        }
        for (; $i < $n; $i++) {
            $steps[] = ['op' => self::OP_DEL, 'a' => $fromA + $i, 'b' => null];
        }
        for (; $j < $m; $j++) {
            $steps[] = ['op' => self::OP_ADD, 'a' => null, 'b' => $fromB + $j];
        }

        return $steps;
    }
}
