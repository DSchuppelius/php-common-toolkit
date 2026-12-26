<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : JsonHelperTryTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Helper;

use CommonToolkit\Helper\Data\JsonHelper;
use InvalidArgumentException;
use JsonException;
use Tests\Contracts\BaseTestCase;

/** JsonHelper::tryDecode() und tryEncode(): Fehlschlag als null, Ausnahmen mit Ursache. */
class JsonHelperTryTest extends BaseTestCase {
    public function test_decodes_like_decode(): void {
        $json = '{"a":{"b":[1,2.5,"x"]},"c":null}';

        $this->assertSame(JsonHelper::decode($json), JsonHelper::tryDecode($json));
        $this->assertSame(7, JsonHelper::tryDecode('7'));
        $this->assertInstanceOf(\stdClass::class, JsonHelper::tryDecode('{"a":1}', associative: false));
    }

    public function test_returns_null_for_text_that_is_not_json(): void {
        foreach (['', 'kein json', '{"a":', "\xB1\x31", 'null'] as $text) {
            $this->assertNull(JsonHelper::tryDecode($text));
        }
        $this->assertNull(JsonHelper::tryDecode('[[1]]', depth: 1));
    }

    public function test_the_reason_stays_available(): void {
        JsonHelper::tryDecode('{"a":');
        $this->assertSame(JSON_ERROR_SYNTAX, json_last_error());

        JsonHelper::tryDecode('null');
        $this->assertSame(JSON_ERROR_NONE, json_last_error());
    }

    public function test_try_encode_returns_null_for_values_that_cannot_be_encoded(): void {
        $this->assertSame('{"a":"ä"}', JsonHelper::tryEncode(['a' => 'ä'], JSON_UNESCAPED_UNICODE));

        foreach (["\xE4", INF, [[[1]]]] as $value) {
            $this->assertNull(JsonHelper::tryEncode($value, JSON_THROW_ON_ERROR, depth: 2));
            $this->assertNotSame(JSON_ERROR_NONE, json_last_error());
        }
    }

    public function test_exceptions_carry_their_cause(): void {
        foreach ([fn () => JsonHelper::decode('{'), fn () => JsonHelper::encode(INF)] as $call) {
            try {
                $call();
                $this->fail('Ausnahme erwartet');
            } catch (InvalidArgumentException $e) {
                $this->assertInstanceOf(JsonException::class, $e->getPrevious());
            }
        }
    }
}
