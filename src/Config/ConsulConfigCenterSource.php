<?php

declare(strict_types=1);

namespace Pboot\Config;

/**
 * Consul KV 配置源 —— 行为规范 X18 ✓。
 *
 * <p>走 Consul 的 <b>KV API</b> ✓ —— {@code GET /v1/kv/{前缀}?recurse} ✓。</p>
 *
 * <p>键的构成 ✓：{@code {前缀}/{路径}} ✓ —— 前缀下的<b>所有</b> KV 都是配置项 ✓。</p>
 */
final class ConsulConfigCenterSource extends HttpConfigCenterSource
{
    public function __construct(
        string $base,
        private readonly string $token = '',
        private readonly string $prefix = 'config',
    ) {
        parent::__construct($base);
    }

    public function fetch(): array
    {
        $header = $this->token !== '' ? ['X-Consul-Token' => $this->token] : [];
        $body = $this->get(
            '/v1/kv/' . ltrim($this->prefix, '/'),
            ['recurse' => 'true'],
            $header
        );
        if ($body === null || trim($body) === '') {
            // 前缀下还没有配置 ✓ —— 返回空表 ✓ 而不是报错 ✓
            return [];
        }
        $items = json_decode($body, true);
        if (!is_array($items)) {
            return [];
        }
        $result = [];
        foreach ($items as $item) {
            if (!is_array($item) || ($item['Key'] ?? '') === '') {
                continue;
            }
            $result[(string) $item['Key']] = self::decodeBase64((string) ($item['Value'] ?? ''));
        }
        return $result;
    }

    public function name(): string
    {
        return 'consul';
    }
}
