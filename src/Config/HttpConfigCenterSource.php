<?php

declare(strict_types=1);

namespace Pboot\Config;

use RuntimeException;

/**
 * 基于 HTTP 的配置源基类（零外部依赖 ✓ —— 用 PHP 自带的 curl ✓）。
 *
 * <p>三个远端配置源共用这套 HTTP 调用与 base64 解码 ✓：</p>
 * <ul>
 *   <li>{@see NacosConfigCenterSource} ✓</li>
 *   <li>{@see ConsulConfigCenterSource} ✓</li>
 *   <li>{@see EtcdConfigCenterSource} ✓</li>
 * </ul>
 */
abstract class HttpConfigCenterSource implements ConfigCenterSource
{
    /** 默认超时（秒 ✓）。 */
    protected const DEFAULT_TIMEOUT = 5;

    protected string $base;

    /**
     * @param string $base 服务端地址 ✓
     */
    public function __construct(string $base)
    {
        $this->base = rtrim($base, '/');
    }

    /**
     * 发 GET 请求 ✓。
     *
     * @param string               $url    完整 URL ✓
     * @param array<string,string> $query  查询参数 ✓
     * @param array<string,string> $header 请求头 ✓
     *
     * @throws RuntimeException 请求失败时抛出 ✓
     *
     * @return ?string 响应体 ✓；404 返回 null ✓（没有配置 ≠ 出错 ✓）
     */
    protected function get(string $url, array $query = [], array $header = []): ?string
    {
        if ($query !== []) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
        }
        return $this->request('GET', $url, null, $header);
    }

    /**
     * 发 POST 请求（JSON 体 ✓）。
     *
     * @param string               $url    完整 URL ✓
     * @param array<string, mixed> $payload 请求体 ✓
     * @param array<string,string> $header 请求头 ✓
     *
     * @throws RuntimeException 请求失败时抛出 ✓
     *
     * @return string 响应体 ✓
     */
    protected function postJson(string $url, array $payload, array $header = []): string
    {
        $header['Content-Type'] = 'application/json';
        return $this->request('POST', $url, (string) json_encode($payload), $header) ?? '';
    }

    /**
     * 执行 HTTP 请求 ✓。
     *
     * @param string                    $method 方法 ✓
     * @param string                    $url    URL ✓
     * @param ?string                   $body   请求体 ✓
     * @param array<string,string>      $header 请求头 ✓
     *
     * @throws RuntimeException 请求失败时抛出 ✓
     *
     * @return ?string 响应体 ✓
     */
    private function request(string $method, string $url, ?string $body, array $header): ?string
    {
        $handle = curl_init($url);
        if ($handle === false) {
            throw new RuntimeException('curl 初始化失败');
        }
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => self::DEFAULT_TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => self::DEFAULT_TIMEOUT,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $this->formatHeaders($header),
        ];
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($handle, $options);
        $response = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_error($handle);
        curl_close($handle);

        if ($response === false) {
            throw new RuntimeException('请求失败：' . $error);
        }
        if ($status === 404) {
            return null;
        }
        if ($status >= 400) {
            throw new RuntimeException(sprintf('配置接口返回 %d：%s', $status, substr((string) $response, 0, 256)));
        }
        return (string) $response;
    }

    /**
     * 请求头格式化 ✓。
     *
     * @param array<string,string> $header 请求头 ✓
     *
     * @return list<string> 格式化后的头 ✓
     */
    private function formatHeaders(array $header): array
    {
        $lines = [];
        foreach ($header as $key => $value) {
            $lines[] = $key . ': ' . $value;
        }
        return $lines;
    }

    /**
     * base64 解码 ✓（Consul / etcd 的值是 base64 ✓）。
     *
     * @param string $encoded base64 文本 ✓
     *
     * @return string 解码结果 ✓
     */
    protected static function decodeBase64(string $encoded): string
    {
        $decoded = base64_decode($encoded, true);
        return $decoded === false ? '' : $decoded;
    }

    /**
     * base64 编码 ✓。
     *
     * @param string $raw 原文 ✓
     *
     * @return string base64 文本 ✓
     */
    protected static function encodeBase64(string $raw): string
    {
        return base64_encode($raw);
    }
}
