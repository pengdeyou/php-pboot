<?php

declare(strict_types=1);

namespace Pboot\Tests;

use Pboot\Application;
use Pboot\Attribute\Field;
use Pboot\Attribute\Get;
use Pboot\Attribute\Post;
use Pboot\Model;
use Pboot\Testing\AssertionFailed;
use Pboot\Testing\TestClient;
use PHPUnit\Framework\TestCase;

/** 测试用模型。 */
class ClientItem extends Model
{
    #[Field(minLength: 2)]
    public string $name;

    public int $qty = 0;
}

/** 测试用控制器。 */
class ClientController
{
    /** @var array<int, array{id:int,name:string,qty:int}> */
    private array $items = [
        ['id' => 1, 'name' => '手机', 'qty' => 10],
        ['id' => 2, 'name' => '键盘', 'qty' => 5],
    ];

    #[Get('/items')]
    public function index(?string $keyword = null): array
    {
        if ($keyword === null) {
            return $this->items;
        }
        return array_values(array_filter(
            $this->items,
            static fn (array $item): bool => str_contains($item['name'], $keyword)
        ));
    }

    #[Get('/items/{id}')]
    public function item(int $id): array
    {
        foreach ($this->items as $item) {
            if ($item['id'] === $id) {
                return $item;
            }
        }
        return ['id' => $id, 'name' => '未知', 'qty' => 0];
    }

    #[Post('/items')]
    public function create(ClientItem $item): array
    {
        $created = ['id' => count($this->items) + 1, 'name' => $item->name, 'qty' => $item->qty];
        $this->items[] = $created;
        return $created;
    }
}

class TestClientTest extends TestCase
{
    private function client(): TestClient
    {
        $app = new Application();
        $app->include(ClientController::class);
        return new TestClient($app);
    }

    public function testGetReturnsJson(): void
    {
        $response = $this->client()->get('/items');
        $response->assertStatus(200)->assertJsonPath('0.name', '手机');
    }

    public function testQueryParametersAreSent(): void
    {
        $response = $this->client()->get('/items', ['keyword' => '键']);
        $response->assertStatus(200);
        $this->assertCount(1, $response->json());
    }

    public function testPathParameterIsTyped(): void
    {
        $response = $this->client()->get('/items/2');
        $response->assertOk()->assertJson(['id' => 2, 'name' => '键盘']);
    }

    public function testPostJsonSendsBody(): void
    {
        $response = $this->client()->postJson('/items', ['name' => '显示器', 'qty' => 2]);
        $response->assertStatus(200)->assertJson(['name' => '显示器', 'qty' => 2]);
    }

    public function testMissingFieldIs422(): void
    {
        $response = $this->client()->postJson('/items', ['qty' => 1]);
        $response->assertStatus(422);
        $this->assertStringContainsString('field required', $response->body());
        $this->assertStringContainsString('"type":"missing"', $response->body());
    }

    public function testConstraintViolationIs422(): void
    {
        $response = $this->client()->postJson('/items', ['name' => 'x']);
        $response->assertStatus(422);
        $this->assertStringContainsString('string_too_short', $response->body());
    }

    public function testAssertJsonDoesSubsetMatching(): void
    {
        $this->client()->get('/items/1')->assertJson(['id' => 1]);   // 只断言部分字段
    }

    public function testAssertJsonFailsWithUsefulMessage(): void
    {
        try {
            $this->client()->get('/items/1')->assertJson(['id' => 999]);
            $this->fail('应当断言失败');
        } catch (AssertionFailed $e) {
            $this->assertStringContainsString('不匹配', $e->getMessage());
            $this->assertStringContainsString('999', $e->getMessage());
        }
    }

    public function testAssertStatusFailsWithBody(): void
    {
        try {
            $this->client()->get('/nope')->assertStatus(200);
            $this->fail('应当断言失败');
        } catch (AssertionFailed $e) {
            $this->assertStringContainsString('期望状态码 200', $e->getMessage());
            $this->assertStringContainsString('Not Found', $e->getMessage());
        }
    }

    public function testDefaultHeadersAreSent(): void
    {
        $app = new Application();
        $app->include(HeaderController::class);
        $client = (new TestClient($app))->withHeader('X-Token', 'abc');

        $client->get('/header')->assertJson(['token' => 'abc']);
    }
}

/** 回显请求头的控制器。 */
class HeaderController
{
    #[Get('/header')]
    public function header(\Pboot\Request $request): array
    {
        return ['token' => $request->header('X-Token')];
    }
}
