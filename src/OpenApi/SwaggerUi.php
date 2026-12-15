<?php

declare(strict_types=1);

namespace Hboot\OpenApi;

/**
 * Swagger UI 页面。
 *
 * <p>生成一个引用 Swagger UI 的 HTML 页面（对应 FastAPI 的 {@code /docs}），
 * 文档内容来自 {@code /openapi.json}。</p>
 *
 * <p>静态资源走 CDN，可在无外网环境改成自托管：</p>
 * <pre>{@code
 * $app->swaggerUi(cdnUrl: '/static/swagger-ui');
 * }</pre>
 */
final class SwaggerUi
{
    public function __construct(
        private readonly string $specUrl = '/openapi.json',
        private readonly string $title = 'hboot API',
        private readonly string $cdnUrl = 'https://cdn.jsdelivr.net/npm/swagger-ui-dist@5',
    ) {
    }

    /**
     * 渲染页面 HTML。
     */
    public function render(): string
    {
        $cdn = htmlspecialchars($this->cdnUrl, ENT_QUOTES);
        $spec = htmlspecialchars($this->specUrl, ENT_QUOTES);
        $title = htmlspecialchars($this->title, ENT_QUOTES);

        return <<<HTML
<!DOCTYPE html>
<html lang="zh-CN">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>{$title}</title>
  <link rel="stylesheet" href="{$cdn}/swagger-ui.css">
  <style>
    html, body { margin: 0; padding: 0; background: #fafafa; }
    .topbar { display: none; }
  </style>
</head>
<body>
  <div id="swagger-ui"></div>
  <script src="{$cdn}/swagger-ui-bundle.js"></script>
  <script>
    window.onload = function () {
      window.ui = SwaggerUIBundle({
        url: '{$spec}',
        dom_id: '#swagger-ui',
        deepLinking: true,
        presets: [SwaggerUIBundle.presets.apis],
        layout: 'BaseLayout',
        docExpansion: 'list',
        defaultModelsExpandDepth: 1
      });
    };
  </script>
</body>
</html>
HTML;
    }
}
