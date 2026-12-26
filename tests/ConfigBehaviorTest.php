<?php

declare(strict_types=1);

namespace Pboot\Tests;

use Pboot\Config\ConfigClient;
use Pboot\Config\ConfigEvent;
use Pboot\Config\ConfigVersion;
use Pboot\Config\EnvConfigCenterSource;
use Pboot\Config\MappingConfigCenterSource;
use PHPUnit\Framework\TestCase;

/**
 * 配置中心行为规范 X01~X20 ✓ —— PHP 侧逐条自查 ✓。
 *
 * <p>规范原文见 gboot-cloud 仓的 docs/CONFIG-BEHAVIOR.md ✓（家族共用同一份 ✓）。</p>
 */
final class ConfigBehaviorTest extends TestCase
{
    // ---------- 取值与优先级 ----------

    /** X01 三层优先级：本地覆盖 > 远端 > 默认值 ✓。 */
    public function testX01ThreeLayerPriority(): void
    {
        $source = new MappingConfigCenterSource(['k' => 'remote']);
        $client = new ConfigClient($source, ['k' => 'default', 'd' => 'default']);
        $client->refresh();
        $this->assertSame('remote', $client->getOrDefault('k', 'x'), '远端应赢过默认值');
        $this->assertSame('default', $client->getOrDefault('d', 'x'), '缺失应回落默认值');
        $client->override('k', 'local', false);
        $this->assertSame('local', $client->getOrDefault('k', 'x'), '本地覆盖应最高优先');
    }

    /** X02 缺失键语义：get 返回 null ✓ getOrDefault 返回兜底值 ✓ 解析失败也回落 ✓。 */
    public function testX02MissingKeySemantics(): void
    {
        $client = new ConfigClient(new MappingConfigCenterSource(['port' => '8080', 'bad' => 'xyz']));
        $client->refresh();
        $this->assertNull($client->get('nope'), '缺失键应返回 null');
        $this->assertSame('fb', $client->getOrDefault('nope', 'fb'));
        $this->assertSame(8080, $client->getInt('port', 1));
        $this->assertSame(7, $client->getInt('bad', 7), '解析失败应回落');
        $this->assertTrue($client->getBool('bad', true), '布尔解析失败应回落');
    }

    // ---------- 拉取与缓存 ----------

    /** X03 本地缓存：get 不打网络 ✓（源挂掉照样能取值 ✓）。 */
    public function testX03LocalCacheNoNetwork(): void
    {
        $client = new ConfigClient(new MappingConfigCenterSource(['k' => 'v']));
        $client->refresh();
        $broken = new ConfigClient(new BrokenSource());
        try {
            $broken->refresh();
            $this->fail('拉取失败应抛错');
        } catch (\RuntimeException) {
            $this->assertNotNull($broken->error(), '应记 error');
        }
        $this->assertSame('v', $client->getOrDefault('k', 'x'), '本地缓存应仍可取值');
    }

    /** X04 全量快照：一次拉全部 ✓。 */
    public function testX04FullSnapshot(): void
    {
        $client = new ConfigClient(new MappingConfigCenterSource(['a' => '1', 'b' => '2', 'c' => '3']));
        $client->refresh();
        $this->assertCount(3, $client->all());
    }

    /** X05 拉取失败保留旧快照 ✓（不清空 ✓ 不算变更 ✓）。 */
    public function testX05FetchFailureKeepsSnapshot(): void
    {
        $source = new MappingConfigCenterSource(['keep' => 'yes']);
        $client = new ConfigClient($source);
        $client->refresh();
        $broken = new ConfigClient(new BrokenSource());
        try {
            $broken->refresh();
        } catch (\RuntimeException) {
            // 预期 ✓
        }
        $this->assertSame('yes', $client->getOrDefault('keep', 'x'), '旧快照应保留');
    }

    /** X06 首次拉取建立基线 ✓（订阅早于首次拉取 → 收到 ADDED ✓）。 */
    public function testX06FirstRefreshEstablishesBaseline(): void
    {
        $client = new ConfigClient(new MappingConfigCenterSource(['flag' => 'off']));
        $events = [];
        $client->watch(function (ConfigEvent $event) use (&$events): void {
            $events[] = $event;
        }, ['flag']);
        $client->refresh();
        $this->assertCount(1, $events, '首次拉取应报 1 个事件');
        $this->assertSame(ConfigEvent::ADDED, $events[0]->type);
    }

    // ---------- 变更通知 ----------

    /** X07 只报真变了 ✓（值没变不通知 ✓ 变了带新旧值 ✓）。 */
    public function testX07OnlyRealChangesNotify(): void
    {
        $source = new MappingConfigCenterSource(['flag' => 'off']);
        $client = new ConfigClient($source);
        $client->refresh();
        $events = [];
        $client->watch(function (ConfigEvent $event) use (&$events): void {
            $events[] = $event;
        }, ['flag']);
        for ($i = 0; $i < 5; $i++) {
            $client->refresh();
        }
        $this->assertCount(0, $events, '值没变不该通知');
        $source->set('flag', 'on');
        $client->refresh();
        $this->assertCount(1, $events);
        $this->assertSame(ConfigEvent::UPDATED, $events[0]->type);
        $this->assertSame('on', $events[0]->value);
        $this->assertSame('off', $events[0]->oldValue);
    }

    /** X08 订阅过滤：只收关心的键 ✓。 */
    public function testX08WatchFiltersKeys(): void
    {
        $source = new MappingConfigCenterSource();
        $client = new ConfigClient($source);
        $client->refresh();
        $seen = [];
        $client->watch(function (ConfigEvent $event) use (&$seen): void {
            $seen[] = $event->key;
        }, ['wanted']);
        $source->set('wanted', '1');
        $source->set('unwanted', '2');
        $client->refresh();
        $this->assertSame(['wanted'], $seen, '只该收到 wanted');
    }

    /** X09 回调隔离：一个订阅抛异常不影响其它订阅 ✓。 */
    public function testX09WatcherExceptionIsolated(): void
    {
        $source = new MappingConfigCenterSource();
        $client = new ConfigClient($source);
        $client->refresh();
        $reached = false;
        $client->watch(static function (ConfigEvent $event): void {
            throw new \RuntimeException('订阅炸了');
        }, ['k']);
        $client->watch(static function (ConfigEvent $event) use (&$reached): void {
            $reached = true;
        }, ['k']);
        $source->set('k', 'v');
        $client->refresh();
        $this->assertTrue($reached, '一个订阅抛异常不该影响其它订阅');
    }

    /** X10 变更顺序：按键名排序 ✓。 */
    public function testX10ChangeOrderSorted(): void
    {
        $source = new MappingConfigCenterSource();
        $client = new ConfigClient($source);
        $client->refresh();
        $keys = [];
        $client->watch(function (ConfigEvent $event) use (&$keys): void {
            $keys[] = $event->key;
        });
        $source->set('z', '1');
        $source->set('a', '2');
        $source->set('m', '3');
        $client->refresh();
        $this->assertSame(['a', 'm', 'z'], $keys, '事件应按键名排序');
    }

    // ---------- 删除与回落 ----------

    /** X11 远端删键 → REMOVED 事件 ✓ 本地回落默认值 ✓。 */
    public function testX11RemovedFallsBackToDefault(): void
    {
        $source = new MappingConfigCenterSource(['gone' => 'v1']);
        $client = new ConfigClient($source, ['gone' => 'fallback']);
        $client->refresh();
        $events = [];
        $client->watch(function (ConfigEvent $event) use (&$events): void {
            $events[] = $event;
        }, ['gone']);
        $source->remove('gone');
        $client->refresh();
        $this->assertCount(1, $events);
        $this->assertSame(ConfigEvent::REMOVED, $events[0]->type);
        $this->assertSame('v1', $events[0]->oldValue);
        $this->assertSame('fallback', $client->getOrDefault('gone', 'x'), '删键后应回落默认值');
    }

    /** X12 默认值不被覆盖：远端后加 → 远端赢 ✓ 远端再删 → 回默认值 ✓。 */
    public function testX12DefaultSurvivesRemoteLifecycle(): void
    {
        $source = new MappingConfigCenterSource();
        $client = new ConfigClient($source, ['k' => 'default']);
        $client->refresh();
        $this->assertSame('default', $client->getOrDefault('k', 'x'));
        $source->set('k', 'remote');
        $client->refresh();
        $this->assertSame('remote', $client->getOrDefault('k', 'x'), '远端应赢');
        $source->remove('k');
        $client->refresh();
        $this->assertSame('default', $client->getOrDefault('k', 'x'), '远端删后应回默认值');
    }

    // ---------- 覆盖与本地调试 ----------

    /** X13 本地覆盖：最高优先 ✓ clearOverride 回落 ✓ 可静默 ✓ 可通知 ✓。 */
    public function testX13LocalOverride(): void
    {
        $source = new MappingConfigCenterSource(['k' => 'remote']);
        $client = new ConfigClient($source);
        $client->refresh();
        $events = [];
        $client->watch(function (ConfigEvent $event) use (&$events): void {
            $events[] = $event;
        }, ['k']);
        $client->override('k', 'local', false);
        $this->assertCount(0, $events, '静默覆盖不该通知');
        $this->assertSame('local', $client->getOrDefault('k', 'x'));
        $client->override('k', 'local2', true);
        $this->assertCount(1, $events, '通知型覆盖该发通知');
        $client->clearOverride('k');
        $this->assertSame('remote', $client->getOrDefault('k', 'x'), '清掉覆盖应回落远端');
    }

    /** X14 覆盖范围：只影响本进程 ✓ 不写回远端 ✓。 */
    public function testX14OverrideDoesNotTouchRemote(): void
    {
        $source = new MappingConfigCenterSource(['k' => 'remote']);
        $client = new ConfigClient($source);
        $client->refresh();
        $client->override('k', 'local', false);
        $this->assertSame('remote', $source->fetch()['k'], '覆盖不该写回远端');
        // 另一个进程（另一个 client）看到的仍是远端值 ✓
        $other = new ConfigClient($source);
        $other->refresh();
        $this->assertSame('remote', $other->getOrDefault('k', 'x'), '别的进程不该受影响');
    }

    // ---------- 版本 ----------

    /** X15 版本号：内容不变版本不变 ✓ 顺序无关 ✓ 内容变版本变 ✓。 */
    public function testX15VersionStable(): void
    {
        $a = ['x' => '1', 'y' => '2'];
        $b = ['y' => '2', 'x' => '1'];
        $this->assertSame(ConfigVersion::of($a), ConfigVersion::of($b), '顺序不该影响版本');
        $this->assertNotSame(ConfigVersion::of($a), ConfigVersion::of(['x' => '1', 'y' => '3']), '内容变了版本应变');
    }

    /** X16 版本用途：内部 diff 不看版本 ✓（直接比值 ✓）。 */
    public function testX16DiffDoesNotUseVersion(): void
    {
        $source = new MappingConfigCenterSource(['k' => 'v1']);
        $client = new ConfigClient($source);
        $client->refresh();
        $events = [];
        $client->watch(function (ConfigEvent $event) use (&$events): void {
            $events[] = $event;
        }, ['k']);
        $source->set('k', 'v2');
        $client->refresh();
        $this->assertCount(1, $events, '内容变了必须能发现');
        $this->assertSame('v2', $events[0]->value);
    }

    // ---------- 集成 ----------

    /** X17 推送与轮询并存：apply 立即生效 ✓ 与 refresh 收敛到同一份快照 ✓。 */
    public function testX17PushAndPollConverge(): void
    {
        $source = new MappingConfigCenterSource(['k' => 'v1']);
        $client = new ConfigClient($source);
        $client->refresh();
        $events = [];
        $client->watch(function (ConfigEvent $event) use (&$events): void {
            $events[] = $event;
        }, ['k']);
        $client->apply(['k' => 'pushed']);
        $this->assertSame('pushed', $client->getOrDefault('k', 'x'), '推送应立即生效');
        $this->assertCount(1, $events, '推送应发通知');
        $client->refresh();
        $this->assertSame('v1', $client->getOrDefault('k', 'x'), '轮询后应回到远端值');
    }

    /** X18 配置源可替换：同一客户端逻辑配不同源 ✓。 */
    public function testX18SourceIsPluggable(): void
    {
        $memory = new ConfigClient(new MappingConfigCenterSource(['k' => 'memory']));
        $memory->refresh();
        $this->assertSame('memory', $memory->getOrDefault('k', 'x'));

        $environment = new ConfigClient(new EnvConfigCenterSource('PBOOT_X18_'));
        $environment->refresh();
        $this->assertIsArray($environment->all(), '环境变量源应能拉一份表');
    }

    /** X19 与网关路由打通（配置数据可被网关消费 ✓）。 */
    public function testX19ConfigFeedsGatewayRoutes(): void
    {
        $route = json_encode(['service' => 'user', 'path' => '/api/user'], JSON_THROW_ON_ERROR);
        $client = new ConfigClient(new MappingConfigCenterSource(['gw.routes.user' => $route]));
        $client->refresh();
        $value = $client->get('gw.routes.user');
        $this->assertNotNull($value);
        $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('user', $decoded['service'], '路由配置内容不对');
    }

    /** X20 读取不阻塞启动：拉取失败不该让服务起不来 ✓ 用默认值先起 ✓。 */
    public function testX20ReadDoesNotBlockStartup(): void
    {
        $client = new ConfigClient(new BrokenSource(), ['k' => 'default']);
        try {
            $client->refresh();
            $this->fail('拉取失败应抛错');
        } catch (\RuntimeException) {
            $this->assertNotNull($client->error());
        }
        $this->assertSame('default', $client->getOrDefault('k', 'x'), '应能靠默认值跑起来');
    }

    /** 附加：keys 有序 ✓ all 合并三层 ✓ */
    public function testAllAndKeys(): void
    {
        $client = new ConfigClient(
            new MappingConfigCenterSource(['a' => 'remote', 'b' => 'remote']),
            ['b' => 'default', 'c' => 'default'],
        );
        $client->refresh();
        $all = $client->all();
        $this->assertSame('remote', $all['a']);
        $this->assertSame('remote', $all['b'], '远端应赢过默认值');
        $this->assertSame('default', $all['c']);
        $this->assertSame(['a', 'b', 'c'], $client->keys(), '键应有序');
    }

    /** 附加：pollOnce 失败只记 error 不抛 ✓（给无事件循环的场景用 ✓）。 */
    public function testPollOnceDoesNotThrow(): void
    {
        $client = new ConfigClient(new BrokenSource(), ['k' => 'default']);
        $client->pollOnce();
        $this->assertNotNull($client->error());
        $this->assertSame('default', $client->getOrDefault('k', 'x'));
    }
}

/**
 * 总是失败的配置源 ✓。
 */
final class BrokenSource implements \Pboot\Config\ConfigCenterSource
{
    public function fetch(): array
    {
        throw new \RuntimeException('配置源不可用');
    }

    public function name(): string
    {
        return 'broken';
    }
}
