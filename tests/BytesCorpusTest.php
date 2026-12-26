<?php

declare(strict_types=1);

namespace Pboot\Tests;

use Pboot\Distributed\Bytes;
use Pboot\Distributed\BytesValue;
use PHPUnit\Framework\TestCase;

/**
 * 二进制传输语料对照 ✓ —— 五语言共用同一份 ✓。
 *
 * <p>语料本体：{@code tests/fixtures/bytes_corpus.json} ✓（基准在 gboot-cloud 仓 ✓）
 * 语义基准：家族规范 {@code BYTES-BEHAVIOR.md}（Z01~Z20 ✓）。</p>
 *
 * <p>同一字节序列在五语言里必须编码出**逐字符相同**的结果 ✓。</p>
 */
final class BytesCorpusTest extends TestCase
{
    /**
     * 读语料 ✓。
     *
     * @return array<string, mixed> 语料 ✓
     */
    private function corpus(): array
    {
        $raw = file_get_contents(__DIR__ . '/fixtures/bytes_corpus.json');
        $this->assertNotFalse($raw, '语料文件缺失');
        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($data);
        return $data;
    }

    /**
     * 按语料取字节 ✓。
     *
     * @param array<string, mixed> $item 用例 ✓
     *
     * @return string 字节 ✓
     */
    private function corpusBytes(array $item): string
    {
        if (isset($item['bytes_hex_repeat'])) {
            $unit = (string) hex2bin((string) $item['bytes_hex_repeat']);
            $repeat = (int) $item['repeat'];
            return str_repeat($unit, $repeat);
        }
        $hex = (string) ($item['bytes_hex'] ?? '');
        return $hex === '' ? '' : (string) hex2bin($hex);
    }

    /** 逐条核对编码语料 ✓。 */
    public function testCorpusEncode(): void
    {
        $cases = $this->corpus()['encode_cases'];
        $this->assertNotEmpty($cases, '编码语料为空');
        foreach ($cases as $item) {
            $data = $this->corpusBytes($item);
            $this->assertSame(
                (string) $item['expect_base64'],
                Bytes::toBase64($data),
                $item['id'] . ' Base64 不对'
            );
            $this->assertSame(
                (string) $item['expect_hex'],
                Bytes::toHex($data),
                $item['id'] . ' 十六进制不对'
            );

            // Z01 标记形态 ✓
            if (isset($item['expect_mark_keys'])) {
                $wrapped = Bytes::wrap(new BytesValue($data));
                $this->assertIsArray($wrapped);
                $this->assertCount(count($item['expect_mark_keys']), $wrapped, $item['id'] . ' 标记对象键数不对');
                foreach ($item['expect_mark_keys'] as $key) {
                    $this->assertArrayHasKey((string) $key, $wrapped, $item['id'] . ' 应含 ' . $key . ' 键');
                }
            }
            // Z03 解码容忍空白 ✓
            if (isset($item['expect_base64_with_whitespace'])) {
                $this->assertSame(
                    $data,
                    Bytes::fromBase64((string) $item['expect_base64_with_whitespace']),
                    $item['id'] . ' 带空白解码结果不对'
                );
            }
            // Z06 包装载荷 ✓
            if (isset($item['expect_wrapped_payload'])) {
                $wrapped = Bytes::wrap(new BytesValue($data));
                $this->assertSame(
                    (string) $item['expect_wrapped_payload'],
                    $wrapped['$bytes'],
                    $item['id'] . ' 包装载荷不对'
                );
            }
        }
    }

    /** 逐条核对往返语料 ✓。 */
    public function testCorpusRoundtrip(): void
    {
        $cases = $this->corpus()['roundtrip_cases'];
        $this->assertNotEmpty($cases, '往返语料为空');
        foreach ($cases as $item) {
            $data = $this->corpusBytes($item);
            $restored = Bytes::unwrap(Bytes::wrap(new BytesValue($data)));
            $this->assertSame($data, $restored, $item['id'] . ' 往返不一致');
        }
    }

    /** 逐条核对错误语料 ✓。 */
    public function testCorpusError(): void
    {
        $cases = $this->corpus()['error_cases'];
        $this->assertNotEmpty($cases, '错误语料为空');
        foreach ($cases as $item) {
            $kind = (string) $item['kind'];
            $input = (string) $item['input'];
            $expectError = (bool) ($item['expect_error'] ?? false);
            if (!$expectError) {
                continue;
            }
            $failed = false;
            try {
                match ($kind) {
                    'base64' => Bytes::fromBase64($input),
                    'hex' => Bytes::fromHex($input),
                    'mark' => Bytes::unwrap(['$bytes' => $input]),
                    default => $this->fail($item['id'] . ' 未知类型：' . $kind),
                };
            } catch (\InvalidArgumentException) {
                $failed = true;
            }
            $this->assertTrue($failed, $item['id'] . ' 应报错');
        }
    }

    /** 逐条核对普通值语料 ✓。 */
    public function testCorpusPlainValue(): void
    {
        $cases = $this->corpus()['plain_value_cases'];
        $this->assertNotEmpty($cases, '普通值语料为空');
        foreach ($cases as $item) {
            $decoded = json_decode((string) $item['input'], true, 512, JSON_THROW_ON_ERROR);
            $restored = Bytes::unwrap($decoded);
            if ((bool) ($item['expect_unchanged'] ?? false)) {
                $this->assertNotInstanceOf(BytesValue::class, $restored, $item['id'] . ' 普通值不该被还原成字节');
                $this->assertEquals(
                    json_encode($decoded),
                    json_encode($restored),
                    $item['id'] . ' 普通值应原样'
                );
                continue;
            }
            $this->assertIsArray($restored, $item['id'] . ' 应还原成对象');
            $this->assertSame('demo', $restored['name'] ?? null, $item['id'] . ' 普通字段不该被改');
            $this->assertSame('AQID', $restored['blob']['$bytes'] ?? null, $item['id'] . ' 字节载荷不对');
        }
    }
}
