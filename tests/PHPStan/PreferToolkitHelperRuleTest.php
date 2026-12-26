<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PreferToolkitHelperRuleTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\PHPStan;

use CommonToolkit\Helper\Data\{EmailHelper, IPHelper, JsonHelper, NumberHelper, WebLinkHelper, XmlHelper};
use CommonToolkit\Helper\FileSystem\{File, Folder};
use CommonToolkit\Helper\FileSystem\FileTypes\JsonFile;
use CommonToolkit\Helper\Platform;
use CommonToolkit\PHPStan\PreferToolkitHelperRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use ReflectionClass;

/**
 * @extends RuleTestCase<PreferToolkitHelperRule>
 */
class PreferToolkitHelperRuleTest extends RuleTestCase {
    protected function getRule(): Rule {
        return new PreferToolkitHelperRule(self::createReflectionProvider(), ['json_encode'], ['\\Tests\\PHPStan\\data\\OhneVendor']);
    }

    /** @return list<string> */
    public static function getAdditionalConfigFiles(): array {
        return [dirname(__DIR__, 2) . '/phpstan-helper-rules.neon'];
    }

    public function test_meldet_rohe_aufrufe_mit_dem_passenden_helfer(): void {
        $this->analyse([__DIR__ . '/data/helper-calls.php'], [
            [self::message('is_file', 'File::isFile()'), 11],
            [self::message('file_get_contents', 'File::read(), File::tryRead() oder File::readPartial()'), 12],
            [self::message('number_format', 'NumberHelper::toGermanFormat() oder NumberHelper::toUSFormat()'), 13],
            [self::message('json_decode', 'JsonHelper::decode(), JsonHelper::tryDecode() oder JsonFile::decode()'), 14],
            [self::message('filter_var', 'IPHelper::isValidIP(), IPHelper::isPublicIP() oder IPHelper::isGlobalIP()'), 15],
            [self::message('filter_var', 'EmailHelper::isEmail()'), 16],
            [self::message('pathinfo', 'File::extension() oder File::isExtension()'), 17],
        ]);
    }

    public function test_jeder_genannte_helfer_existiert(): void {
        $classes = [];
        foreach ([EmailHelper::class, File::class, Folder::class, IPHelper::class, JsonFile::class, JsonHelper::class, NumberHelper::class, Platform::class, WebLinkHelper::class, XmlHelper::class] as $class) {
            $classes[(new ReflectionClass($class))->getShortName()] = $class;
        }

        $constants = (new ReflectionClass(PreferToolkitHelperRule::class))->getConstants();
        $texts = [...array_values($constants['HELPERS']), ...array_merge(...array_map(array_values(...), array_values($constants['HELPERS_BY_CONSTANT'])))];
        $missing = [];
        foreach ($texts as $text) {
            preg_match_all('/(\w+)::(\w+)\(\)/', $text, $names, PREG_SET_ORDER);
            $this->assertNotEmpty($names, $text);
            foreach ($names as [$name, $class, $method]) {
                if (!isset($classes[$class]) || !method_exists($classes[$class], $method)) {
                    $missing[] = $name;
                }
            }
        }

        $this->assertSame([], $missing);
    }

    public function test_mitgelieferte_konfiguration_schaltet_nur_diese_regel_ein(): void {
        $container = self::getContainer();

        $this->assertSame([], $container->getParameter('toolkitHelperIgnoredFunctions'));
        $this->assertSame([], $container->getParameter('toolkitHelperAllowedClasses'));
        $rules = array_filter(
            $container->getServicesByTag('phpstan.rules.rule'),
            static fn (object $rule): bool => str_starts_with($rule::class, 'CommonToolkit\\'),
        );
        $this->assertSame([PreferToolkitHelperRule::class], array_map(get_class(...), array_values($rules)));
    }

    private static function message(string $function, string $helper): string {
        return "{$function}() hat einen Helfer im common-toolkit: {$helper} verwenden.";
    }
}
