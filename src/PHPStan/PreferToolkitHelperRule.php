<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PreferToolkitHelperRule.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\{Rule, RuleErrorBuilder};

/**
 * PHPStan-Regel: PHP-Funktionen, für die das Toolkit einen Helfer hat.
 *
 * Die Helfer werfen statt still `false` zu liefern, protokollieren, achten auf
 * open_basedir und reservierte Gerätenamen und formatieren überall gleich. Die
 * Regel ist nicht Teil von `phpstan-rules.neon`; ein Projekt schaltet sie
 * selbst ein:
 *
 *     includes:
 *         - vendor/dschuppelius/php-common-toolkit/phpstan-helper-rules.neon
 *
 *     parameters:
 *         toolkitHelperIgnoredFunctions:      # Funktionen, die erlaubt bleiben
 *             - json_encode
 *         toolkitHelperAllowedClasses:        # Klassen, in denen alles erlaubt ist
 *             - Mein\Skript\OhneVendor
 *
 * Den Bestand nimmt die Baseline von PHPStan auf (`--generate-baseline`).
 * Nicht erkannt werden dynamische Aufrufe (`$f = 'is_file'; $f()`) und
 * `is_file(...)` als Rückruf.
 *
 * @implements Rule<FuncCall>
 */
final class PreferToolkitHelperRule implements Rule {
    public const IDENTIFIER = 'commonToolkit.preferHelper';

    /** Funktion => Helfer aus CommonToolkit\Helper. */
    private const HELPERS = [
        'is_file' => 'File::isFile()',
        'file_exists' => 'File::exists() oder Folder::exists()',
        'file_get_contents' => 'File::read(), File::tryRead() oder File::readPartial()',
        'file_put_contents' => 'File::write() oder File::append()',
        'file' => 'File::readLinesAsArray()',
        'filesize' => 'File::size() oder File::trySize()',
        'filemtime' => 'File::modifiedTime() oder File::tryModifiedTime()',
        'is_readable' => 'File::isReadable() oder Folder::isReadable()',
        'is_writable' => 'File::isWritable() oder Folder::isWritable()',
        'is_link' => 'File::isLink()',
        'unlink' => 'File::delete() oder File::tryDelete()',
        'copy' => 'File::copy()',
        'rename' => 'File::rename(), File::tryRename() oder File::move()',
        'touch' => 'File::touch()',
        'tempnam' => 'File::createTemp() oder File::withTemp()',
        'hash_file' => 'File::hash()',
        'md5_file' => 'File::hash()',
        'sha1_file' => 'File::hash()',
        'mime_content_type' => 'File::mimeType()',
        'is_dir' => 'Folder::isDirectory() oder Folder::exists()',
        'mkdir' => 'Folder::create() oder Folder::createTemp()',
        'rmdir' => 'Folder::delete() oder Folder::tryDelete()',
        'glob' => 'Folder::findByPattern()',
        'scandir' => 'Folder::get()',
        'sys_get_temp_dir' => 'Platform::getTempDirectory()',
        'number_format' => 'NumberHelper::toGermanFormat() oder NumberHelper::toUSFormat()',
        'json_encode' => 'JsonHelper::encode() oder JsonHelper::tryEncode()',
        'json_decode' => 'JsonHelper::decode(), JsonHelper::tryDecode() oder JsonFile::decode()',
        'simplexml_load_string' => 'XmlHelper::safeLoadString()',
    ];

    /** Funktionen, die erst ihr zweites Argument zu einem Fall für einen Helfer macht. */
    private const HELPERS_BY_CONSTANT = [
        'filter_var' => [
            'FILTER_VALIDATE_IP' => 'IPHelper::isValidIP(), IPHelper::isPublicIP() oder IPHelper::isGlobalIP()',
            'FILTER_VALIDATE_EMAIL' => 'EmailHelper::isEmail()',
            'FILTER_VALIDATE_URL' => 'WebLinkHelper::isUrl() oder WebLinkHelper::isHttpUrl()',
        ],
        'pathinfo' => [
            'PATHINFO_EXTENSION' => 'File::extension() oder File::isExtension()',
        ],
    ];

    /** @var array<string, true> */
    private array $ignoredFunctions = [];

    /** @var array<string, true> Erlaubte Klassen, klein geschrieben. */
    private array $allowedClasses = [];

    /**
     * @param list<string> $ignoredFunctions Funktionen, die erlaubt bleiben.
     * @param list<string> $allowedClasses Klassen, in denen alle Aufrufe erlaubt sind.
     */
    public function __construct(
        private readonly ReflectionProvider $reflectionProvider,
        array $ignoredFunctions = [],
        array $allowedClasses = [],
    ) {
        foreach ($ignoredFunctions as $function) {
            $this->ignoredFunctions[strtolower(ltrim($function, '\\'))] = true;
        }
        foreach ($allowedClasses as $class) {
            $this->allowedClasses[strtolower(ltrim($class, '\\'))] = true;
        }
    }

    public function getNodeType(): string {
        return FuncCall::class;
    }

    public function processNode(Node $node, Scope $scope): array {
        if (!$node->name instanceof Name || !$this->reflectionProvider->hasFunction($node->name, $scope)) {
            return [];
        }
        $function = strtolower($this->reflectionProvider->getFunction($node->name, $scope)->getName());
        $helper = isset($this->ignoredFunctions[$function]) ? null : $this->helperFor($function, $node, $scope);
        if ($helper === null || $this->isAllowed($scope) || $this->readsStream($node, $scope)) {
            return [];
        }

        return [
            RuleErrorBuilder::message(sprintf('%s() hat einen Helfer im common-toolkit: %s verwenden.', $function, $helper))
                ->identifier(self::IDENTIFIER)
                ->build(),
        ];
    }

    private function helperFor(string $function, FuncCall $call, Scope $scope): ?string {
        if (isset(self::HELPERS[$function])) {
            return self::HELPERS[$function];
        }

        $constant = $call->getArgs()[1]->value ?? null;
        if (!$constant instanceof Node\Expr\ConstFetch) {
            return null;
        }

        return self::HELPERS_BY_CONSTANT[$function][$constant->name->getLast()] ?? null;
    }

    /** php://stdin, php://input und Ähnliches sind keine Dateien; die Helfer lehnen sie ab. */
    private function readsStream(FuncCall $call, Scope $scope): bool {
        $first = $call->getArgs()[0]->value ?? null;
        if ($first === null) {
            return false;
        }
        $values = $scope->getType($first)->getConstantStrings();

        return $values !== [] && array_filter($values, static fn ($value): bool => !str_starts_with($value->getValue(), 'php://')) === [];
    }

    private function isAllowed(Scope $scope): bool {
        $class = $scope->getClassReflection();

        return $class !== null && isset($this->allowedClasses[strtolower($class->getName())]);
    }
}
