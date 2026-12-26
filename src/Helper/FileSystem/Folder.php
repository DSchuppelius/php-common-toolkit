<?php
/*
 * Created on   : Sat Mar 08 2025
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : Folder.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\Helper\FileSystem;

use CommonToolkit\Contracts\Abstracts\HelperAbstract;
use CommonToolkit\Contracts\Interfaces\FileSystemInterface;
use CommonToolkit\Traits\RealPathTrait;
use DirectoryIterator;
use ERRORToolkit\Exceptions\FileSystem\FolderNotFoundException;
use Exception;
use FilesystemIterator;
use InvalidArgumentException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class Folder extends HelperAbstract implements FileSystemInterface {
    use RealPathTrait;

    /**
     * Prüft, ob ein Pfad durch die open_basedir-Einschränkung blockiert wird.
     *
     * @param string $path Der zu prüfende Pfad.
     * @return bool True, wenn der Pfad durch open_basedir blockiert wird, andernfalls false.
     */
    public static function isBlockedByOpenBasedir(string $path): bool {
        $openBasedir = ini_get('open_basedir');

        // Wenn open_basedir nicht gesetzt ist, ist alles erlaubt
        if (empty($openBasedir)) {
            return false;
        }

        // Absoluten Pfad ermitteln (ohne Symlink-Auflösung, da realpath bei Blockierung null zurückgibt)
        $absolutePath = $path;
        if (!preg_match('#^(/|[a-zA-Z]:)#', $path)) {
            $cwd = getcwd();
            if ($cwd === false) {
                self::logWarning("getcwd() fehlgeschlagen, kann open_basedir-Prüfung nicht durchführen für: $path");
                return false;
            }
            $absolutePath = $cwd . DIRECTORY_SEPARATOR . $path;
        }

        // Pfad normalisieren (. und .. auflösen)
        $absolutePath = self::normalizePathForOpenBasedir($absolutePath);

        // open_basedir kann mehrere Pfade enthalten, getrennt durch : (Linux) oder ; (Windows)
        $separator = DIRECTORY_SEPARATOR === '\\' ? ';' : ':';
        $allowedPaths = explode($separator, $openBasedir);

        foreach ($allowedPaths as $allowedPath) {
            $allowedPath = trim($allowedPath);
            if (empty($allowedPath)) {
                continue;
            }

            // Erlaubten Pfad normalisieren
            $normalizedAllowed = self::normalizePathForOpenBasedir($allowedPath);

            // Prüfen, ob der absolute Pfad mit dem erlaubten Pfad beginnt
            if (str_starts_with($absolutePath, $normalizedAllowed)) {
                return false;
            }
        }

        self::logWarning("Zugriff auf '$path' durch open_basedir blockiert. Erlaubte Pfade: $openBasedir");
        return true;
    }

    /**
     * Normalisiert einen Pfad für die open_basedir-Prüfung (löst . und .. auf, ohne realpath zu verwenden).
     *
     * @param string $path Der zu normalisierende Pfad.
     * @return string Der normalisierte Pfad.
     */
    private static function normalizePathForOpenBasedir(string $path): string {
        // Backslashes durch Slashes ersetzen für Konsistenz
        $path = str_replace('\\', '/', $path);

        // Doppelte Slashes entfernen
        $path = preg_replace('#/+#', '/', $path) ?? $path;

        // Pfadteile verarbeiten
        $parts = explode('/', $path);
        $result = [];

        foreach ($parts as $part) {
            if ($part === '..') {
                if (!empty($result) && end($result) !== '') {
                    array_pop($result);
                }
            } elseif ($part !== '.' && $part !== '') {
                $result[] = $part;
            } elseif ($part === '' && empty($result)) {
                // Root-Slash beibehalten
                $result[] = '';
            }
        }

        $normalizedPath = implode('/', $result);

        // Trailing Slash hinzufügen, wenn es ein Verzeichnis ist (mit @ um Warnings zu unterdrücken)
        if (@is_dir($path) && !str_ends_with($normalizedPath, '/')) {
            $normalizedPath .= '/';
        }

        return $normalizedPath;
    }

    /**
     * Überprüft, ob ein Verzeichnis existiert.
     *
     * @param string $directory Der Pfad des Verzeichnisses.
     * @return bool True, wenn das Verzeichnis existiert, andernfalls false.
     */
    public static function exists(string $directory): bool {
        if (File::isDeviceName($directory)) {
            return self::logDebugAndReturn(false, "Windows-reservierter Gerätename ignoriert: $directory");
        }

        // open_basedir-Prüfung (Logging erfolgt bereits in isBlockedByOpenBasedir)
        if (self::isBlockedByOpenBasedir($directory)) {
            return false;
        }

        $result = is_dir($directory);

        if (!$result) {
            self::logDebug("Existenzprüfung des Verzeichnisses: $directory -> false");
        }

        return $result;
    }

    /**
     * Kopiert ein Verzeichnis und dessen Inhalt in ein anderes Verzeichnis.
     *
     * Symbolische Links im Quellverzeichnis werden ausgelassen und als Warnung gemeldet;
     * sonst landete Inhalt von außerhalb in der Kopie. Ist `$sourceDirectory` selbst ein
     * Link, wird das verlinkte Verzeichnis kopiert.
     *
     * @param string $sourceDirectory Das Quellverzeichnis.
     * @param string $destinationDirectory Das Zielverzeichnis.
     * @param bool $recursive Ob rekursiv kopiert werden soll (Standard: false).
     * @param bool $followSymlinks Ob statt verlinkter Dateien und Verzeichnisse deren Inhalt kopiert
     *                             wird (Standard: false; dann mit Schutz gegen Link-Zyklen).
     * @throws FolderNotFoundException Wenn das Quellverzeichnis nicht existiert.
     * @throws InvalidArgumentException Wenn das Ziel einer rekursiven Kopie im Quellverzeichnis liegt.
     * @throws Exception Wenn ein Fehler beim Kopieren auftritt.
     */
    public static function copy(string $sourceDirectory, string $destinationDirectory, bool $recursive = false, bool $followSymlinks = false): void {
        $sourceDirectory = self::getRealPath($sourceDirectory);
        $destinationDirectory = self::getRealPath($destinationDirectory);

        if (!self::exists($sourceDirectory)) {
            self::logErrorAndThrow(FolderNotFoundException::class, "Das Verzeichnis $sourceDirectory existiert nicht");
        }

        $realSource = realpath($sourceDirectory) ?: $sourceDirectory;
        $realDestination = @realpath($destinationDirectory);
        if ($realDestination === false) {
            // Noch nicht angelegt; der Elternordner muss da sein, create() legt nur eine Ebene an.
            $parent = @realpath(dirname($destinationDirectory)) ?: dirname($destinationDirectory);
            $realDestination = rtrim($parent, '/\\') . DIRECTORY_SEPARATOR . basename($destinationDirectory);
        }
        if ($recursive && str_starts_with($realDestination, rtrim($realSource, '/\\') . DIRECTORY_SEPARATOR)) {
            self::logErrorAndThrow(InvalidArgumentException::class, "Das Ziel $destinationDirectory liegt im Quellverzeichnis $sourceDirectory; die Kopie enthielte sich selbst");
        }

        self::copyContents($sourceDirectory, $destinationDirectory, $recursive, $followSymlinks, [$realSource => true, $realDestination => true]);
    }

    /**
     * @param array<string, true> $open Reale Pfade der Verzeichnisse, in denen die Kopie gerade steckt, und das
     *                                  Ziel. Nur sie wären ein Zyklus; ein zweimal verlinktes Verzeichnis nicht.
     * @throws Exception
     */
    private static function copyContents(string $sourceDirectory, string $destinationDirectory, bool $recursive, bool $followSymlinks, array $open): void {
        self::validateNotReservedName($destinationDirectory);
        if (!self::exists($destinationDirectory)) {
            self::create($destinationDirectory);
        }

        foreach (self::entries($sourceDirectory) as $file) {
            $sourcePath = $sourceDirectory . DIRECTORY_SEPARATOR . $file;
            $destinationPath = $destinationDirectory . DIRECTORY_SEPARATOR . $file;

            if (!$followSymlinks && is_link($sourcePath)) {
                self::logWarning("Symbolischer Link wird nicht kopiert: $sourcePath");
            } elseif (!is_dir($sourcePath)) {
                File::copy($sourcePath, $destinationPath);
            } elseif (!$recursive) {
                self::create($destinationPath);
            } else {
                $real = realpath($sourcePath);
                if ($real === false || isset($open[$real])) {
                    self::logWarning("Verzeichnis enthielte sich selbst und wird nicht kopiert: $sourcePath");
                    continue;
                }
                self::copyContents($sourcePath, $destinationPath, true, $followSymlinks, $open + [$real => true]);
            }
        }

        self::logDebug("Verzeichnis kopiert von $sourceDirectory nach $destinationDirectory");
    }

    /**
     * Erstellt ein Verzeichnis mit den angegebenen Berechtigungen. Ein vorhandenes
     * bleibt, wie es ist - auch eines, das ein anderer Prozess im selben Moment anlegt.
     *
     * @param string $directory Der Pfad des zu erstellenden Verzeichnisses.
     * @param int $permissions Die Berechtigungen für das Verzeichnis (Standard: 0755).
     * @param bool $recursive Ob rekursiv erstellt werden soll (Standard: false).
     * @throws Exception Wenn ein Fehler beim Erstellen des Verzeichnisses auftritt.
     */
    public static function create(string $directory, int $permissions = 0755, bool $recursive = false): void {
        $directory = self::getRealPath($directory);

        self::validateNotReservedName($directory);

        if (self::exists($directory)) {
            self::logDebug("Verzeichnis existiert bereits: $directory");

            return;
        }

        // Legt ein anderer Prozess gleichzeitig an, scheitert mkdir() an dessen Ordner. Rekursiv
        // bricht es dabei auf halbem Weg ab; jeder Fehlversuch heisst dann: eine Ebene mehr ist da.
        $attempts = $recursive ? max(1, substr_count(str_replace('\\', '/', $directory), '/')) : 1;
        $reason = null;
        for ($attempt = 0; $attempt < $attempts; $attempt++) {
            error_clear_last();
            if (@mkdir($directory, $permissions, $recursive)) {
                self::logDebug("Verzeichnis erstellt: $directory mit Berechtigungen 0" . decoct($permissions));

                return;
            }
            $reason = error_get_last()['message'] ?? 'mkdir() ohne Meldung';
            if (is_dir($directory)) {
                self::logDebug("Verzeichnis zeitgleich von einem anderen Prozess erstellt: $directory");

                return;
            }
        }

        self::logErrorAndThrow(Exception::class, "Fehler beim Erstellen des Verzeichnisses: $directory ($reason)");
    }

    /**
     * Legt ein neues, exklusiv erzeugtes Temp-Verzeichnis an und liefert seinen Pfad.
     *
     * Fehlt der Zielordner, entsteht er mit. Aufräumen ist Sache des Aufrufers —
     * {@see withTemp()} erledigt das selbst.
     *
     * @param string $prefix Namenspräfix.
     * @param int $permissions Rechte des Verzeichnisses (Standard: 0700).
     * @param string|null $directory Zielordner (Standard: sys_get_temp_dir()).
     * @return string Pfad des angelegten Verzeichnisses.
     * @throws Exception Wenn das Verzeichnis nicht angelegt werden kann.
     */
    public static function createTemp(string $prefix = 'tmp', int $permissions = 0700, ?string $directory = null): string {
        $directory = rtrim($directory ?? sys_get_temp_dir(), '/\\');
        if (!self::exists($directory)) {
            self::create($directory, $permissions, true);
        }

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $path = $directory . DIRECTORY_SEPARATOR . $prefix . bin2hex(random_bytes(8));
            // mkdir scheitert an einem vorhandenen Namen, statt ihn zu übernehmen.
            if (@mkdir($path, $permissions)) {
                @chmod($path, $permissions);

                return self::logDebugAndReturn($path, "Temp-Verzeichnis angelegt: $path");
            }
        }

        self::logErrorAndThrow(Exception::class, "Temp-Verzeichnis in $directory nicht anlegbar");
    }

    /**
     * Legt ein Temp-Verzeichnis an, übergibt seinen Pfad an `$callback` und löscht
     * es danach samt Inhalt — auch wenn der Callback wirft.
     *
     * @template T
     * @param callable(string): T $callback Erhält den Pfad.
     * @param string $prefix Namenspräfix.
     * @param string|null $directory Zielordner (Standard: sys_get_temp_dir()).
     * @return T Rückgabe des Callbacks.
     * @throws Exception Wenn das Verzeichnis nicht angelegt werden kann.
     */
    public static function withTemp(callable $callback, string $prefix = 'tmp', ?string $directory = null): mixed {
        $path = self::createTemp($prefix, 0700, $directory);
        try {
            return $callback($path);
        } finally {
            if (self::exists($path)) {
                self::delete($path, true);
            }
        }
    }

    /**
     * Benennt ein Verzeichnis um.
     *
     * @param string $oldName Der alte Name des Verzeichnisses.
     * @param string $newName Der neue Name des Verzeichnisses.
     * @throws FolderNotFoundException Wenn das alte Verzeichnis nicht existiert.
     * @throws Exception Wenn ein Fehler beim Umbenennen auftritt.
     */
    public static function rename(string $oldName, string $newName): void {
        $oldName = self::getRealPath($oldName);
        $newName = self::getRealPath($newName);

        self::validateNotReservedName($newName);

        if (!self::exists($oldName)) {
            self::logErrorAndThrow(FolderNotFoundException::class, "Das Verzeichnis $oldName existiert nicht");
        }

        if (!rename($oldName, $newName)) {
            self::logErrorAndThrow(Exception::class, "Fehler beim Umbenennen des Verzeichnisses von $oldName nach $newName");
        }

        self::logDebug("Verzeichnis umbenannt von $oldName zu $newName");
    }

    /**
     * Löscht ein Verzeichnis und alle darin enthaltenen Dateien und Unterverzeichnisse.
     *
     * Symbolische Links werden als Eintrag entfernt, ihr Ziel bleibt unberührt —
     * auch wenn `$directory` selbst ein Link ist. Sonst löschte ein Link auf
     * `/` oder ein Nachbarverzeichnis Daten außerhalb des gewünschten Bereichs.
     * Das gilt auch für die Schreibweisen `link/` und `link/.`.
     *
     * @param string $directory Das zu löschende Verzeichnis.
     * @param bool $recursive Ob rekursiv gelöscht werden soll.
     * @throws FolderNotFoundException Wenn das Verzeichnis nicht existiert.
     * @throws Exception Wenn ein Fehler beim Löschen auftritt.
     */
    public static function delete(string $directory, bool $recursive = false): void {
        // Mit `/` oder `/.` am Ende meldet is_link das Ziel, nicht den Link.
        $entry = preg_replace('~(?:[/\\\\]\.?)+$~D', '', $directory) ?? $directory;

        // `@`: is_link warnt auf Pfaden außerhalb von open_basedir; die Prüfung übernimmt exists().
        if (@is_link($entry)) {
            self::removeLink($entry);
            return;
        }

        $directory = self::getRealPath($directory);

        if (!self::exists($directory)) {
            self::logErrorAndThrow(FolderNotFoundException::class, "Das Verzeichnis $directory existiert nicht");
        }

        if ($recursive) {
            foreach (self::entries($directory) as $file) {
                $path = $directory . DIRECTORY_SEPARATOR . $file;
                if (is_link($path)) {
                    self::removeLink($path);
                } elseif (is_dir($path)) {
                    self::delete($path, true);
                } else {
                    if (!unlink($path)) {
                        self::logErrorAndThrow(Exception::class, "Fehler beim Löschen der Datei $path");
                    }
                    self::logDebug("Datei gelöscht: $path");
                }
            }
        }

        if (!rmdir($directory)) {
            self::logErrorAndThrow(Exception::class, "Fehler beim Löschen des Verzeichnisses $directory");
        }

        self::logDebug("Verzeichnis gelöscht: $directory");
    }

    /**
     * Entfernt ein leeres Verzeichnis, wenn das gelingt: false statt Ausnahme und
     * ohne Protokolleintrag, wenn es fehlt, gesperrt oder nicht leer ist. Inhalt
     * wird nie gelöscht. Für Aufräumarbeiten, deren Fehlschlag den eigentlichen
     * Fehler nicht verdecken darf.
     *
     * @param string $directory Das zu löschende Verzeichnis.
     * @return bool True, wenn dieser Aufruf das Verzeichnis entfernt hat.
     */
    public static function tryDelete(string $directory): bool {
        // Ein NUL-Byte im Pfad ist ein ValueError, den `@` nicht unterdrückt.
        return !str_contains($directory, "\0") && @rmdir($directory);
    }

    /**
     * Entfernt einen symbolischen Link, ohne sein Ziel anzufassen.
     *
     * @throws Exception Wenn der Link nicht entfernt werden kann.
     */
    private static function removeLink(string $link): void {
        // Unter Windows lassen sich Verzeichnis-Links nur per rmdir entfernen.
        $removed = DIRECTORY_SEPARATOR === '\\' && is_dir($link) ? rmdir($link) : unlink($link);
        if (!$removed) {
            self::logErrorAndThrow(Exception::class, "Fehler beim Entfernen des Links $link");
        }

        self::logDebug("Link entfernt, Ziel unberührt: $link");
    }

    /**
     * Einträge eines Verzeichnisses ohne `.` und `..`.
     *
     * @return list<string>
     * @throws Exception Wenn das Verzeichnis nicht gelesen werden kann.
     */
    private static function entries(string $directory): array {
        // @: unter strengen Error-Handlern (Laravel) wirft sonst schon die Warnung.
        $entries = @scandir($directory);
        if ($entries === false) {
            self::logErrorAndThrow(Exception::class, "Das Verzeichnis $directory kann nicht gelesen werden");
        }

        return array_values(array_diff($entries, ['.', '..']));
    }

    /**
     * Verschiebt ein Verzeichnis von einem Ort zu einem anderen.
     *
     * @param string $sourceDirectory Das Quellverzeichnis.
     * @param string $destinationDirectory Das Zielverzeichnis.
     * @throws FolderNotFoundException Wenn das Quellverzeichnis nicht existiert.
     * @throws Exception Wenn ein Fehler beim Verschieben auftritt.
     */
    public static function move(string $sourceDirectory, string $destinationDirectory): void {
        $sourceDirectory = self::getRealPath($sourceDirectory);
        $destinationDirectory = self::getRealPath($destinationDirectory);

        self::validateNotReservedName($destinationDirectory);

        if (!self::exists($sourceDirectory)) {
            self::logErrorAndThrow(FolderNotFoundException::class, "Das Verzeichnis $sourceDirectory existiert nicht");
        }

        if (!rename($sourceDirectory, $destinationDirectory)) {
            self::logErrorAndThrow(Exception::class, "Fehler beim Verschieben des Verzeichnisses von $sourceDirectory nach $destinationDirectory");
        }

        self::logDebug("Verzeichnis verschoben von $sourceDirectory nach $destinationDirectory");
    }

    /**
     * Gibt alle Unterverzeichnisse eines Verzeichnisses zurück.
     *
     * Die Pfade beginnen mit `$directory` wie übergeben (ab v1.37 nicht mehr
     * per realpath aufgelöst — wie bei {@see Files::get()}); so bleiben
     * Präfix-Vergleiche auch unter einem verlinkten Pfad (Deploy über Symlink)
     * gültig. Verlinkte Verzeichnisse werden aufgeführt; rekursiv abgestiegen
     * wird in sie nur mit `$followSymlinks` — dann mit Schutz gegen Link-Zyklen.
     *
     * @param string $directory Das Verzeichnis, in dem nach Unterverzeichnissen gesucht werden soll.
     * @param bool $recursive Ob rekursiv in Unterverzeichnissen gesucht werden soll.
     * @param bool $followSymlinks Ob in verlinkte Verzeichnisse abgestiegen wird (Standard: false).
     * @param (callable(string): bool)|null $skip Erhält den Pfad jedes Unterverzeichnisses; true
     *                                            lässt es samt Inhalt aus (kein Abstieg).
     * @return list<string> Ein Array mit den gefundenen Unterverzeichnissen.
     */
    public static function get(string $directory, bool $recursive = false, bool $followSymlinks = false, ?callable $skip = null): array {
        if (!self::exists($directory)) {
            return self::logErrorAndReturn([], "Das Verzeichnis $directory existiert nicht");
        }

        $directory = self::withoutTrailingSeparator($directory);
        $real = realpath($directory);
        $visited = $real !== false ? [$real => true] : [];

        return self::collectDirectories($directory, $recursive, $followSymlinks, $skip, $visited);
    }

    /**
     * Wie {@see exists()}, aber ohne Log-Eintrag bei Fehlanzeige — für Prüfungen
     * in heißen Pfaden (je Request, je Ereignis). Gegenstück zu {@see File::isFile()}.
     */
    public static function isDirectory(string $path): bool {
        if (File::isDeviceName($path) || self::isBlockedByOpenBasedir($path)) {
            return false;
        }

        return is_dir($path);
    }

    /**
     * Entfernt nachlaufende Trennzeichen („dir/" -> „dir"), das Wurzelverzeichnis bleibt.
     */
    private static function withoutTrailingSeparator(string $directory): string {
        $trimmed = rtrim($directory, '/\\');

        return $trimmed === '' ? $directory : $trimmed;
    }

    /**
     * @param (callable(string): bool)|null $skip
     * @param array<string, true> $visited Bereits besuchte reale Pfade (Zyklusschutz).
     * @return list<string>
     */
    private static function collectDirectories(string $directory, bool $recursive, bool $followSymlinks, ?callable $skip, array &$visited): array {
        $result = [];

        foreach (self::entries($directory) as $file) {
            $path = $directory . DIRECTORY_SEPARATOR . $file;
            if (!is_dir($path) || ($skip !== null && $skip($path))) {
                continue;
            }

            $result[] = $path;
            if (!$recursive || (is_link($path) && !$followSymlinks)) {
                continue;
            }

            $real = realpath($path);
            if ($real === false || isset($visited[$real])) {
                continue;
            }
            $visited[$real] = true;
            $result = array_merge($result, self::collectDirectories($path, true, $followSymlinks, $skip, $visited));
        }

        return $result;
    }

    /**
     * Überprüft, ob der angegebene Pfad ein absoluter Pfad ist.
     *
     * @param string $path Der zu überprüfende Pfad.
     * @return bool True, wenn der Pfad absolut ist, andernfalls false.
     */
    public static function isAbsolutePath(string $path): bool {
        return File::isAbsolutePath($path);
    }

    /**
     * Löst einen Pfad auf und liefert ihn nur, wenn er innerhalb von `$base`
     * liegt — Schutz gegen `../`-Traversal und Symlink-Ausbrüche.
     *
     * Beide Seiten werden per realpath aufgelöst, verglichen wird mit
     * Trennzeichen (`/data` enthält nicht `/data2`). Relative Pfade gelten
     * relativ zu `$base`, absolute werden unverändert geprüft. Ob Datei oder
     * Verzeichnis gefordert ist, prüft der Aufrufer am Ergebnis.
     *
     * @param string $base Das erlaubte Basisverzeichnis.
     * @param string $path Relativer oder absoluter Pfad.
     * @param bool $allowBase Ob `$base` selbst ein zulässiges Ergebnis ist (Standard: false).
     * @return string|null Der aufgelöste Pfad oder null bei Ausbruch, Fehlen oder open_basedir-Sperre.
     */
    public static function resolveWithin(string $base, string $path, bool $allowBase = false): ?string {
        if (trim($base) === '' || trim($path) === '' || self::isBlockedByOpenBasedir($base)) {
            return null;
        }

        // `@`: realpath warnt, wenn ein Link aus open_basedir herauszeigt.
        $realBase = @realpath($base);
        if ($realBase === false) {
            return null;
        }

        $candidate = File::isAbsolutePath($path) ? $path : $realBase . DIRECTORY_SEPARATOR . $path;
        $real = @realpath($candidate);
        if ($real === false) {
            return null;
        }

        if ($real === $realBase) {
            return $allowBase ? $real : null;
        }

        return str_starts_with($real, rtrim($realBase, '/\\') . DIRECTORY_SEPARATOR) ? $real : null;
    }

    /**
     * Berechnet die Gesamtgröße eines Verzeichnisses in Bytes.
     *
     * @param string $directory Der Pfad des Verzeichnisses.
     * @param bool $recursive Rekursiv die Größe berechnen (Standard: true).
     * @return int Die Größe in Bytes.
     * @throws FolderNotFoundException Wenn das Verzeichnis nicht existiert.
     */
    public static function size(string $directory, bool $recursive = true): int {
        $directory = self::getRealPath($directory);
        if (!self::exists($directory)) {
            self::logErrorAndThrow(FolderNotFoundException::class, "Verzeichnis nicht gefunden: $directory");
        }

        $size = 0;
        $iterator = $recursive
            ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS))
            : new DirectoryIterator($directory);

        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $size += $file->getSize();
            }
        }

        return self::logDebugAndReturn($size, "Verzeichnisgröße berechnet: $directory = $size Bytes");
    }

    /**
     * Prüft ob ein Verzeichnis leer ist.
     *
     * @param string $directory Der Pfad des Verzeichnisses.
     * @return bool True wenn das Verzeichnis leer ist.
     * @throws FolderNotFoundException Wenn das Verzeichnis nicht existiert.
     */
    public static function isEmpty(string $directory): bool {
        $directory = self::getRealPath($directory);
        if (!self::exists($directory)) {
            self::logErrorAndThrow(FolderNotFoundException::class, "Verzeichnis nicht gefunden: $directory");
        }

        $iterator = new DirectoryIterator($directory);
        foreach ($iterator as $item) {
            if (!$item->isDot()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Leert ein Verzeichnis (löscht alle Inhalte, behält das Verzeichnis).
     *
     * Symbolische Links darin werden als Eintrag entfernt, ihr Ziel bleibt unberührt.
     * Ist `$directory` selbst ein Link, wird das verlinkte Verzeichnis geleert, der Link bleibt.
     *
     * @param string $directory Der Pfad des Verzeichnisses.
     * @param bool $recursive Unterverzeichnisse rekursiv leeren (Standard: true).
     * @throws FolderNotFoundException Wenn das Verzeichnis nicht existiert.
     * @throws Exception Wenn ein Fehler beim Löschen auftritt.
     */
    public static function clean(string $directory, bool $recursive = true): void {
        $directory = self::getRealPath($directory);
        if (!self::exists($directory)) {
            self::logErrorAndThrow(FolderNotFoundException::class, "Verzeichnis nicht gefunden: $directory");
        }

        $iterator = new DirectoryIterator($directory);
        foreach ($iterator as $item) {
            if ($item->isDot()) {
                continue;
            }

            $path = $item->getPathname();
            if ($item->isLink()) {
                self::removeLink($path);
            } elseif ($item->isDir()) {
                if ($recursive) {
                    self::delete($path, true);
                }
            } else {
                File::delete($path);
            }
        }

        self::logDebug("Verzeichnis geleert: $directory");
    }

    /**
     * Zählt die Anzahl der Dateien in einem Verzeichnis.
     *
     * @param string $directory Der Pfad des Verzeichnisses.
     * @param bool $recursive Unterverzeichnisse einbeziehen (Standard: false).
     * @param list<string> $extensions Nur bestimmte Dateierweiterungen zählen (leer = alle).
     * @return int Anzahl der Dateien.
     * @throws FolderNotFoundException Wenn das Verzeichnis nicht existiert.
     */
    public static function fileCount(string $directory, bool $recursive = false, array $extensions = []): int {
        $directory = self::getRealPath($directory);
        if (!self::exists($directory)) {
            self::logErrorAndThrow(FolderNotFoundException::class, "Verzeichnis nicht gefunden: $directory");
        }

        $count = 0;
        $iterator = $recursive
            ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS))
            : new DirectoryIterator($directory);

        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }

            if (empty($extensions)) {
                $count++;
            } else {
                $ext = strtolower(pathinfo($file->getFilename(), PATHINFO_EXTENSION));
                if (in_array($ext, array_map('strtolower', $extensions), true)) {
                    $count++;
                }
            }
        }

        return $count;
    }

    /**
     * Zählt die Anzahl der Unterverzeichnisse.
     *
     * @param string $directory Der Pfad des Verzeichnisses.
     * @param bool $recursive Unterverzeichnisse rekursiv zählen (Standard: false).
     * @return int Anzahl der Unterverzeichnisse.
     * @throws FolderNotFoundException Wenn das Verzeichnis nicht existiert.
     */
    public static function folderCount(string $directory, bool $recursive = false): int {
        $directory = self::getRealPath($directory);
        if (!self::exists($directory)) {
            self::logErrorAndThrow(FolderNotFoundException::class, "Verzeichnis nicht gefunden: $directory");
        }

        $count = 0;
        $iterator = $recursive
            ? new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST
            )
            : new DirectoryIterator($directory);
        foreach ($iterator as $item) {
            if ($iterator instanceof \DirectoryIterator && $item->isDot()) {
                continue;
            }
            if ($item->isDir()) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Findet Dateien nach einem Glob-Pattern.
     *
     * @param string $directory Der Pfad des Verzeichnisses.
     * @param string $pattern Das Glob-Pattern (z.B. '*.txt', '*.{jpg,png}').
     * @param bool $recursive Rekursiv suchen (Standard: false).
     * @return string[] Array mit gefundenen Dateipfaden.
     * @throws FolderNotFoundException Wenn das Verzeichnis nicht existiert.
     */
    public static function findByPattern(string $directory, string $pattern, bool $recursive = false): array {
        $directory = self::getRealPath($directory);
        if (!self::exists($directory)) {
            self::logErrorAndThrow(FolderNotFoundException::class, "Verzeichnis nicht gefunden: $directory");
        }

        if (!$recursive) {
            $results = glob(rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $pattern, GLOB_BRACE);
            return $results !== false ? $results : [];
        }

        $results = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file->isFile() && fnmatch($pattern, $file->getFilename())) {
                $results[] = $file->getPathname();
            }
        }

        return $results;
    }

    /**
     * Gibt die neueste Datei im Verzeichnis zurück.
     *
     * @param string $directory Der Pfad des Verzeichnisses.
     * @param bool $recursive Unterverzeichnisse einbeziehen (Standard: false).
     * @param list<string> $extensions Nur bestimmte Dateierweiterungen (leer = alle).
     * @return string|null Pfad zur neuesten Datei oder null wenn leer.
     * @throws FolderNotFoundException Wenn das Verzeichnis nicht existiert.
     */
    public static function getNewest(string $directory, bool $recursive = false, array $extensions = []): ?string {
        $directory = self::getRealPath($directory);
        if (!self::exists($directory)) {
            self::logErrorAndThrow(FolderNotFoundException::class, "Verzeichnis nicht gefunden: $directory");
        }

        $newestFile = null;
        $newestTime = 0;

        $iterator = $recursive
            ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS))
            : new DirectoryIterator($directory);

        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }

            if (!empty($extensions)) {
                $ext = strtolower(pathinfo($file->getFilename(), PATHINFO_EXTENSION));
                if (!in_array($ext, array_map('strtolower', $extensions), true)) {
                    continue;
                }
            }

            $mtime = $file->getMTime();
            if ($mtime > $newestTime) {
                $newestTime = $mtime;
                $newestFile = $file->getPathname();
            }
        }

        return $newestFile;
    }

    /**
     * Gibt die älteste Datei im Verzeichnis zurück.
     *
     * @param string $directory Der Pfad des Verzeichnisses.
     * @param bool $recursive Unterverzeichnisse einbeziehen (Standard: false).
     * @param list<string> $extensions Nur bestimmte Dateierweiterungen (leer = alle).
     * @return string|null Pfad zur ältesten Datei oder null wenn leer.
     * @throws FolderNotFoundException Wenn das Verzeichnis nicht existiert.
     */
    public static function getOldest(string $directory, bool $recursive = false, array $extensions = []): ?string {
        $directory = self::getRealPath($directory);
        if (!self::exists($directory)) {
            self::logErrorAndThrow(FolderNotFoundException::class, "Verzeichnis nicht gefunden: $directory");
        }

        $oldestFile = null;
        $oldestTime = PHP_INT_MAX;

        $iterator = $recursive
            ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS))
            : new DirectoryIterator($directory);

        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }

            if (!empty($extensions)) {
                $ext = strtolower(pathinfo($file->getFilename(), PATHINFO_EXTENSION));
                if (!in_array($ext, array_map('strtolower', $extensions), true)) {
                    continue;
                }
            }

            $mtime = $file->getMTime();
            if ($mtime < $oldestTime) {
                $oldestTime = $mtime;
                $oldestFile = $file->getPathname();
            }
        }

        return $oldestFile;
    }

    /**
     * Gibt die größte Datei im Verzeichnis zurück.
     *
     * @param string $directory Der Pfad des Verzeichnisses.
     * @param bool $recursive Unterverzeichnisse einbeziehen (Standard: false).
     * @return string|null Pfad zur größten Datei oder null wenn leer.
     * @throws FolderNotFoundException Wenn das Verzeichnis nicht existiert.
     */
    public static function getLargest(string $directory, bool $recursive = false): ?string {
        $directory = self::getRealPath($directory);
        if (!self::exists($directory)) {
            self::logErrorAndThrow(FolderNotFoundException::class, "Verzeichnis nicht gefunden: $directory");
        }

        $largestFile = null;
        $largestSize = 0;

        $iterator = $recursive
            ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS))
            : new DirectoryIterator($directory);

        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }

            $size = $file->getSize();
            if ($size > $largestSize) {
                $largestSize = $size;
                $largestFile = $file->getPathname();
            }
        }

        return $largestFile;
    }

    /**
     * Gibt den Zeitpunkt der letzten Modifikation eines Verzeichnisses zurück.
     *
     * @param string $directory Der Pfad des Verzeichnisses.
     * @return int Unix-Timestamp der letzten Modifikation.
     * @throws FolderNotFoundException Wenn das Verzeichnis nicht existiert.
     */
    public static function modifiedTime(string $directory): int {
        $directory = self::getRealPath($directory);
        if (!self::exists($directory)) {
            self::logErrorAndThrow(FolderNotFoundException::class, "Verzeichnis nicht gefunden: $directory");
        }

        $time = filemtime($directory);
        if ($time === false) {
            self::logErrorAndThrow(FolderNotFoundException::class, "Fehler beim Abrufen der Modifikationszeit: $directory");
        }

        return $time;
    }

    /**
     * Gibt den Erstellungszeitpunkt eines Verzeichnisses zurück (plattformabhängig).
     * Hinweis: Auf Unix-Systemen wird oft die ctime (inode change time) zurückgegeben.
     *
     * @param string $directory Der Pfad des Verzeichnisses.
     * @return int Unix-Timestamp der Erstellung.
     * @throws FolderNotFoundException Wenn das Verzeichnis nicht existiert.
     */
    public static function createdTime(string $directory): int {
        $directory = self::getRealPath($directory);
        if (!self::exists($directory)) {
            self::logErrorAndThrow(FolderNotFoundException::class, "Verzeichnis nicht gefunden: $directory");
        }

        $time = filectime($directory);
        if ($time === false) {
            self::logErrorAndThrow(FolderNotFoundException::class, "Fehler beim Abrufen der Erstellungszeit: $directory");
        }

        return $time;
    }

    /**
     * Gibt den Zeitpunkt des letzten Zugriffs auf ein Verzeichnis zurück.
     *
     * @param string $directory Der Pfad des Verzeichnisses.
     * @return int Unix-Timestamp des letzten Zugriffs.
     * @throws FolderNotFoundException Wenn das Verzeichnis nicht existiert.
     */
    public static function accessTime(string $directory): int {
        $directory = self::getRealPath($directory);
        if (!self::exists($directory)) {
            self::logErrorAndThrow(FolderNotFoundException::class, "Verzeichnis nicht gefunden: $directory");
        }

        $time = fileatime($directory);
        if ($time === false) {
            self::logErrorAndThrow(FolderNotFoundException::class, "Fehler beim Abrufen der Zugriffszeit: $directory");
        }

        return $time;
    }

    /**
     * Überprüft, ob ein Verzeichnis lesbar ist.
     *
     * @param string $directory Der Pfad des Verzeichnisses.
     * @param bool $logging Ob Protokollierung aktiviert ist (Standard: true). Mit false
     *                      meldet auch eine Sperre durch open_basedir nichts.
     * @return bool True, wenn das Verzeichnis lesbar ist, andernfalls false.
     */
    public static function isReadable(string $directory, bool $logging = true): bool {
        if (!$logging) {
            return !File::isDeviceName($directory) && @is_dir($directory) && @is_readable($directory);
        }
        $directory = self::getRealPath($directory);
        if (!self::exists($directory)) {
            return self::logErrorAndReturn(false, "Verzeichnis existiert nicht: $directory");
        }
        if (!is_readable($directory)) {
            return self::logErrorAndReturn(false, "Verzeichnis ist nicht lesbar: $directory");
        }
        return true;
    }

    /**
     * Überprüft, ob ein Verzeichnis beschreibbar ist.
     *
     * @param string $directory Der Pfad des Verzeichnisses.
     * @param bool $logging Ob Protokollierung aktiviert ist (Standard: true). Mit false
     *                      meldet auch eine Sperre durch open_basedir nichts.
     * @return bool True, wenn das Verzeichnis beschreibbar ist, andernfalls false.
     */
    public static function isWritable(string $directory, bool $logging = true): bool {
        if (!$logging) {
            return !File::isDeviceName($directory) && @is_dir($directory) && @is_writable($directory);
        }
        $directory = self::getRealPath($directory);
        if (!self::exists($directory)) {
            return self::logErrorAndReturn(false, "Verzeichnis existiert nicht: $directory");
        }
        if (!is_writable($directory)) {
            return self::logErrorAndReturn(false, "Verzeichnis ist nicht beschreibbar: $directory");
        }
        return true;
    }

    /**
     * Gibt die kleinste Datei im Verzeichnis zurück.
     *
     * @param string $directory Der Pfad des Verzeichnisses.
     * @param bool $recursive Unterverzeichnisse einbeziehen (Standard: false).
     * @param bool $includeEmpty Leere Dateien (0 Bytes) einbeziehen (Standard: false).
     * @return string|null Pfad zur kleinsten Datei oder null wenn leer.
     * @throws FolderNotFoundException Wenn das Verzeichnis nicht existiert.
     */
    public static function getSmallest(string $directory, bool $recursive = false, bool $includeEmpty = false): ?string {
        $directory = self::getRealPath($directory);
        if (!self::exists($directory)) {
            self::logErrorAndThrow(FolderNotFoundException::class, "Verzeichnis nicht gefunden: $directory");
        }

        $smallestFile = null;
        $smallestSize = PHP_INT_MAX;

        $iterator = $recursive
            ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS))
            : new DirectoryIterator($directory);

        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }

            $size = $file->getSize();
            if (!$includeEmpty && $size === 0) {
                continue;
            }

            if ($size < $smallestSize) {
                $smallestSize = $size;
                $smallestFile = $file->getPathname();
            }
        }

        return $smallestFile;
    }

    /**
     * Gibt die Berechtigungen eines Verzeichnisses zurück.
     *
     * @param string $directory Der Pfad des Verzeichnisses.
     * @param bool $octal Als Oktalzahl zurückgeben (Standard: true), sonst als Integer.
     * @return string|int Berechtigungen als Oktalstring (z.B. '0755') oder Integer.
     * @throws FolderNotFoundException Wenn das Verzeichnis nicht existiert.
     */
    public static function permissions(string $directory, bool $octal = true): string|int {
        $directory = self::getRealPath($directory);
        if (!self::exists($directory)) {
            self::logErrorAndThrow(FolderNotFoundException::class, "Verzeichnis nicht gefunden: $directory");
        }

        $perms = fileperms($directory);
        if ($perms === false) {
            self::logErrorAndThrow(FolderNotFoundException::class, "Fehler beim Abrufen der Berechtigungen: $directory");
        }

        // Nur die letzten 4 Oktalziffern (Berechtigungen ohne Dateityp)
        $perms = $perms & 0777;

        return $octal ? sprintf('%04o', $perms) : $perms;
    }

    /**
     * Gibt den Eigentümer eines Verzeichnisses zurück.
     *
     * @param string $directory Der Pfad des Verzeichnisses.
     * @param bool $asName Als Benutzername zurückgeben (Standard: true), sonst als UID.
     * @return string|int Benutzername oder UID.
     * @throws FolderNotFoundException Wenn das Verzeichnis nicht existiert.
     */
    public static function owner(string $directory, bool $asName = true): string|int {
        $directory = self::getRealPath($directory);
        if (!self::exists($directory)) {
            self::logErrorAndThrow(FolderNotFoundException::class, "Verzeichnis nicht gefunden: $directory");
        }

        $uid = fileowner($directory);
        if ($uid === false) {
            self::logErrorAndThrow(FolderNotFoundException::class, "Fehler beim Abrufen des Eigentümers: $directory");
        }

        if (!$asName) {
            return $uid;
        }

        // posix_getpwuid nur auf Unix verfügbar
        if (function_exists('posix_getpwuid')) {
            $info = posix_getpwuid($uid);
            if ($info !== false) {
                return $info['name'];
            }
        }

        return $uid;
    }

    /**
     * Gibt die Gruppe eines Verzeichnisses zurück.
     *
     * @param string $directory Der Pfad des Verzeichnisses.
     * @param bool $asName Als Gruppenname zurückgeben (Standard: true), sonst als GID.
     * @return string|int Gruppenname oder GID.
     * @throws FolderNotFoundException Wenn das Verzeichnis nicht existiert.
     */
    public static function group(string $directory, bool $asName = true): string|int {
        $directory = self::getRealPath($directory);
        if (!self::exists($directory)) {
            self::logErrorAndThrow(FolderNotFoundException::class, "Verzeichnis nicht gefunden: $directory");
        }

        $gid = filegroup($directory);
        if ($gid === false) {
            self::logErrorAndThrow(FolderNotFoundException::class, "Fehler beim Abrufen der Gruppe: $directory");
        }

        if (!$asName) {
            return $gid;
        }

        // posix_getgrgid nur auf Unix verfügbar
        if (function_exists('posix_getgrgid')) {
            $info = posix_getgrgid($gid);
            if ($info !== false) {
                return $info['name'];
            }
        }

        return $gid;
    }
}
