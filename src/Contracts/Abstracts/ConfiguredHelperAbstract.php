<?php
/*
 * Created on   : Mon Mar 17 2025
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ConfiguredHelperAbstract.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\Contracts\Abstracts;

use ConfigToolkit\{CommandBuilder, ConfigLoader};
use Exception;
use InvalidArgumentException;
use ReflectionClass;

/**
 * Abstrakte Basisklasse für Helper mit Executable-Konfiguration.
 *
 * Nutzt den CommandBuilder aus dem ConfigToolkit für elegantes Command-Building.
 * Jede abgeleitete Klasse definiert ihre CONFIG_FILE Konstante.
 */
abstract class ConfiguredHelperAbstract extends HelperAbstract {
    protected const CONFIG_FILE = '';

    private static ?ConfigLoader $configLoader = null;

    /**
     * Statische Speicherung der CommandBuilder pro Klasse/Config-Datei.
     * @var array<string, CommandBuilder>
     */
    private static array $commandBuilders = [];

    /** Ob der installierte CommandBuilder Listen als Platzhalterwert annimmt (null = noch nicht geprueft). */
    private static ?bool $builderTakesLists = null;

    /**
     * Gibt den vollständigen Befehl zurück, der in der Konfiguration definiert ist und fügt die Parameter hinzu.
     *
     * Ein Wert darf eine Liste sein: Sie steht fuer mehrere Argumente an einem Platzhalter,
     * jedes Element wird einzeln escaped und nie am Inhalt gedeutet
     * (['[INPUT]' => [$a, $b]] statt implode(' ', array_map('escapeshellarg', ...))).
     *
     * @param string $commandName Der Name des Kommandos.
     * @param array<string, string|list<string>> $params Die Parameter, die in der Konfiguration ersetzt werden sollen.
     * @param string $type Der Typ der Konfiguration (z.B. 'shellExecutables').
     * @return string|null Der vollständige Befehl oder null bei Fehler.
     */
    protected static function getConfiguredCommand(string $commandName, array $params = [], string $type = 'shellExecutables'): ?string {
        $builder = self::getCommandBuilder();
        $command = $builder->build($commandName, self::listParamsForBuilder($params), [], $type);

        if ($command !== null) {
            self::logDebug("Kommando generiert für '$commandName': $command");
        }

        return $command;
    }

    /**
     * Programm und Argumente eines konfigurierten Kommandos als Argumentliste fuer
     * {@see \CommonToolkit\Helper\Shell::run()} bzw. {@see \CommonToolkit\Helper\Shell::execute()}.
     *
     * Ohne Shell braucht es kein Escaping: jedes Konfigurationsargument wird nach
     * der Platzhalter-Ersetzung unveraendert zu einem Argument. Ein Argument, das
     * nur aus einem Platzhalter mit leerem Wert besteht, entfaellt (wie bei
     * getConfiguredCommand()). Shell-Operatoren in der Konfiguration (Pipes,
     * Umleitungen) funktionieren auf diesem Weg nicht.
     *
     * @param string $commandName Der Name des Kommandos.
     * Eine Liste als Wert steht fuer mehrere Argumente; sie ist nur an einem Argument
     * erlaubt, das ausschliesslich aus dem Platzhalter besteht.
     *
     * @param array<string, string|list<string>> $params Die Platzhalter-Ersetzungen (z. B. ['[INPUT]' => $datei]).
     * @param string $type Der Typ der Konfiguration (z.B. 'shellExecutables').
     * @return list<string>|null Programm und Argumente oder null, wenn das Kommando nicht konfiguriert oder nicht verfuegbar ist.
     * @throws InvalidArgumentException Wenn eine Liste in ein Argument mit eingebettetem Platzhalter eingesetzt werden soll.
     */
    protected static function getConfiguredArgv(string $commandName, array $params = [], string $type = 'shellExecutables'): ?array {
        $config = self::getCommandBuilder()->getExecutableConfig($commandName, $type);
        $path = $config['path'] ?? null;
        if (!is_string($path) || trim($path) === '') {
            self::logDebug("Kein Pfad fuer '$commandName' in '$type' konfiguriert");
            return null;
        }

        $argv = [$path];
        $arguments = $config['arguments'] ?? [];
        $lists = [];
        $scalars = [];
        foreach ($params as $placeholder => $value) {
            if (is_array($value)) {
                $lists[$placeholder] = $value;
            } else {
                $scalars[$placeholder] = $value;
            }
        }
        foreach (is_array($arguments) ? $arguments : [] as $argument) {
            $argument = (string) $argument;
            if (array_key_exists($argument, $lists)) {
                foreach ($lists[$argument] as $element) {
                    $argv[] = (string) $element;
                }
                continue;
            }
            foreach (array_keys($lists) as $placeholder) {
                if ($placeholder !== '' && str_contains($argument, (string) $placeholder)) {
                    throw new InvalidArgumentException("Argumentliste fuer den eingebetteten Platzhalter '$placeholder' in '$argument' nicht moeglich");
                }
            }
            $resolved = $scalars === [] ? $argument : str_replace(array_keys($scalars), array_values($scalars), $argument);
            if (array_key_exists($argument, $params) && trim($resolved) === '') {
                continue;
            }
            $argv[] = $resolved;
        }

        self::logDebug("Argumentliste generiert fuer '$commandName': " . implode(' ', $argv));

        return $argv;
    }

    /**
     * Gibt den vollständigen Java-Befehl zurück (java -jar ...).
     *
     * @param string $commandName Der Name des Java-Executables.
     * @param array<string, string|list<string>> $params Die Parameter, die in der Konfiguration ersetzt werden sollen (Liste = mehrere Argumente).
     * @param string $javaSection Die Sektion für Java-Executables.
     * @return string|null Der vollständige Befehl oder null bei Fehler.
     */
    protected static function getConfiguredJavaCommand(string $commandName, array $params = [], string $javaSection = 'javaExecutables'): ?string {
        $builder = self::getCommandBuilder();
        $command = $builder->buildJava($commandName, self::listParamsForBuilder($params), [], $javaSection);

        if ($command !== null) {
            self::logDebug("Java-Kommando generiert für '$commandName': $command");
        }

        return $command;
    }

    /**
     * Reicht Listenwerte an den CommandBuilder durch, sofern er sie kennt (config-toolkit
     * mit strengem Modus). Ein aelterer CommandBuilder bekommt stattdessen die einzeln
     * escapte Folge als Zeichenkette - er uebernimmt sie unveraendert, das Ergebnis ist
     * dasselbe: ein Argument je Listenelement.
     *
     * Der Rueckgabetyp bleibt bewusst offen: Welche Werte build() annimmt, haengt von der
     * installierten config-toolkit-Fassung ab (bis 0.5.15 nur Zeichenketten).
     *
     * @param array<string, string|list<string>> $params
     * @return array<string, mixed>
     */
    private static function listParamsForBuilder(array $params): array {
        // Reflection statt method_exists(): die Antwort haengt von der installierten
        // Fassung ab und darf von der statischen Analyse nicht vorweggenommen werden.
        self::$builderTakesLists ??= (new ReflectionClass(CommandBuilder::class))->hasMethod('setStrictMode');
        if (self::$builderTakesLists) {
            return $params;
        }

        foreach ($params as $placeholder => $value) {
            if (is_array($value)) {
                $params[$placeholder] = implode(' ', array_map(static fn ($element): string => escapeshellarg((string) $element), $value));
            }
        }

        return $params;
    }

    /**
     * Prüft ob ein Executable verfügbar ist.
     *
     * @param string $commandName Der Name des Kommandos.
     * @param string $type Der Typ der Konfiguration (z.B. 'shellExecutables').
     * @return bool True wenn das Executable verfügbar ist.
     */
    protected static function isExecutableAvailable(string $commandName, string $type = 'shellExecutables'): bool {
        $builder = self::getCommandBuilder();
        return $builder->isAvailable($commandName, $type);
    }

    /**
     * Gibt den Pfad eines Executables zurück.
     *
     * @param string $commandName Der Name des Kommandos.
     * @param string $type Der Typ der Konfiguration (z.B. 'shellExecutables').
     * @return string|null Der Pfad oder null wenn nicht gefunden.
     */
    protected static function getExecutablePath(string $commandName, string $type = 'shellExecutables'): ?string {
        $builder = self::getCommandBuilder();
        return $builder->getPath($commandName, $type);
    }

    /**
     * Holt die Konfiguration für ein bestimmtes Kommando und ersetzt Platzhalter.
     *
     * @param string $commandName Der Name des Kommandos.
     * @param array<string, string> $params Die Parameter, die in der Konfiguration ersetzt werden sollen.
     * @param string $type Der Typ der Konfiguration (z.B. 'shellExecutables').
     * @return array<string, mixed>|null Die Konfiguration des Executables oder null bei Fehler.
     */
    protected static function getResolvedExecutableConfig(string $commandName, array $params = [], string $type = 'shellExecutables'): ?array {
        $configLoader = self::getConfigLoader();
        $executable = $configLoader->getWithReplaceParams($type, $commandName, $params, null);

        if (!$executable) {
            return self::logErrorAndReturn(null, "Keine Konfiguration für '$commandName' gefunden in '$type'.");
        } elseif (empty($executable['path'])) {
            return self::logErrorAndReturn(null, "Kein Pfad für '$commandName' in der Konfiguration gefunden.");
        }

        return $executable;
    }

    /**
     * Holt alle Instanzen eines bestimmten Typs aus der Konfiguration.
     *
     * @template T of object
     * @param string $configKey Der Schlüssel in der Konfiguration.
     * @param class-string<T> $class Der Klassentyp, den die Instanzen haben sollen.
     * @return array<array-key, T> Ein Array von Instanzen des angegebenen Typs.
     */
    protected static function getExecutableInstances(string $configKey, string $class): array {
        $configLoader = self::getConfigLoader();
        $items = $configLoader->get($configKey);
        $executables = [];

        foreach ($items as $name => $config) {
            $executables[$name] = new $class($config);
        }

        return $executables;
    }

    /**
     * Gibt den CommandBuilder zurück, initialisiert ihn bei Bedarf.
     * WICHTIG: Jede Config-Datei bekommt ihren eigenen CommandBuilder.
     */
    protected static function getCommandBuilder(): CommandBuilder {
        $configFile = static::CONFIG_FILE;

        if (!isset(self::$commandBuilders[$configFile])) {
            $configLoader = self::getConfigLoader();
            self::$commandBuilders[$configFile] = new CommandBuilder($configLoader);
        }

        return self::$commandBuilders[$configFile];
    }

    /**
     * Initialisiert ConfigLoader, falls noch nicht geschehen
     */
    protected static function getConfigLoader(): ConfigLoader {
        if (empty(static::CONFIG_FILE)) {
            self::logErrorAndThrow(Exception::class, "Fehler: CONFIG_FILE wurde nicht definiert in " . static::class);
        }

        if (!self::$configLoader) {
            self::$configLoader = ConfigLoader::getInstance(self::$logger);
        }

        // Erst nach der Initialisierung prüfen, ob die Datei bereits geladen wurde
        if (!self::$configLoader->hasLoadedConfigFile(static::CONFIG_FILE)) {
            self::$configLoader->loadConfigFile(static::CONFIG_FILE);
        }

        return self::$configLoader;
    }

    /**
     * Setzt den CommandBuilder zurück (nützlich für Tests).
     */
    protected static function resetCommandBuilder(): void {
        $configFile = static::CONFIG_FILE;
        unset(self::$commandBuilders[$configFile]);
    }

    /**
     * Setzt alle CommandBuilder zurück (nützlich für Tests).
     */
    protected static function resetAllCommandBuilders(): void {
        self::$commandBuilders = [];
    }
}
