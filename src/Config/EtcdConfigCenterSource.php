<?php

declare(strict_types=1);

namespace Pboot\Config;

/**
 * etcd 配置源 —— 行为规范 X18 ✓。
 *
 * <p>走 etcd v3 的 <b>HTTP JSON 网关</b> ✓ —— {@code POST /v3/kv/range} ✓。</p>
 *
 * <p>键的构成 ✓：{@code {前缀}/{路径}} ✓ —— 前缀下的<b>所有</b> KV 都是配置项 ✓。</p>
 */
final class EtcdConfigCenterSource extends HttpConfigCenterSource
{
    public function __construct(string $base, private readonly string $prefix = '/gboot/config')
    {
        parent::__construct($base);
    }

    public function fetch(): array
    {
        $trimmed = ltrim($this->prefix, '/');
        $body = $this->postJson('/v3/kv/range', [
            'key' => self::encodeBase64($trimmed),
            // etcd 的"前缀"是 range_end = 前缀 + \0；不这么写就只取到一个键
            'range_end' => self::encodeBase64($trimmed . "\0"),
        ]);
        if (trim($body) === '') {
            return [];
        }
        $payload = json_decode($body, true);
        if (!is_array($payload) || !isset($payload['kvs']) || !is_array($payload['kvs'])) {
            return [];
        }
        $result = [];
        foreach ($payload['kvs'] as $item) {
            if (!is_array($item) || ($item['key'] ?? '') === '') {
                continue;
            }
            $key = self::decodeBase64((string) $item['key']);
            $value = self::decodeBase64((string) ($item['value'] ?? ''));
            if ($key !== '') {
                $result[$key] = $value;
            }
        }
        return $result;
    }

    public function name(): string
    {
        return 'etcd';
    }
}
