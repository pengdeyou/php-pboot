<?php

declare(strict_types=1);

namespace Pboot\Distributed;

/**
 * TCC 事务协调器 —— 行为规范 D07~D12 ✓。
 *
 * <p>三阶段 ✓（Try / Confirm / Cancel ✓）：</p>
 * <ul>
 *   <li>D08：全部 **Try** → 任一失败就 **Cancel 已 Try 过的** ✓ 全部成功才 **Confirm** ✓</li>
 *   <li>D09：Cancel **逆序** ✓（后 Try 的先 Cancel ✓）</li>
 *   <li>D10：Try 失败的参与者**不被 Cancel** ✓ Cancel 失败**不中断其他** ✓</li>
 *   <li>D11：同 txID 重复执行 → 返回**已提交** ✓ 不重复执行 ✓</li>
 *   <li>D12：每个阶段**记日志** ✓</li>
 * </ul>
 */
final class Tcc
{
    public const COMMITTED = 'committed';
    public const ROLLED_BACK = 'rolled-back';

    /** @var array<int, array{name: string, try: ?callable, confirm: ?callable, cancel: ?callable}> */
    private array $participants = [];

    private ?MemoryTxLog $log = null;

    private bool $idempotent = false;

    /** 失败时的错误 ✓（D20 ✓ —— 状态返回失败态 ✓ 错误留给调用方查 ✓）。 */
    private ?\RuntimeException $lastError = null;

    /** 取上次的错误 ✓（D20 ✓）。 */
    public function lastError(): ?\RuntimeException
    {
        return $this->lastError;
    }

    public function __construct(private readonly string $name = 'tcc')
    {
    }

    /**
     * 注册参与者 ✓。
     *
     * @param string $participantName 参与者名 ✓
     * @param callable|null $try 预留资源 ✓
     * @param callable|null $confirm 真正提交 ✓
     * @param callable|null $cancel 释放预留 ✓
     */
    public function participant(
        string $participantName,
        ?callable $try = null,
        ?callable $confirm = null,
        ?callable $cancel = null,
    ): self {
        $this->participants[] = [
            'name' => $participantName,
            'try' => $try,
            'confirm' => $confirm,
            'cancel' => $cancel,
        ];
        return $this;
    }

    /** 设事务日志 ✓（D12 ✓）。 */
    public function log(MemoryTxLog $log): self
    {
        $this->log = $log;
        return $this;
    }

    /** 开启幂等 ✓（D11 ✓）。 */
    public function idempotent(bool $enabled = true): self
    {
        $this->idempotent = $enabled;
        return $this;
    }

    /**
     * 执行事务 ✓（D07~D12 ✓）。
     *
     * @param string $txId 事务 ID ✓
     *
     * @return string 状态 ✓（committed / rolled-back ✓）
     */
    public function execute(string $txId): string
    {
        // D11：幂等检查查**事务日志** ✓
        if ($this->idempotent && $this->log !== null) {
            foreach ($this->log->entries($txId) as $line) {
                if ($line === 'committed') {
                    return self::COMMITTED;
                }
            }
        }

        $tried = [];
        foreach ($this->participants as $participant) {
            if ($participant['try'] === null) {
                continue;
            }
            try {
                ($participant['try'])();
            } catch (\Throwable $error) {
                $this->append($txId, 'try-failed:' . $participant['name']);
                // D12：**终态也要记** ✓（与 committed 对称 ✓）
                // D10：只 Cancel **已经 Try 过的** ✓
                $this->cancelAll($tried, $txId);
                // D12：**终态也要记** ✓（与 committed 对称 ✓）
                $this->append($txId, 'rolled-back');
                // D20：错误含**阶段**与**参与者** ✓
                // 状态也要返回 ✓（与 Go 一致 ✓）—— 失败态是 rolled-back ✓
                $this->lastError = new \RuntimeException(
                    sprintf(
                        'tcc %s 在 %s 的 try 阶段失败: %s',
                        $this->name,
                        $participant['name'],
                        $error->getMessage()
                    ),
                    0,
                    $error
                );
                return self::ROLLED_BACK;
            }
            $tried[] = $participant;
            $this->append($txId, 'try:' . $participant['name']);
        }

        foreach ($tried as $participant) {
            if ($participant['confirm'] === null) {
                continue;
            }
            try {
                ($participant['confirm'])();
            } catch (\Throwable $error) {
                $this->append($txId, 'confirm-failed:' . $participant['name']);
                $this->cancelAll($tried, $txId);
                // D12：**终态也要记** ✓（与 committed 对称 ✓）
                $this->append($txId, 'rolled-back');
                // D20：错误含**阶段**与**参与者** ✓
                // 状态也要返回 ✓（与 try 路径一致 ✓）
                $this->lastError = new \RuntimeException(
                    sprintf(
                        'tcc %s 在 %s 的 confirm 阶段失败: %s',
                        $this->name,
                        $participant['name'],
                        $error->getMessage()
                    ),
                    0,
                    $error
                );
                return self::ROLLED_BACK;
            }
            $this->append($txId, 'confirm:' . $participant['name']);
        }

        $this->append($txId, 'committed');
        return self::COMMITTED;
    }

    /**
     * Cancel 已 Try 过的参与者 ✓（D09 逆序 ✓ D10 失败不中断其他 ✓）。
     *
     * @param array<int, array{name: string, try: ?callable, confirm: ?callable, cancel: ?callable}> $participants
     */
    private function cancelAll(array $participants, string $txId): void
    {
        // D09：**逆序** ✓（后 Try 的先 Cancel ✓）
        for ($i = count($participants) - 1; $i >= 0; $i--) {
            $participant = $participants[$i];
            if ($participant['cancel'] === null) {
                continue;
            }
            try {
                ($participant['cancel'])();
            } catch (\Throwable) {
                // D10：一个 Cancel 失败**不中断**其他 Cancel ✓
                $this->append($txId, 'cancel-failed:' . $participant['name']);
                continue;
            }
            // D12：Cancel 也要记日志 ✓
            $this->append($txId, 'cancel:' . $participant['name']);
        }
    }

    /** 记日志 ✓（D12 ✓）。 */
    private function append(string $txId, string $entry): void
    {
        $this->log?->append($txId, $entry);
    }
}
