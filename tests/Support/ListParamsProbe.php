<?php
/*
 * Created on   : Thu Dec 03 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ListParamsProbe.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Support;

use CommonToolkit\Contracts\Abstracts\ConfiguredHelperAbstract;

/**
 * Oeffnet die geschuetzten Kommando-Bauer des ConfiguredHelperAbstract fuer
 * ConfiguredHelperListParamsTest.
 */
final class ListParamsProbe extends ConfiguredHelperAbstract {
    protected const CONFIG_FILE = __DIR__ . '/../test-configs/list_params_executables.json';

    /**
     * @param array<string, string|list<string>> $params
     */
    public static function command(string $name, array $params): ?string {
        return self::getConfiguredCommand($name, $params);
    }

    /**
     * @param array<string, string|list<string>> $params
     * @return list<string>|null
     */
    public static function argv(string $name, array $params): ?array {
        return self::getConfiguredArgv($name, $params);
    }
}
