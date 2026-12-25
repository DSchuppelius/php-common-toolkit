<?php
/*
 * Created on   : Mon Jun 22 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : MediaHelper.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\Helper\Media;

use CommonToolkit\Contracts\Abstracts\ConfiguredHelperAbstract;
use CommonToolkit\Helper\FileSystem\{File, Folder};
use CommonToolkit\Helper\Shell;

/**
 * Generischer Medien-Helper auf Basis von FFmpeg (Audio-/Video-Konvertierung,
 * Metadaten), OpenAI Whisper (Speech-to-Text) und Piper/eSpeak-NG (Text-to-Speech).
 *
 * Die Executables werden über media_executables.json aufgelöst (Pfad + Verfügbarkeit).
 * Die FFmpeg-/Whisper-Kommandozeilen sind von Natur aus dynamisch (Codec-Argumente
 * vor der Ausgabedatei, optionale Sprache) und werden deshalb hier escaped
 * zusammengesetzt – nicht als statische Argument-Templates.
 *
 * Deployment-spezifische Pfade (Whisper-/Piper-Modellverzeichnisse) werden als
 * Parameter übergeben; dieser Helper kennt keine anwendungsspezifischen Pfade.
 *
 * Jeder Aufruf hat eine Zeitgrenze. Ohne eigene Angabe waechst sie mit der
 * Arbeit: Proben bekommen {@see Shell::TIMEOUT_PROBE}, Wandlungen und Whisper
 * eine Frist nach der Medienlaenge ({@see mediaTimeout()}), die Sprachsynthese
 * eine nach der Textlaenge.
 */
final class MediaHelper extends ConfiguredHelperAbstract {
    protected const CONFIG_FILE = __DIR__ . '/../../../config/media_executables.json';

    /** Invariante FFmpeg-Flags für Konvertierungen. */
    private const FFMPEG_BASE_FLAGS = ['-hide_banner', '-loglevel', 'error'];

    /** FFmpeg-Option, die die Protokolle einer Eingabe begrenzt. */
    private const FFMPEG_PROTOCOL_OPTION = '-protocol_whitelist';

    /**
     * Eingabe-Optionen (vor -i): nur lokale Dateien. Eine praeparierte Eingabe
     * (Playlist, Container mit Verweisen) kann damit weder Netz- noch
     * Fremdprotokolle (http, tcp, concat, subfile, crypto, data, ...) oeffnen.
     */
    private const FFMPEG_INPUT_FLAGS = [self::FFMPEG_PROTOCOL_OPTION, 'file,pipe'];

    /**
     * Whisper-Ausgabeformate, die genau eine Datei erzeugen.
     *
     * @var list<string>
     */
    public const WHISPER_FORMATS = ['txt', 'vtt', 'srt', 'tsv', 'json'];

    /**
     * Sekunden Laufzeit je Sekunde Medienlaenge fuer FFmpeg-Wandlungen
     * (Software-Encoding von HD liegt etwa bei 1-2x Realzeit).
     */
    public const TRANSCODE_SECONDS_PER_MEDIA_SECOND = 4.0;

    /** Sekunden Laufzeit je Sekunde Medienlaenge fuer Whisper auf der CPU (base/small um 1x, medium deutlich langsamer). */
    public const TRANSCRIBE_SECONDS_PER_MEDIA_SECOND = 10.0;

    /** Grundwert der Whisper-Zeitgrenze: Anlauf und Laden des Modells. */
    public const TRANSCRIBE_TIMEOUT_BASE = 600.0;

    /** Sekunden Laufzeit je Zeichen fuer die Sprachsynthese (gesprochen etwa 15 Zeichen je Sekunde). */
    public const SPEECH_SECONDS_PER_CHARACTER = 0.1;

    public static function isFfmpegAvailable(): bool {
        return self::isExecutableAvailable('ffmpeg');
    }

    public static function isWhisperAvailable(): bool {
        return self::isExecutableAvailable('whisper');
    }

    /**
     * Prüft, ob ein konfiguriertes Medien-Executable verfügbar ist
     * (z.B. 'ffmpeg', 'whisper', 'piper-tts', 'espeak-ng').
     */
    public static function isAvailable(string $name): bool {
        return self::isExecutableAvailable($name);
    }

    /**
     * Zeitgrenze fuer einen Lauf, dessen Dauer mit der Medienlaenge waechst
     * (FFmpeg-Wandlung, Einzelbilder, Whisper): $base plus $secondsPerMediaSecond
     * je Sekunde Medienlaenge, hoechstens {@see Shell::MAX_SCALED_TIMEOUT}, nie
     * unter {@see Shell::getDefaultTimeout()}. Ohne bekannte Laenge (Probe
     * fehlgeschlagen) gilt der Deckel.
     *
     * @param float|null $durationSeconds Medienlaenge, z. B. 'duration' aus getAudioInfo()/getVideoInfo().
     * @param float $secondsPerMediaSecond Realzeit-Faktor (TRANSCODE_... bzw. TRANSCRIBE_SECONDS_PER_MEDIA_SECOND).
     * @param float|null $base Grundwert in Sekunden; null = {@see Shell::getDefaultTimeout()}.
     */
    public static function mediaTimeout(?float $durationSeconds, float $secondsPerMediaSecond = self::TRANSCODE_SECONDS_PER_MEDIA_SECOND, ?float $base = null): float {
        if ($durationSeconds === null || !is_finite($durationSeconds) || $durationSeconds <= 0.0) {
            return max(Shell::getDefaultTimeout(), Shell::MAX_SCALED_TIMEOUT);
        }

        return Shell::scaledTimeout($durationSeconds, $secondsPerMediaSecond, $base);
    }

    /**
     * Konvertiert eine Mediendatei mit FFmpeg.
     *
     * Baut `ffmpeg -hide_banner -loglevel error -protocol_whitelist file,pipe -i <input> [-vn] <codecArgs...> <output>`.
     * Die Codec-Argumente (z.B. ['-c:a','libmp3lame','-q:a','2'] bzw. ['-c:v','libx264',…])
     * werden einzeln escaped; der Aufrufer ist für deren inhaltliche Gültigkeit zuständig.
     *
     * Die Eingabe ist eine lokale Datei: FFmpeg oeffnet fuer sie nur die Protokolle
     * file und pipe. Eine Netzadresse als $input wird damit abgelehnt, ebenso Verweise
     * auf Netz- oder Fremdprotokolle im Inhalt der Datei.
     *
     * @param string[] $codecArgs Codec-/Filter-Argumente in der Reihenfolge für FFmpeg
     * @param list<string> $output Referenz: Shell-Ausgabe (stdout+stderr)
     * @param bool $stripVideo true entfernt den Videostream (-vn, Audio-Konvertierung);
     *                         false behält ihn (Video-Konvertierung)
     * @param float|null $timeout Sekunden bis zum Abbruch; null = nach der Medienlaenge
     *                            ({@see mediaTimeout()}, vorher eine Probe). Bei
     *                            Ueberschreitung false, $output endet mit "Zeitgrenze N s ueberschritten".
     * @return bool true bei Erfolg (Exit 0 und Ausgabedatei vorhanden)
     */
    public static function convert(string $input, string $outputFile, array $codecArgs, array &$output = [], int &$returnCode = 0, bool $stripVideo = true, ?float $timeout = null): bool {
        $path = self::getExecutablePath('ffmpeg');
        if ($path === null) {
            return self::logErrorAndReturn(false, 'FFmpeg ist nicht verfügbar (media_executables.json).');
        }
        $timeout ??= self::mediaTimeout(self::probeDuration($input));

        $argv = [$path, ...self::FFMPEG_BASE_FLAGS, ...self::FFMPEG_INPUT_FLAGS, '-i', $input];
        if ($stripVideo) {
            $argv[] = '-vn';
        }
        foreach ($codecArgs as $arg) {
            $argv[] = (string) $arg;
        }
        $argv[] = $outputFile;

        if (!Shell::execute($argv, $output, $returnCode, $timeout)) {
            return self::logErrorAndReturn(false, 'FFmpeg-Konvertierung fehlgeschlagen: ' . implode("\n", $output));
        }

        return File::exists($outputFile);
    }

    /**
     * Führt eine FFmpeg-Probe aus und liefert die (stderr-)Ausgabe als String.
     *
     * @param float|null $timeout Sekunden bis zum Abbruch; null = {@see Shell::TIMEOUT_PROBE}. Bei Ueberschreitung null.
     */
    private static function probe(string $file, ?float $timeout = null): ?string {
        if (!File::exists($file) || !self::isFfmpegAvailable()) {
            return null;
        }
        $timeout ??= Shell::TIMEOUT_PROBE;

        $argv = self::getConfiguredArgv('ffmpeg-info', ['[INPUT]' => $file]);
        if ($argv === null) {
            return null;
        }
        $argv = self::withInputProtocolLimit($argv);

        $output = [];
        $returnCode = 0;
        // FFmpeg gibt Metadaten auf stderr aus und beendet sich ohne Ausgabedatei mit Exit 1;
        // Shell::execute() sammelt stdout und stderr gemeinsam, der Exit-Code ist hier unerheblich.
        Shell::execute($argv, $output, $returnCode, $timeout);
        if ($returnCode === Shell::EXIT_TIMEOUT) {
            return self::logErrorAndReturn(null, 'FFmpeg-Probe abgebrochen: ' . Shell::timeoutMessage($timeout));
        }

        return implode("\n", $output);
    }

    /**
     * Medienlaenge in Sekunden aus der Probe-Ausgabe ("Duration: 00:01:02.50").
     */
    private static function parseDuration(string $probeOutput): ?float {
        if (preg_match('/Duration:\s*(\d+):(\d+):(\d+(?:\.\d+)?)/', $probeOutput, $matches) !== 1) {
            return null;
        }

        return (float) $matches[1] * 3600 + (float) $matches[2] * 60 + (float) $matches[3];
    }

    /**
     * Medienlaenge einer Datei per Probe (Zeitgrenze {@see Shell::TIMEOUT_PROBE});
     * null, wenn sie sich nicht bestimmen laesst.
     */
    private static function probeDuration(string $file): ?float {
        $probeOutput = self::probe($file);

        return $probeOutput === null ? null : self::parseDuration($probeOutput);
    }

    /**
     * Setzt die Protokollgrenze der Eingabe durch: Traegt ein konfiguriertes
     * Kommando (z. B. aus einer ueberschreibenden Konfiguration) keine eigene
     * `-protocol_whitelist`, kommt die Vorgabe vor das erste `-i`.
     *
     * @param list<string> $argv
     * @return list<string>
     */
    private static function withInputProtocolLimit(array $argv): array {
        if (in_array(self::FFMPEG_PROTOCOL_OPTION, $argv, true)) {
            return $argv;
        }

        $input = array_search('-i', $argv, true);
        if (!is_int($input)) {
            return $argv;
        }

        array_splice($argv, $input, 0, self::FFMPEG_INPUT_FLAGS);

        return $argv;
    }

    /**
     * Liest Audio-Metadaten via FFmpeg aus.
     *
     * @param float|null $timeout Sekunden bis zum Abbruch der Probe; null = {@see Shell::TIMEOUT_PROBE}. Bei Ueberschreitung null.
     * @return array{duration?: float, sample_rate?: int, channels?: int, codec?: string, bitrate?: int}|null
     */
    public static function getAudioInfo(string $file, ?float $timeout = null): ?array {
        $outputStr = self::probe($file, $timeout);
        if ($outputStr === null) {
            return null;
        }

        $info = [];

        $duration = self::parseDuration($outputStr);
        if ($duration !== null) {
            $info['duration'] = $duration;
        }
        if (preg_match('/(\d+)\s*Hz/', $outputStr, $matches)) {
            $info['sample_rate'] = (int) $matches[1];
        }
        if (preg_match('/Audio:.*?(\d+)\s*channels?/i', $outputStr, $matches)) {
            $info['channels'] = (int) $matches[1];
        } elseif (preg_match('/stereo/i', $outputStr)) {
            $info['channels'] = 2;
        } elseif (preg_match('/mono/i', $outputStr)) {
            $info['channels'] = 1;
        }
        if (preg_match('/Audio:\s*(\w+)/', $outputStr, $matches)) {
            $info['codec'] = $matches[1];
        }
        if (preg_match('/Audio:.*?(\d+)\s*kb\/s/i', $outputStr, $matches)) {
            $info['bitrate'] = (int) $matches[1] * 1000;
        } elseif (preg_match('/bitrate:\s*(\d+)\s*kb\/s/i', $outputStr, $matches)) {
            $info['bitrate'] = (int) $matches[1] * 1000;
        }

        return !empty($info) ? $info : null;
    }

    /**
     * Liest Video-Metadaten via FFmpeg aus.
     *
     * @param float|null $timeout Sekunden bis zum Abbruch der Probe; null = {@see Shell::TIMEOUT_PROBE}. Bei Ueberschreitung null.
     * @return array{duration?: float, width?: int, height?: int, codec?: string, fps?: float}|null
     */
    public static function getVideoInfo(string $file, ?float $timeout = null): ?array {
        $outputStr = self::probe($file, $timeout);
        if ($outputStr === null) {
            return null;
        }

        $info = [];

        $duration = self::parseDuration($outputStr);
        if ($duration !== null) {
            $info['duration'] = $duration;
        }
        // Auflösung: \d{2,5}-Grenzen überspringen den Codec-FourCC-Hex (z.B. "0x31637661")
        // und treffen die echte Auflösung ("1920x1080").
        if (preg_match('/Video:.*?\b(\d{2,5})x(\d{2,5})\b/', $outputStr, $matches)) {
            $info['width'] = (int) $matches[1];
            $info['height'] = (int) $matches[2];
        }
        if (preg_match('/Stream.*Video:\s*(\w+)/', $outputStr, $matches)) {
            $info['codec'] = $matches[1];
        }
        if (preg_match('/(\d+(?:\.\d+)?)\s*fps/', $outputStr, $matches)) {
            $info['fps'] = (float) $matches[1];
        }

        return !empty($info) ? $info : null;
    }

    /**
     * Transkribiert eine Audiodatei mit OpenAI Whisper.
     *
     * Das Ausgabeformat ist wählbar, weil derselbe Lauf je nach Zweck etwas
     * anderes liefern muss: Fließtext zum Weiterverarbeiten, WebVTT/SRT als
     * Untertitelspur mit Zeitmarken. Whispers 'all' ist bewusst nicht
     * zugelassen – es schreibt mehrere Dateien, für die es keinen einzelnen
     * Rückgabewert gibt.
     *
     * @param string $modelDir Verzeichnis mit den Whisper-Modellen (deployment-spezifisch)
     * @param string $language Sprachcode oder 'auto' für automatische Erkennung
     * @param string $task 'transcribe' oder 'translate'
     * @param string $outputFormat Eines aus WHISPER_FORMATS ('txt', 'vtt', 'srt', 'tsv', 'json')
     * @param float|null $timeout Sekunden bis zum Abbruch; null = nach der Medienlaenge
     *                            ({@see mediaTimeout()} mit TRANSCRIBE_SECONDS_PER_MEDIA_SECOND und
     *                            TRANSCRIBE_TIMEOUT_BASE). Bei Ueberschreitung null mit Fehlerlog
     *                            "Zeitgrenze N s ueberschritten".
     * @return string|null Inhalt der Ausgabedatei oder null bei Fehler
     */
    public static function transcribeWhisper(
        string $input,
        string $outputDir,
        string $model = 'base',
        string $modelDir = '',
        string $language = 'auto',
        string $task = 'transcribe',
        string $device = 'cpu',
        string $outputFormat = 'txt',
        ?float $timeout = null
    ): ?string {
        $outputFormat = strtolower(trim($outputFormat));
        if (!in_array($outputFormat, self::WHISPER_FORMATS, true)) {
            return self::logErrorAndReturn(null, sprintf(
                'Unbekanntes Whisper-Ausgabeformat "%s"; erlaubt: %s.',
                $outputFormat,
                implode(', ', self::WHISPER_FORMATS)
            ));
        }

        $path = self::getExecutablePath('whisper');
        if ($path === null) {
            return self::logErrorAndReturn(null, 'Whisper ist nicht verfügbar (media_executables.json).');
        }

        $timeout ??= self::mediaTimeout(self::probeDuration($input), self::TRANSCRIBE_SECONDS_PER_MEDIA_SECOND, self::TRANSCRIBE_TIMEOUT_BASE);

        Folder::create($outputDir);

        // Eine Frist fuer beides: die Wandlung nach WAV und Whisper selbst.
        $started = microtime(true);
        $wav = self::whisperInput($input, $outputDir, $timeout);
        if ($wav === null) {
            return self::logErrorAndReturn(null, 'Whisper: Die Eingabe liess sich nicht nach WAV wandeln (FFmpeg).');
        }

        try {
            $remaining = $timeout - (microtime(true) - $started);
            if ($remaining <= 0.0) {
                return self::logErrorAndReturn(null, 'Whisper-Transkription: ' . Shell::timeoutMessage($timeout));
            }

            return self::runWhisper($path, $wav, $outputDir, $model, $modelDir, $language, $task, $device, $outputFormat, $remaining);
        } finally {
            File::delete($wav);
        }
    }

    /**
     * Whisper dekodiert seine Eingabe mit einem eigenen ffmpeg-Aufruf - ohne die
     * Protokollgrenze aus {@see FFMPEG_INPUT_FLAGS}. Eine praeparierte
     * Mediendatei (Playlist, Container mit Verweisen) koennte dieses ffmpeg zu
     * Netz- oder Fremdprotokollen bewegen. Deshalb wandelt erst das eigene,
     * begrenzte ffmpeg die Quelle in eine schlichte WAV (16 kHz mono, Whispers
     * Arbeitsformat), und nur sie geht an Whisper (Scan 13.10.2026, S4-07).
     *
     * @return string|null Pfad der WAV im Ausgabeverzeichnis, null bei Fehler
     */
    private static function whisperInput(string $input, string $outputDir, ?float $timeout = null): ?string {
        $wav = $outputDir . '/' . pathinfo($input, PATHINFO_FILENAME) . '.wav';
        if (File::exists($wav)) {
            $wav = $outputDir . '/' . pathinfo($input, PATHINFO_FILENAME) . '-' . bin2hex(random_bytes(4)) . '.wav';
        }

        $output = [];
        $returnCode = 0;
        if (!self::convert($input, $wav, ['-ar', '16000', '-ac', '1', '-c:a', 'pcm_s16le'], $output, $returnCode, true, $timeout)) {
            return null;
        }

        return $wav;
    }

    /**
     * Startet Whisper auf der vorbereiteten WAV und liest die Ausgabedatei.
     *
     * Ohne `--verbose False` schreibt Whisper jedes erkannte Segment nach stdout.
     * Der gesprochene Text gehoert in kein Protokoll: Die Fehlerzeile nennt nur
     * das Ende des Fehlerkanals, die Standardausgabe wird nicht protokolliert.
     */
    private static function runWhisper(string $path, string $input, string $outputDir, string $model, string $modelDir, string $language, string $task, string $device, string $outputFormat, float $timeout): ?string {
        $argv = [$path, $input, '--model', $model, '--verbose', 'False'];
        if ($modelDir !== '') {
            $argv[] = '--model_dir';
            $argv[] = $modelDir;
        }
        array_push($argv, '--device', $device, '--output_dir', $outputDir, '--output_format', $outputFormat, '--task', $task);
        if ($language !== 'auto') {
            $argv[] = '--language';
            $argv[] = $language;
        }

        $result = Shell::run($argv, $timeout);
        if ($result->timedOut) {
            return self::logErrorAndReturn(null, sprintf('Whisper-Transkription fehlgeschlagen (Code %d): %s', Shell::EXIT_TIMEOUT, Shell::timeoutMessage($timeout)));
        }
        if (!$result->isSuccessful()) {
            return self::logErrorAndReturn(null, sprintf('Whisper-Transkription fehlgeschlagen (Code %d): %s', (int) $result->exitCode, $result->errorTail()));
        }

        // Whisper benennt die Ausgabe nach der Eingabedatei.
        $basename = pathinfo($input, PATHINFO_FILENAME);
        $outputFile = $outputDir . '/' . $basename . '.' . $outputFormat;
        if (!File::exists($outputFile)) {
            $files = glob($outputDir . '/*.' . $outputFormat) ?: [];
            if (empty($files)) {
                return self::logErrorAndReturn(null, 'Whisper hat keine Ausgabedatei erstellt: ' . $result->errorTail());
            }
            $outputFile = $files[0];
        }

        return trim(File::read($outputFile));
    }

    /**
     * Synthetisiert Sprache mit Piper (Neural TTS).
     *
     * @param string $modelPath Vollständiger Pfad zur .onnx-Stimmdatei (deployment-spezifisch)
     * @param list<string> $output Referenz: Shell-Ausgabe (stdout+stderr).
     * @param float|null $timeout Sekunden bis zum Abbruch; null = nach der Textlaenge
     *                            (SPEECH_SECONDS_PER_CHARACTER). Bei Ueberschreitung false,
     *                            $output endet mit "Zeitgrenze N s ueberschritten".
     * @return bool true bei Erfolg (Ausgabedatei vorhanden)
     */
    public static function synthesizePiper(string $text, string $outputWav, string $modelPath, array &$output = [], int &$returnCode = 0, ?float $timeout = null): bool {
        $path = self::getExecutablePath('piper-tts');
        if ($path === null) {
            return self::logErrorAndReturn(false, 'Piper ist nicht verfügbar (media_executables.json).');
        }
        $timeout ??= Shell::scaledTimeout((float) mb_strlen($text), self::SPEECH_SECONDS_PER_CHARACTER);

        // Piper liest den Text von stdin (frueher per `echo | piper`, jetzt direkt als Standardeingabe).
        $argv = [$path, '--model', $modelPath, '--output_file', $outputWav];

        if (!Shell::execute($argv, $output, $returnCode, $timeout, $text . "\n")) {
            return self::logErrorAndReturn(false, 'Piper TTS fehlgeschlagen: ' . implode("\n", $output));
        }

        return File::exists($outputWav);
    }

    /**
     * Synthetisiert Sprache mit eSpeak-NG (Fallback-TTS).
     *
     * @param string $textPath Pfad zur Textdatei mit dem zu sprechenden Inhalt
     * @param list<string> $output Referenz: Shell-Ausgabe (stdout+stderr).
     * @param float|null $timeout Sekunden bis zum Abbruch; null = nach der Dateigroesse
     *                            (ein Byte zaehlt wie ein Zeichen, SPEECH_SECONDS_PER_CHARACTER).
     *                            Bei Ueberschreitung false, $output endet mit "Zeitgrenze N s ueberschritten".
     * @return bool true bei Erfolg (Ausgabedatei vorhanden)
     */
    public static function synthesizeEspeak(string $textPath, string $outputWav, string $voice = 'de', string $speed = '150', array &$output = [], int &$returnCode = 0, ?float $timeout = null): bool {
        $path = self::getExecutablePath('espeak-ng');
        if ($path === null) {
            return self::logErrorAndReturn(false, 'eSpeak-NG ist nicht verfügbar (media_executables.json).');
        }
        $timeout ??= Shell::scaledTimeout(File::exists($textPath) ? (float) File::size($textPath) : 0.0, self::SPEECH_SECONDS_PER_CHARACTER);

        $argv = [$path, '-v', $voice, '-s', $speed, '-w', $outputWav, '-f', $textPath];

        if (!Shell::execute($argv, $output, $returnCode, $timeout)) {
            return self::logErrorAndReturn(false, 'eSpeak-NG TTS fehlgeschlagen: ' . implode("\n", $output));
        }

        return File::exists($outputWav);
    }
}
