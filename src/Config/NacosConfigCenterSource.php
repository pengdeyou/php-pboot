<?php

declare(strict_types=1);

namespace Pboot\Config;

/**
 * Nacos 配置源 —— 行为规范 X18 ✓。
 *
 * <p>走 Nacos OpenAPI ✓ —— {@code GET /nacos/v1/cs/configs} ✓。</p>
 *
 * <p>键的构成 ✓：dataId ✓ —— 按 group 列出配置项再逐个取内容 ✓。</p>
 */
final class NacosConfigCenterSource extends HttpConfigCenterSource
{
    public function __construct(
        string $base,
        private readonly string $namespace = '',
        private readonly string $group = 'DEFAULT_GROUP',
    ) {
        parent::__construct($base);
    }

    public function fetch(): array
    {
        $result = [];
        foreach ($this->list() as $dataId) {
            $value = $this->getOne($dataId);
            if ($value === null) {
                // 单项取不到不该让整份配置失败 ✓ —— 跳过这一项 ✓
                continue;
            }
            $result[$dataId] = $value;
        }
        return $result;
    }

    public function name(): string
    {
        return 'nacos';
    }

    /**
     * 列出该 group 下的全部配置项 ✓。
     *
     * @return list<string> 配置项列表 ✓
     */
    private function list(): array
    {
        $body = $this->get('/nacos/v1/cs/configs', [
            'search' => 'blur',
            'dataId' => '',
            'group' => $this->group,
            'pageNo' => '1',
            'pageSize' => '500',
            'tenant' => $this->namespace,
        ]);
        if ($body === null || trim($body) === '') {
            return [];
        }
        $payload = json_decode($body, true);
        if (!is_array($payload) || !isset($payload['pageItems']) || !is_array($payload['pageItems'])) {
            return [];
        }
        $items = [];
        foreach ($payload['pageItems'] as $item) {
            if (is_array($item) && ($item['dataId'] ?? '') !== '') {
                $items[] = (string) $item['dataId'];
            }
        }
        return $items;
    }

    /**
     * 取单个配置项的内容 ✓。
     *
     * @param string $dataId 配置项名 ✓
     *
     * @return ?string 内容 ✓；取不到返回 null ✓
     */
    private function getOne(string $dataId): ?string
    {
        return $this->get('/nacos/v1/cs/configs', [
            'dataId' => $dataId,
            'group' => $this->group,
            'tenant' => $this->namespace,
        ]);
    }
}
