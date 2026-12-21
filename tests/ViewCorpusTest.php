<?php

declare(strict_types=1);

namespace Pboot\Tests;

use PHPUnit\Framework\TestCase;
use Pboot\View\Jinja;

/** 家族 View 规范 V01~V17 语料对照：同一模板 + 同一数据 → 字节一致。 */
final class ViewCorpusTest extends TestCase
{
    public function testAllCasesMatchGoldenOutput(): void
    {
        $path = __DIR__ . '/fixtures/view_corpus/corpus.json';
        $doc = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertNotEmpty($doc['cases']);

        $failed = [];
        foreach ($doc['cases'] as $c) {
            $env = $c['env'] ?? '';
            $opts = [
                'autoescape' => $env !== 'no_autoescape',
                'templates'  => $c['templates'] ?? [],
            ];
            try {
                $got = Jinja::render($c['template'], $c['data'], $opts);
            } catch (\Throwable $e) {
                $failed[] = sprintf('%s [%s] 渲染异常: %s', $c['id'], $c['covers'], $e->getMessage());
                continue;
            }
            if ($got !== $c['expect']) {
                $failed[] = sprintf(
                    '%s [%s] %s: 期望 %s 实际 %s',
                    $c['id'],
                    $c['covers'],
                    $c['title'],
                    var_export($c['expect'], true),
                    var_export($got, true)
                );
            }
        }
        self::assertSame([], $failed, implode("\n", $failed));
    }
}
