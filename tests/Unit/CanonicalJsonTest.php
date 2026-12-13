<?php

namespace Tests\Unit;

use App\Support\CanonicalJson;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class CanonicalJsonTest extends TestCase
{
    public function test_sorts_object_keys_recursively(): void
    {
        $a = ['b' => 1, 'a' => ['d' => 2, 'c' => 3]];
        $b = ['a' => ['c' => 3, 'd' => 2], 'b' => 1];

        $this->assertSame('{"a":{"c":3,"d":2},"b":1}', CanonicalJson::encode($a));
        $this->assertSame(CanonicalJson::encode($a), CanonicalJson::encode($b));
    }

    public function test_preserves_array_order(): void
    {
        $value = ['z' => [3, 2, 1], 'a' => 1];
        $this->assertSame('{"a":1,"z":[3,2,1]}', CanonicalJson::encode($value));
    }

    public function test_hash_is_stable_for_reordered_keys(): void
    {
        $a = ['seq' => 6, 'session_id' => 'S-014', 'event' => ['type' => 'TRANSFER', 'amount' => 15000]];
        $b = ['event' => ['amount' => 15000, 'type' => 'TRANSFER'], 'session_id' => 'S-014', 'seq' => 6];

        $this->assertSame(CanonicalJson::sha256($a), CanonicalJson::sha256($b));
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', CanonicalJson::sha256($a));
    }

    public function test_preserves_unicode_and_slashes(): void
    {
        $value = ['memo' => 'বোনাস/bonus'];
        $this->assertSame('{"memo":"বোনাস/bonus"}', CanonicalJson::encode($value));
    }

    public function test_rejects_unencodable_value(): void
    {
        $this->expectException(InvalidArgumentException::class);
        CanonicalJson::encode(["bad" => "\xB1"]);
    }
}
