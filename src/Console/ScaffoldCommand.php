<?php

declare(strict_types=1);

namespace Pboot\Console;

/**
 * 项目脚手架命令（{@code pboot new}）。
 *
 * <p>生成一个开箱即用的 pboot 项目骨架：composer.json、前置控制器、示例控制器、
 * README 与 .gitignore。</p>
 */
final class ScaffoldCommand
{
    /**
     * 执行。
     *
     * @param string $name 项目名（同时是目录名）
     * @param string $targetDir 目标父目录
     * @return array{0: string, 1: string[]} 目标路径与创建的文件列表
     */
    public function handle(string $name, string $targetDir = '.'): array
    {
        $name = trim($name);
        if ($name === '' || preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/', $name) !== 1) {
            throw new \RuntimeException("项目名不合法：{$name}（字母开头，可含字母数字 - _）");
        }

        $root = rtrim($targetDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $name;
        if (is_dir($root) && count((array) scandir($root)) > 2) {
            throw new \RuntimeException("目标目录已存在且非空：{$root}");
        }

        $files = [];

        foreach ($this->templates($name) as $relative => $content) {
            $path = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
            $directory = dirname($path);
            if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
                throw new \RuntimeException("无法创建目录：{$directory}");
            }
            if (file_put_contents($path, $content) === false) {
                throw new \RuntimeException("无法写入文件：{$path}");
            }
            $files[] = $relative;
        }

        return [$root, $files];
    }

    /**
     * 模板内容。
     *
     * @return array<string, string> 相对路径 => 内容
     */
    private function templates(string $name): array
    {
        $namespace = $this->namespaceOf($name);
        // JSON 里的命名空间需要把反斜杠转义成 \\（JSON 字符串里 \\ 表示一个反斜杠）
        $jsonNamespace = str_replace('\\', '\\\\', $namespace);

        return [
            'composer.json' => <<<JSON
            {
                "name": "app/{$name}",
                "description": "{$name} —— 基于 pboot 的应用",
                "type": "project",
                "license": "MIT",
                "require": {
                    "php": ">=8.1",
                    "pboot/pboot": "^0.5"
                },
                "autoload": {
                    "psr-4": {
                        "{$jsonNamespace}\\\\": "src/"
                    }
                },
                "scripts": {
                    "serve": "php -S 127.0.0.1:8080 -t public public/index.php"
                },
                "config": {
                    "sort-packages": true
                }
            }
            JSON,

            'public/index.php' => <<<PHP
            <?php

            declare(strict_types=1);

            require __DIR__ . '/../vendor/autoload.php';

            use {$namespace}\\Controller\\ItemController;
            use Pboot\\Application;
            use Pboot\\Middleware\\CorsMiddleware;
            use Pboot\\Server;

            \$app = new Application();
            \$app->use(new CorsMiddleware());
            \$app->include(ItemController::class);
            \$app->includeOpenApiRoutes();   // GET /openapi.json 与 GET /docs

            (new Server(\$app, debug: true))->run();
            PHP,

            'src/Controller/ItemController.php' => <<<PHP
            <?php

            declare(strict_types=1);

            namespace {$namespace}\\Controller;

            use Pboot\\Attribute\\Get;
            use Pboot\\Attribute\\Post;

            class ItemController
            {
                /** @var array<int, array{id:int,name:string,qty:int}> */
                private array \$items = [
                    ['id' => 1, 'name' => '示例物品', 'qty' => 10],
                ];

                #[Get('/items', summary: '物品列表')]
                public function index(): array
                {
                    return \$this->items;
                }

                #[Get('/items/{id}', summary: '单个物品')]
                public function item(int \$id): array
                {
                    foreach (\$this->items as \$item) {
                        if (\$item['id'] === \$id) {
                            return \$item;
                        }
                    }
                    return ['id' => \$id, 'name' => '未找到', 'qty' => 0];
                }

                #[Post('/items', summary: '新建物品')]
                public function create(array \$payload): array
                {
                    \$this->items[] = [
                        'id' => count(\$this->items) + 1,
                        'name' => (string) (\$payload['name'] ?? '未命名'),
                        'qty' => (int) (\$payload['qty'] ?? 0),
                    ];
                    return end(\$this->items);
                }
            }
            PHP,

            'README.md' => <<<MD
            # {$name}

            基于 [pboot](https://github.com/phpboot/pboot)（仿 FastAPI 的 PHP 框架）的应用。

            ## 运行

            ```bash
            composer install
            composer serve     # http://127.0.0.1:8080
            ```

            打开 <http://127.0.0.1:8080/docs> 可以看到自动生成的 Swagger UI。

            MD,

            '.gitignore' => "/vendor/\n/composer.lock\n/.phpunit.cache/\n.DS_Store\n",
        ];
    }

    /** 项目名 → 命名空间（studly）。 */
    private function namespaceOf(string $name): string
    {
        $parts = preg_split('/[-_ ]+/', $name) ?: [$name];
        $studly = implode('', array_map(
            static fn (string $part): string => ucfirst($part),
            $parts
        ));
        return 'App' . ($studly === '' ? '' : '\\' . $studly);
    }
}
