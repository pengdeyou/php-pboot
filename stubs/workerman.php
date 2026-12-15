<?php

/**
 * Workerman 最小桩定义（仅供静态分析与 IDE 提示使用，不参与运行时）。
 *
 * <p>Workerman 是可选依赖，不装时静态分析会报「类不存在」，
 * 这里给出最小签名让分析器与 IDE 认识它。</p>
 */

declare(strict_types=1);

namespace Workerman\Protocols\Http;

class Response
{
    public function __construct(
        int $status = 200,
        array $headers = [],
        string $body = '',
    ) {
    }
}

namespace Workerman;

class Worker
{
    public string $listen = '';
    public int $count = 1;

    /** @var callable|null */
    public $onMessage = null;

    /** @var callable|null */
    public $onWorkerStop = null;

    public function __construct(string $listen = '')
    {
        $this->listen = $listen;
    }

    public static function runAll(): void
    {
    }
}
