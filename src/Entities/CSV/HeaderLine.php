<?php
/*
 * Created on   : Wed Oct 29 2025
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : HeaderLine.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

namespace CommonToolkit\Entities\CSV;

use CommonToolkit\Contracts\Abstracts\CSV\LineAbstract;
use CommonToolkit\Contracts\Interfaces\CSV\{FieldInterface, LineInterface};
use CommonToolkit\Enums\CountryCode;
use CommonToolkit\Helper\Data\StringHelper;
use RuntimeException;

class HeaderLine extends LineAbstract {
    /**
     * @param array<mixed> $fields
     */
    public function __construct(array $fields, string $delimiter = self::DEFAULT_DELIMITER, string $enclosure = FieldInterface::DEFAULT_ENCLOSURE) {
        // HeaderLine erbt direkt von LineAbstract
        parent::__construct($fields, $delimiter, $enclosure);
    }

    protected static function createField(string $rawValue, string $enclosure): FieldInterface {
        return new HeaderField($rawValue, $enclosure, CountryCode::Germany);
    }

    /**
     * Erstellt eine HeaderLine aus einer rohen CSV-Zeichenkette.
     *
     * @throws RuntimeException
     */
    public static function fromString(string $line, string $delimiter = self::DEFAULT_DELIMITER, string $enclosure = FieldInterface::DEFAULT_ENCLOSURE): self {
        return new self(static::parseFields($line, $delimiter, $enclosure), $delimiter, $enclosure);
    }

    /**
     * Liefert die Spaltennamen als String-Array zurück.
     *
     * @return string[]
     */
    public function getColumnNames(): array {
        return array_map(fn (FieldInterface $field) => $field->getValue(), $this->fields);
    }

    /**
     * Prüft ob eine Spalte mit dem gegebenen Namen existiert.
     */
    public function hasColumn(string $columnName): bool {
        return $this->getColumnIndex($columnName) !== null;
    }

    /**
     * Liefert den Index einer Spalte anhand des Namens (erster Treffer), in der Schreibweise der
     * Datei ({@see getColumnNames()}) oder als Inhalt der Zelle ({@see FieldInterface::getDecodedValue()}).
     *
     * @param string $columnName Der Spaltenname
     * @param bool   $normalized Bei true wird tolerant verglichen (BOM entfernt, getrimmt,
     *                           Whitespace kollabiert, Groß-/Kleinschreibung ignoriert),
     *                           siehe {@see StringHelper::normalizeColumnName()}.
     * @return int|null Der 0-basierte Spaltenindex oder null wenn nicht gefunden
     */
    public function getColumnIndex(string $columnName, bool $normalized = false): ?int {
        $columnName = $normalized ? StringHelper::normalizeColumnName($columnName) : $columnName;
        $decoded = static fn (FieldInterface $field): string => $field->getDecodedValue();

        foreach ([$this->getColumnNames(), array_map($decoded, $this->fields)] as $names) {
            if ($normalized) {
                $names = array_map(StringHelper::normalizeColumnName(...), $names);
            }
            $index = array_search($columnName, $names, true);
            if (is_int($index)) {
                return $index;
            }
        }

        return null;
    }

    /**
     * Liefert den Index der ersten Spalte, die einem der Aliasnamen entspricht.
     *
     * Die Aliasse werden in der übergebenen Reihenfolge geprüft; der erste Alias mit
     * Treffer entscheidet. Typischer Einsatz: Import-Mappings mit mehreren erlaubten
     * Kopfzeilenvarianten (z.B. ['Beginn', 'Start', 'Von']).
     *
     * @param array<string> $aliases    Alternative Spaltennamen in Prioritätsreihenfolge
     * @param bool          $normalized Tolerant vergleichen (Standard: true), siehe {@see getColumnIndex()}
     * @return int|null Der 0-basierte Spaltenindex oder null wenn kein Alias passt
     */
    public function getColumnIndexByAliases(array $aliases, bool $normalized = true): ?int {
        foreach ($aliases as $alias) {
            $index = $this->getColumnIndex($alias, $normalized);
            if ($index !== null) {
                return $index;
            }
        }

        return null;
    }

    /**
     * Retrieves the trimmed value of a specific field from a data row by index.
     *
     * Ermöglicht den Zugriff auf Feldwerte einer Datenzeile über den Spaltenindex.
     * Subklassen können typsichere Wrapper-Methoden mit Enum-Parametern anbieten.
     *
     * @param LineInterface $row Die Datenzeile
     * @param int $index Der Spaltenindex (0-basiert)
     * @return string|null Der getrimmte Feldwert oder null wenn das Feld nicht existiert
     */
    public function getValueByIndex(LineInterface $row, int $index): ?string {
        $fieldObj = $row->getField($index);

        if ($fieldObj === null) {
            return null;
        }

        return trim($fieldObj->getValue());
    }

    /**
     * Checks if a specific field exists and has a non-empty value in the data row.
     *
     * @param LineInterface $row Die Datenzeile
     * @param int $index Der Spaltenindex (0-basiert)
     * @return bool True wenn das Feld existiert und einen nicht-leeren Wert hat
     */
    public function hasValueByIndex(LineInterface $row, int $index): bool {
        $value = $this->getValueByIndex($row, $index);
        return $value !== null && $value !== '';
    }

    /**
     * Retrieves the trimmed value of a specific field from a data row by column name.
     *
     * Ermöglicht den Zugriff auf Feldwerte einer Datenzeile über den Spaltennamen.
     *
     * @param LineInterface $row Die Datenzeile
     * @param string $columnName Der Spaltenname
     * @return string|null Der getrimmte Feldwert oder null wenn die Spalte nicht existiert
     */
    public function getValueByName(LineInterface $row, string $columnName): ?string {
        $index = $this->getColumnIndex($columnName);

        if ($index === null) {
            return null;
        }

        return $this->getValueByIndex($row, $index);
    }

    /**
     * Checks if a specific field exists and has a non-empty value by column name.
     *
     * @param LineInterface $row Die Datenzeile
     * @param string $columnName Der Spaltenname
     * @return bool True wenn die Spalte existiert und einen nicht-leeren Wert hat
     */
    public function hasValueByName(LineInterface $row, string $columnName): bool {
        $value = $this->getValueByName($row, $columnName);
        return $value !== null && $value !== '';
    }
}
