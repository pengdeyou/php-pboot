<?php

declare(strict_types=1);

namespace Hboot\Log;

/**
 * 结构化日志。
 *
 * <p>零依赖，按行输出 JSON（便于 ELK / Loki / 云日志采集），
 * 也支持自定义格式化器输出纯文本。</p>
 *
 * <pre>{@code
 * $logger = new Logger(level: 'info', stream: 'php://stderr');
 * $logger->info('用户登录', ['user_id' => 42]);
 * // {"time":"2026-01-01T00:00:00+08:00","level":"info","message":"用户登录","context":{"user_id":42}}
 * }</pre>
 */
final class Logger
{
    public const DEBUG = 'debug';
    public const INFO = 'info';
    public const WARNING = 'warning';
    public const ERROR = 'error';

    /** @var array<string, int> 级别优先级 */
    private const LEVELS = [
        self::DEBUG => 0,
        self::INFO => 1,
        self::WARNING => 2,
        self::ERROR => 3,
    ];

    /** @var resource */
    private $stream;

    /**
     * @param string $level 最低输出级别
     * @param mixed $stream 输出流（默认 php://stderr）
     * @param array<string, mixed> $context 全局上下文（每条日志都带）
     */
    public function __construct(
        private string $level = self::INFO,
        $stream = null,
        private array $context = [],
    ) {
        $this->stream = is_resource($stream) ? $stream : fopen((string) ($stream ?? 'php://stderr'), 'a');
        if ($this->stream === false) {
            throw new \RuntimeException('日志输出流不可用');
        }
    }

    /** 调试日志。 */
    public function debug(string $message, array $context = []): void
    {
        $this->log(self::DEBUG, $message, $context);
    }

    /** 信息日志。 */
    public function info(string $message, array $context = []): void
    {
        $this->log(self::INFO, $message, $context);
    }

    /** 警告日志。 */
    public function warning(string $message, array $context = []): void
    {
        $this->log(self::WARNING, $message, $context);
    }

    /** 错误日志。 */
    public function error(string $message, array $context = []): void
    {
        $this->log(self::ERROR, $message, $context);
    }

    /**
     * 写一条日志。
     *
     * @param string $level 级别
     * @param string $message 消息
     * @param array<string, mixed> $context 上下文
     */
    public function log(string $level, string $message, array $context = []): void
    {
        $level = strtolower($level);
        if ((self::LEVELS[$level] ?? 1) < (self::LEVELS[$this->level] ?? 1)) {
            return;
        }

        $record = [
            'time' => date('c'),
            'level' => $level,
            'message' => $message,
        ] + $this->context + $context;

        $line = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($line === false) {
            $line = json_encode([
                'time' => date('c'),
                'level' => $level,
                'message' => $message,
            ], JSON_UNESCAPED_UNICODE);
        }

        fwrite($this->stream, $line . "\n");
    }

    /** 设置全局上下文。 */
    public function withContext(array $context): self
    {
        $this->context = $context + $this->context;
        return $this;
    }

    /** 最低输出级别。 */
    public function level(): string
    {
        return $this->level;
    }
}
