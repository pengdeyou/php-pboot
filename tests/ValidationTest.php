<?php

declare(strict_types=1);

namespace Pboot\Tests;

use Pboot\Application;
use Pboot\Attribute\Field;
use Pboot\Attribute\Get;
use Pboot\Attribute\Post;
use Pboot\Model;
use Pboot\Request;
use PHPUnit\Framework\TestCase;

/** 带约束的模型。 */
class Product extends Model
{
    #[Field(minLength: 2, maxLength: 20, description: '商品名称')]
    public string $name;

    #[Field(ge: 0, le: 1000)]
    public int $qty = 0;

    #[Field(pattern: '/^\d{4}$/')]
    public ?string $code = null;

    #[Field(minItems: 1, maxItems: 5)]
    public array $tags = [];
}

/** 嵌套模型。 */
class Order extends Model
{
    public string $id;

    public Product $product;
}

/** 控制器。 */
class ProductController
{
    #[Post('/products')]
    public function create(Product $product): array
    {
        return $product->toArray();
    }

    #[Post('/orders')]
    public function createOrder(Order $order): array
    {
        return $order->toArray();
    }
}

/** 带数组模型参数的控制器。 */
class ItemsController
{
    #[Post('/item-batches')]
    public function create(ItemsRequest $request): array
    {
        return $request->toArray();
    }
}

/** 数组元素是模型的请求。 */
class ItemsRequest extends Model
{
    /** @var array<int, OrderItemInput> */
    #[Field(minItems: 1, maxItems: 20)]
    public array $items = [];
}

/** 数组元素模型。 */
class OrderItemInput extends Model
{
    #[Field(minLength: 2)]
    public string $product;

    #[Field(ge: 1)]
    public int $quantity = 1;

    public int $price = 0;
}

class ValidationTest extends TestCase
{
    private function app(): Application
    {
        $app = new Application();
        $app->include(ProductController::class);
        return $app;
    }

    private function post(string $path, array $body): \Pboot\Response
    {
        $request = Request::fromArray(
            'POST',
            $path,
            ['CONTENT_TYPE' => 'application/json'],
            [],
            [],
            json_encode($body, JSON_UNESCAPED_UNICODE)
        );
        return $this->app()->handle($request);
    }

    // ---------- 字段约束 ----------

    public function testValidBodyPassesConstraints(): void
    {
        $response = $this->post('/products', ['name' => '手机', 'qty' => 5, 'code' => '2024', 'tags' => ['a']]);
        $this->assertSame(200, $response->status);
        $this->assertStringContainsString('"name":"手机"', $response->body());
    }

    public function testMinLengthViolationReturns422(): void
    {
        $response = $this->post('/products', ['name' => 'x']);
        $this->assertSame(422, $response->status);
        $body = json_decode($response->body(), true);
        $this->assertSame('string_too_short', $body['detail'][0]['type']);
        $this->assertSame(['body', 'name'], $body['detail'][0]['loc']);
        $this->assertStringContainsString('at least 2 characters', $body['detail'][0]['msg']);
    }

    public function testMaxLengthViolationReturns422(): void
    {
        $response = $this->post('/products', ['name' => str_repeat('x', 21)]);
        $this->assertSame(422, $response->status);
        $body = json_decode($response->body(), true);
        $this->assertSame('string_too_long', $body['detail'][0]['type']);
    }

    public function testNumericRangeViolationReturns422(): void
    {
        $response = $this->post('/products', ['name' => '手机', 'qty' => 2000]);
        $this->assertSame(422, $response->status);
        $body = json_decode($response->body(), true);
        $this->assertSame('less_than_equal', $body['detail'][0]['type']);
        $this->assertStringContainsString('less than or equal to 1000', $body['detail'][0]['msg']);
    }

    public function testPatternViolationReturns422(): void
    {
        $response = $this->post('/products', ['name' => '手机', 'code' => 'abc']);
        $this->assertSame(422, $response->status);
        $body = json_decode($response->body(), true);
        $this->assertSame('string_pattern_mismatch', $body['detail'][0]['type']);
    }

    public function testArrayItemsConstraintReturns422(): void
    {
        $response = $this->post('/products', ['name' => '手机', 'tags' => []]);
        $this->assertSame(422, $response->status);
        $body = json_decode($response->body(), true);
        $this->assertSame('too_short', $body['detail'][0]['type']);
    }

    public function testMultipleViolationsAreAllReported(): void
    {
        $response = $this->post('/products', ['name' => 'x', 'qty' => 5000]);
        $this->assertSame(422, $response->status);
        $body = json_decode($response->body(), true);
        $this->assertCount(2, $body['detail']);
    }

    // ---------- 嵌套模型 ----------

    public function testNestedModelIsValidatedRecursively(): void
    {
        $response = $this->post('/orders', [
            'id' => 'A1',
            'product' => ['name' => 'x'],   // name 太短
        ]);
        $this->assertSame(422, $response->status);
        $body = json_decode($response->body(), true);
        $this->assertSame(['body', 'product', 'name'], $body['detail'][0]['loc']);
    }

    public function testNestedModelIsPopulated(): void
    {
        $response = $this->post('/orders', [
            'id' => 'A1',
            'product' => ['name' => '手机', 'qty' => 3],
        ]);
        $this->assertSame(200, $response->status);
        $body = json_decode($response->body(), true);
        $this->assertSame('手机', $body['product']['name']);
        $this->assertSame(3, $body['product']['qty']);
    }

    // ---------- 数组元素转模型 ----------

    /** 向带 ItemsController 的应用发请求。 */
    private function postBatches(string $path, array $body): \Pboot\Response
    {
        $app = new Application();
        $app->include(ItemsController::class);

        $request = Request::fromArray(
            'POST',
            $path,
            ['CONTENT_TYPE' => 'application/json'],
            [],
            [],
            json_encode($body, JSON_UNESCAPED_UNICODE)
        );
        return $app->handle($request);
    }

    public function testArrayItemsAreConvertedToModels(): void
    {
        $response = $this->postBatches('/item-batches', [
            'items' => [
                ['product' => '手机', 'quantity' => 2, 'price' => 100],
                ['product' => '键盘', 'quantity' => 1, 'price' => 50],
            ],
        ]);
        $this->assertSame(200, $response->status);
        $body = json_decode($response->body(), true);
        $this->assertSame('手机', $body['items'][0]['product']);
        $this->assertSame(2, $body['items'][0]['quantity']);
    }

    public function testArrayItemValidationErrorsPointToIndex(): void
    {
        $response = $this->postBatches('/item-batches', [
            'items' => [
                ['product' => '手机', 'quantity' => 2, 'price' => 100],
                ['product' => 'x', 'quantity' => 1, 'price' => 50],   // product 太短
            ],
        ]);
        $this->assertSame(422, $response->status);
        $body = json_decode($response->body(), true);
        $this->assertSame(['body', 'items', '1', 'product'], $body['detail'][0]['loc']);
    }

    // ---------- OpenAPI schema ----------

    public function testOpenApiContainsRequestBodySchema(): void
    {
        $doc = $this->app()->openApi();
        $operation = $doc['paths']['/products']['post'];

        $this->assertArrayHasKey('requestBody', $operation);
        $ref = $operation['requestBody']['content']['application/json']['schema']['$ref'];
        $this->assertSame('#/components/schemas/Product', $ref);

        $schema = $doc['components']['schemas']['Product'];
        $this->assertSame('string', $schema['properties']['name']['type']);
        $this->assertSame(2, $schema['properties']['name']['minLength']);
        $this->assertSame('商品名称', $schema['properties']['name']['description']);
        $this->assertSame(0, $schema['properties']['qty']['minimum']);
        $this->assertSame(1000, $schema['properties']['qty']['maximum']);
        $this->assertSame(['name'], $schema['required']);
    }

    public function testOpenApiContainsNestedSchemaReference(): void
    {
        $doc = $this->app()->openApi();
        $order = $doc['components']['schemas']['Order'];
        $this->assertSame(
            '#/components/schemas/Product',
            $order['properties']['product']['$ref']
        );
        $this->assertArrayHasKey('Product', $doc['components']['schemas']);
    }

    // ---------- Swagger UI ----------

    public function testSwaggerUiPageIsRendered(): void
    {
        $html = $this->app()->swaggerUi();
        $this->assertStringContainsString('swagger-ui', $html);
        $this->assertStringContainsString('/openapi.json', $html);
        $this->assertStringContainsString('<!DOCTYPE html>', $html);
    }

    public function testOpenApiRoutesAreRegistered(): void
    {
        $app = $this->app();
        $app->includeOpenApiRoutes();

        $spec = $app->handle(new Request('GET', '/openapi.json'));
        $this->assertSame(200, $spec->status);
        $this->assertStringContainsString('"openapi":"3.1.0"', $spec->body());

        $docs = $app->handle(new Request('GET', '/docs'));
        $this->assertSame(200, $docs->status);
        $this->assertStringContainsString('swagger-ui', $docs->body());
        $this->assertStringContainsString('text/html', $docs->headers['Content-Type']);
    }
}
