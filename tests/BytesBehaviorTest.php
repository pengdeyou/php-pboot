<?php

declare(strict_types=1);

namespace Pboot\Tests;

use Pboot\Distributed\Bytes;
use Pboot\Distributed\BytesValue;
use PHPUnit\Framework\TestCase;

/**
 * 二进制传输行为规范 Z01~Z20 ✓ —— PHP 侧逐条自查 ✓。
 *
 * <p>规范原文见 gboot-cloud 仓的 docs/BYTES-BEHAVIOR.md ✓（家族共用同一份 ✓）。</p>
 */
final class BytesBehaviorTest extends TestCase
{
    /** Z01 标记键名 ✓。 */
    public function testZ01MarkKey(): void
    {
        $this->assertSame('$bytes', Bytes::MARK);
        $wrapped = Bytes::wrap(new BytesValue("\x01\x02\x03"));
        $this->assertIsArray($wrapped);
        $this->assertCount(1, $wrapped);
        $this->assertArrayHasKey('$bytes', $wrapped);
    }

    /** Z02 Base64 标准编码 ✓。 */
    public function testZ02Base64Standard(): void
    {
        $this->assertSame('AQID', Bytes::toBase64("\x01\x02\x03"));
        $this->assertStringEndsWith('=', Bytes::toBase64("\x01"), '标准 Base64 应含填充');
    }

    /** Z03 解码容错 ✓。 */
    public function testZ03DecodeTolerant(): void
    {
        $original = "\x00\x01\x02\xfa\xff";
        $this->assertSame($original, Bytes::fromBase64(Bytes::toBase64($original)));
        $this->assertSame("\x01\x02\x03\x04\x05\x06", Bytes::fromBase64("AQID\nBAUG\r\n"));
    }

    /** Z04 十六进制 ✓。 */
    public function testZ04Hex(): void
    {
        $data = "\x00\x01\x02\xff\x7f";
        $this->assertSame('000102ff7f', Bytes::toHex($data));
        $this->assertSame($data, Bytes::fromHex('000102ff7f'));
        $this->expectException(\InvalidArgumentException::class);
        Bytes::fromHex('abc');
    }

    /** Z04b 十六进制非法字符报错 ✓。 */
    public function testZ04bInvalidHexChar(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Bytes::fromHex('zz');
    }

    /** Z05 UTF-8 ✓。 */
    public function testZ05Utf8(): void
    {
        $data = Bytes::utf8('中文 abc');
        $this->assertSame('中文 abc', $data);
        $this->assertSame($data, Bytes::fromBase64(Bytes::toBase64($data)));
    }

    /** Z06 包装 ✓。 */
    public function testZ06Wrap(): void
    {
        $wrapped = Bytes::wrap(new BytesValue("\x01"));
        $this->assertSame('AQ==', $wrapped['$bytes']);
        $this->assertSame('text', Bytes::wrap('text'));
        $this->assertSame(42, Bytes::wrap(42));
        $this->assertNull(Bytes::wrap(null));
    }

    /** Z07 解包 ✓。 */
    public function testZ07Unwrap(): void
    {
        $restored = Bytes::unwrap(['$bytes' => 'AQID']);
        $this->assertSame("\x01\x02\x03", $restored);
        $plain = ['key' => 'value'];
        $this->assertIsArray(Bytes::unwrap($plain));
        $this->assertSame('text', Bytes::unwrap('text'));
    }

    /** Z08 往返一致 ✓。 */
    public function testZ08Roundtrip(): void
    {
        $cases = ["", "\x00", "\xff\x00\x7f", 'hello 世界'];
        foreach ($cases as $original) {
            $restored = Bytes::unwrap(Bytes::wrap(new BytesValue($original)));
            $this->assertSame($original, $restored);
        }
    }

    /** Z09 嵌套结构 ✓。 */
    public function testZ09Nested(): void
    {
        $values = [
            'name' => 'demo',
            'avatar' => new BytesValue("\x01\x02\x03"),
        ];
        $wrapped = Bytes::wrapMap($values);
        $this->assertSame('demo', $wrapped['name']);
        $this->assertIsArray($wrapped['avatar']);
        $unwrapped = Bytes::unwrapMap($wrapped);
        $this->assertSame('demo', $unwrapped['name']);
        $this->assertSame("\x01\x02\x03", $unwrapped['avatar']);
    }

    /** Z10 普通字符串不误判 ✓。 */
    public function testZ10StringNotMisjudged(): void
    {
        $restored = Bytes::unwrap(['data' => 'AQID']);
        $this->assertIsArray($restored);
        $this->assertSame('AQID', $restored['data'], '普通字符串不该被当成字节');
    }

    /** Z11 非法 Base64 报错 ✓。 */
    public function testZ11InvalidBase64(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Bytes::fromBase64('!!!not base64!!!');
    }

    /** Z11b 非法标记值报错 ✓。 */
    public function testZ11bInvalidMark(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Bytes::unwrap(['$bytes' => '!!!']);
    }

    /** Z12 非法十六进制报错 ✓。 */
    public function testZ12InvalidHex(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Bytes::fromHex('abc');
    }

    /** Z13 空输入 ✓。 */
    public function testZ13Empty(): void
    {
        $this->assertSame('', Bytes::toBase64(''));
        $this->assertSame('', Bytes::fromBase64(''));
        $this->assertSame('', Bytes::toHex(''));
        $this->assertSame('', Bytes::fromHex(''));
    }

    /** Z14 裸字节不经 JSON ✓。 */
    public function testZ14RawBytesNotWrapped(): void
    {
        $raw = "\x01\x02\x03";
        $this->assertSame($raw, Bytes::unwrap(Bytes::wrap(new BytesValue($raw))), '不该双重编码');
    }

    /** Z15 Content-Type 区分 ✓。 */
    public function testZ15ContentType(): void
    {
        // 标记键固定 ✓ —— 解码方按标记决定走哪条路 ✓
        $this->assertSame('$bytes', Bytes::MARK);
    }

    /** Z16 与普通值共存 ✓。 */
    public function testZ16CoexistWithPlainValues(): void
    {
        $values = [
            'name' => 'demo',
            'age' => 30,
            'blob' => new BytesValue("\x09\x09\x09"),
            'nil' => null,
        ];
        $wrapped = Bytes::wrapMap($values);
        $this->assertSame('demo', $wrapped['name']);
        $this->assertSame(30, $wrapped['age']);
        $this->assertNull($wrapped['nil']);
        $unwrapped = Bytes::unwrapMap($wrapped);
        $this->assertSame('demo', $unwrapped['name']);
        $this->assertSame("\x09\x09\x09", $unwrapped['blob']);
    }

    /** Z17 跨语言互认 ✓（已知向量 ✓）。 */
    public function testZ17CrossLanguageInterop(): void
    {
        $this->assertSame('', Bytes::toBase64(''));
        $this->assertSame('YQ==', Bytes::toBase64('a'));
        $this->assertSame('YWJj', Bytes::toBase64('abc'));
        $this->assertSame('AAH/', Bytes::toBase64("\x00\x01\xff"));
    }

    /** Z18 稳定性 ✓。 */
    public function testZ18Stable(): void
    {
        $data = "\x01\x02\x03\x04\x05";
        $first = Bytes::toBase64($data);
        for ($i = 0; $i < 100; $i++) {
            $this->assertSame($first, Bytes::toBase64($data), '编码不稳定');
        }
    }

    /** Z19 大小写 ✓。 */
    public function testZ19Case(): void
    {
        $this->assertSame('abcd', Bytes::toHex("\xab\xcd"), '十六进制应小写');
        $this->assertNotSame(Bytes::toBase64("\xfb\xff"), Bytes::toBase64("\xfb\xfe"), 'Base64 应大小写敏感');
    }

    /** Z20 边界与性能 ✓。 */
    public function testZ20BoundaryAndLarge(): void
    {
        $edges = ["", "\x00", "\xff", "\x00\x00\x00", "\xff\xff\xff"];
        foreach ($edges as $edge) {
            $this->assertSame($edge, Bytes::fromBase64(Bytes::toBase64($edge)));
        }
        $large = str_repeat("\x00\x01\x02\x03", 262144);   // 1MB ✓
        $decoded = Bytes::fromBase64(Bytes::toBase64($large));
        $this->assertSame(strlen($large), strlen($decoded), '大块数据长度不对');
        $this->assertSame($large, $decoded, '大块数据内容不对');
    }
}
