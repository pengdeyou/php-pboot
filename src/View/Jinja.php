<?php

declare(strict_types=1);

namespace Pboot\View;

/**
 * 家族 View 规范 V01~V17 的 PHP 实现：零三方依赖的 Jinja 子集渲染器。
 *
 * 语义基准：pboot-view / Jinja 3.x（语料 gboot-core/testdata/view_corpus/view_corpus.json）。
 * 与 Go 侧 gboot-core/view_jinja.go 逐条对齐。
 *
 * 支持：变量插值、属性/下标、HTML 转义、if/elif/else、for/else/loop、
 * include/extends/block、空白控制、过滤器 upper/lower/default/join/escape/safe。
 */
final class Jinja
{
    /** @var array<string, mixed> */
    private array $vars;
    private bool $autoescape;
    /** @var array<string, string> */
    private array $templates;
    private int $depth = 0;

    /**
     * @param string               $src       模板源码
     * @param array<string, mixed> $data      变量字典
     * @param array{
     *     autoescape?: bool,
     *     templates?: array<string, string>
     * } $opts 渲染选项
     */
    public function __construct(string $src, array $data, array $opts = [])
    {
        $this->vars = $data;
        $this->autoescape = $opts['autoescape'] ?? true;
        $this->templates = $opts['templates'] ?? [];

        $toks = self::tokenize($src);
        $prog = self::parse($toks);

        // extends：收集子模板 block 覆盖，再渲染父模板（V11）
        if ($prog['extends'] !== null) {
            $name = $prog['extends'];
            if (!isset($this->templates[$name])) {
                throw new \RuntimeException("extends: 模板 {$name} 不存在");
            }
            $parentProg = self::parse(self::tokenize($this->templates[$name]));
            self::applyBlocks($parentProg['nodes'], $prog['blocks']);
            $prog['nodes'] = $parentProg['nodes'];
        }
        $this->nodes = $prog['nodes'];
    }

    /** @var array<int, array<string, mixed>> */
    private array $nodes;

    /** 便捷入口：一次渲染。 */
    public static function render(string $src, array $data, array $opts = []): string
    {
        return (new self($src, $data, $opts))->run();
    }

    public function run(): string
    {
        $out = '';
        $this->evalNodes($this->nodes, $out);
        return $out;
    }

    // ---------- 词法 ----------

    /**
     * @return array<int, array{kind: string, val: string}>
     */
    private static function tokenize(string $src): array
    {
        $toks = [];
        $trimNext = false;
        $i = 0;
        $n = strlen($src);
        while ($i < $n) {
            $open = -1;
            for ($j = $i; $j + 1 < $n; $j++) {
                if ($src[$j] === '{' && ($src[$j + 1] === '{' || $src[$j + 1] === '%')) {
                    $open = $j;
                    break;
                }
            }
            if ($open < 0) {
                $text = substr($src, $i);
                if ($trimNext) {
                    $text = ltrim($text);
                }
                if ($text !== '') {
                    $toks[] = ['kind' => 'text', 'val' => $text];
                }
                break;
            }
            $text = substr($src, $i, $open - $i);
            if ($trimNext) {
                $text = ltrim($text);
            }
            $contentStart = $open + 2;
            if ($contentStart < $n && $src[$contentStart] === '-') {
                $text = rtrim($text);
                $contentStart++;
            }
            if ($text !== '') {
                $toks[] = ['kind' => 'text', 'val' => $text];
            }
            $closeStr = $src[$open + 1] === '%' ? '%}' : '}}';
            $idx = strpos($src, $closeStr, $contentStart);
            if ($idx === false) {
                throw new \RuntimeException("未闭合的 {$closeStr}（位置 {$open}）");
            }
            $end = $idx;
            $content = substr($src, $contentStart, $end - $contentStart);
            if ($content !== '' && $content[strlen($content) - 1] === '-') {
                $content = substr($content, 0, -1);
                $trimNext = true;
            } else {
                $trimNext = false;
            }
            $toks[] = [
                'kind' => $closeStr === '%}' ? 'block' : 'var',
                'val'  => trim($content),
            ];
            $i = $end + 2;
        }
        return $toks;
    }

    // ---------- 语法 ----------

    /**
     * @param array<int, array<string, mixed>> $toks
     * @return array{nodes: array<int, array<string, mixed>>, extends: string|null, blocks: array<string, array<int, array<string, mixed>>>}
     */
    private static function parse(array $toks): array
    {
        $pos = 0;
        $nodes = self::parseNodes($toks, $pos, null);
        $blocks = [];
        self::collectBlocks($nodes, $blocks);
        $extends = null;
        foreach ($toks as $t) {
            if ($t['kind'] === 'block' && str_starts_with($t['val'], 'extends ')) {
                $extends = self::unquote(trim(substr($t['val'], strlen('extends '))));
            }
        }
        return ['nodes' => $nodes, 'extends' => $extends, 'blocks' => $blocks];
    }

    /**
     * @param array<int, array<string, mixed>> $toks
     * @param array<string, bool>|null          $stops
     * @return array<int, array<string, mixed>>
     */
    private static function parseNodes(array $toks, int &$pos, ?array $stops): array
    {
        $nodes = [];
        while ($pos < count($toks)) {
            $t = $toks[$pos];
            if ($t['kind'] === 'block' && $stops !== null) {
                $head = preg_split('/\s+/', trim($t['val'])) ?: [];
                if (isset($head[0]) && isset($stops[$head[0]])) {
                    break;
                }
            }
            $pos++;
            if ($t['kind'] === 'text') {
                $nodes[] = ['t' => 'text', 'v' => $t['val']];
            } elseif ($t['kind'] === 'var') {
                $nodes[] = ['t' => 'var', 'v' => $t['val']];
            } else {
                $node = self::parseBlock($toks, $pos, $t['val']);
                if ($node !== null) {
                    $nodes[] = $node;
                }
            }
        }
        return $nodes;
    }

    /**
     * @param array<int, array<string, mixed>> $toks
     * @return array<string, mixed>|null
     */
    private static function parseBlock(array $toks, int &$pos, string $head): ?array
    {
        $fields = preg_split('/\s+/', trim($head)) ?: [];
        if (empty($fields)) {
            return null;
        }
        switch ($fields[0]) {
            case 'if':
                $cond = trim(substr($head, strlen('if')));
                $n = ['t' => 'if', 'branches' => [], 'else' => []];
                while (true) {
                    $body = self::parseNodes($toks, $pos, ['elif' => true, 'else' => true, 'endif' => true]);
                    $n['branches'][] = ['cond' => $cond, 'body' => $body];
                    if ($pos >= count($toks)) {
                        throw new \RuntimeException('if 缺少 endif');
                    }
                    $tok = $toks[$pos]['val'];
                    $pos++;
                    if ($tok === 'endif') {
                        break;
                    }
                    if ($tok === 'else') {
                        $elseBody = self::parseNodes($toks, $pos, ['endif' => true]);
                        if ($pos >= count($toks)) {
                            throw new \RuntimeException('else 缺少 endif');
                        }
                        $pos++;
                        $n['else'] = $elseBody;
                        break;
                    }
                    if (str_starts_with($tok, 'elif ')) {
                        $cond = trim(substr($tok, strlen('elif ')));
                        continue;
                    }
                    throw new \RuntimeException("if 里出现意外指令 {$tok}");
                }
                return $n;
            case 'for':
                $spec = trim(substr($head, strlen('for')));
                $parts = explode(' in ', $spec, 2);
                if (count($parts) !== 2) {
                    throw new \RuntimeException("for 语法应为 for x in xs，实际 {$head}");
                }
                $n = ['t' => 'for', 'var' => trim($parts[0]), 'iter' => trim($parts[1]), 'body' => [], 'else' => []];
                $n['body'] = self::parseNodes($toks, $pos, ['else' => true, 'endfor' => true]);
                if ($pos >= count($toks)) {
                    throw new \RuntimeException('for 缺少 endfor');
                }
                $tok = $toks[$pos]['val'];
                $pos++;
                if ($tok === 'else') {
                    $n['else'] = self::parseNodes($toks, $pos, ['endfor' => true]);
                    if ($pos >= count($toks)) {
                        throw new \RuntimeException('for else 缺少 endfor');
                    }
                    $pos++;
                }
                return $n;
            case 'block':
                $name = $fields[1] ?? '';
                $body = self::parseNodes($toks, $pos, ['endblock' => true]);
                if ($pos < count($toks)) {
                    $pos++;
                }
                return ['t' => 'block', 'name' => $name, 'body' => $body];
            case 'include':
                return ['t' => 'include', 'name' => self::unquote(trim(substr($head, strlen('include'))))];
            case 'extends':
                return null; // 由 parse 单独记录
            default:
                throw new \RuntimeException("不支持的块指令 {$fields[0]}");
        }
    }

    /** @param array<string, array<int, array<string, mixed>>> $out */
    private static function collectBlocks(array $nodes, array &$out): void
    {
        foreach ($nodes as $n) {
            switch ($n['t']) {
                case 'block':
                    $out[$n['name']] = $n['body'];
                    self::collectBlocks($n['body'], $out);
                    break;
                case 'if':
                    foreach ($n['branches'] as $br) {
                        self::collectBlocks($br['body'], $out);
                    }
                    self::collectBlocks($n['else'], $out);
                    break;
                case 'for':
                    self::collectBlocks($n['body'], $out);
                    self::collectBlocks($n['else'], $out);
                    break;
            }
        }
    }

    /** @param array<string, array<int, array<string, mixed>>> $blocks */
    private static function applyBlocks(array &$nodes, array $blocks): void
    {
        foreach ($nodes as &$n) {
            switch ($n['t']) {
                case 'block':
                    if (isset($blocks[$n['name']])) {
                        $n['body'] = $blocks[$n['name']];
                    }
                    self::applyBlocks($n['body'], $blocks);
                    break;
                case 'if':
                    foreach ($n['branches'] as &$br) {
                        self::applyBlocks($br['body'], $blocks);
                    }
                    unset($br);
                    self::applyBlocks($n['else'], $blocks);
                    break;
                case 'for':
                    self::applyBlocks($n['body'], $blocks);
                    self::applyBlocks($n['else'], $blocks);
                    break;
            }
        }
        unset($n);
    }

    // ---------- 求值 ----------

    /** @param array<int, array<string, mixed>> $nodes */
    private function evalNodes(array $nodes, string &$out): void
    {
        foreach ($nodes as $n) {
            switch ($n['t']) {
                case 'text':
                    $out .= $n['v'];
                    break;
                case 'var':
                    $val = $this->evalExpr($n['v']);
                    $out .= self::stringify($val, $this->autoescape);
                    break;
                case 'if':
                    $done = false;
                    foreach ($n['branches'] as $br) {
                        $val = $this->evalExpr($br['cond']);
                        if (self::truthy($val)) {
                            $this->evalNodes($br['body'], $out);
                            $done = true;
                            break;
                        }
                    }
                    if (!$done) {
                        $this->evalNodes($n['else'], $out);
                    }
                    break;
                case 'for':
                    $iter = $this->evalBase($n['iter']);
                    $items = self::toSlice($iter);
                    if (count($items) === 0) {
                        $this->evalNodes($n['else'], $out);
                        break;
                    }
                    $saved = $this->vars[$n['var']] ?? null;
                    $had = array_key_exists($n['var'], $this->vars);
                    $total = count($items);
                    $idx = 0;
                    foreach ($items as $item) {
                        $this->vars[$n['var']] = $item;
                        $this->vars['loop'] = [
                            'index'  => $idx + 1,
                            'index0' => $idx,
                            'first'  => $idx === 0,
                            'last'   => $idx === $total - 1,
                        ];
                        $this->evalNodes($n['body'], $out);
                        $idx++;
                    }
                    if ($had) {
                        $this->vars[$n['var']] = $saved;
                    } else {
                        unset($this->vars[$n['var']]);
                    }
                    unset($this->vars['loop']);
                    break;
                case 'include':
                    $name = $n['name'];
                    if (!isset($this->templates[$name])) {
                        throw new \RuntimeException("include: 模板 {$name} 不存在");
                    }
                    if ($this->depth > 32) {
                        throw new \RuntimeException('模板嵌套过深（include/extends）');
                    }
                    $prog = self::parse(self::tokenize($this->templates[$name]));
                    $this->depth++;
                    $this->evalNodes($prog['nodes'], $out);
                    $this->depth--;
                    break;
                case 'block':
                    $this->evalNodes($n['body'], $out);
                    break;
            }
        }
    }

    private function evalExpr(string $expr): mixed
    {
        $parts = self::splitTop($expr, '|');
        $val = $this->evalBase($parts[0]);
        for ($i = 1; $i < count($parts); $i++) {
            $val = $this->applyFilter($val, $parts[$i]);
        }
        return $val;
    }

    private function evalBase(string $expr): mixed
    {
        $expr = trim($expr);
        if ($expr === '') {
            return new JinjaUndefined();
        }
        if (str_starts_with($expr, 'not ')) {
            return !self::truthy($this->evalBase(trim(substr($expr, strlen('not ')))));
        }
        foreach (['>=', '<=', '==', '!=', '>', '<'] as $op) {
            $i = self::findTop($expr, $op);
            if ($i > 0) {
                $left = $this->evalBase(substr($expr, 0, $i));
                $right = $this->evalBase(substr($expr, $i + strlen($op)));
                return self::compare($left, $right, $op);
            }
        }
        if (strlen($expr) >= 2) {
            $first = $expr[0];
            $last = $expr[strlen($expr) - 1];
            if (($first === "'" && $last === "'") || ($first === '"' && $last === '"')) {
                return self::unquote($expr);
            }
        }
        switch ($expr) {
            case 'true':
            case 'True':
                return true;
            case 'false':
            case 'False':
                return false;
            case 'none':
            case 'null':
            case 'None':
                return null;
        }
        if (is_numeric($expr)) {
            return str_contains($expr, '.') ? (float) $expr : (int) $expr;
        }
        return $this->resolvePath($expr);
    }

    private function applyFilter(mixed $v, string $spec): mixed
    {
        [$name, $args] = self::filterSpec($spec);
        switch ($name) {
            case 'upper':
                return mb_strtoupper(self::plain($v));
            case 'lower':
                return mb_strtolower(self::plain($v));
            case 'escape':
            case 'e':
                return new SafeString(self::escape(self::plain($v)));
            case 'safe':
                return new SafeString(self::plain($v));
            case 'default':
            case 'd':
                if ($v instanceof JinjaUndefined || (count($args) > 1 && $args[1] === 'true' && !self::truthy($v))) {
                    if (count($args) > 0) {
                        return $this->evalExpr($args[0]);
                    }
                }
                return $v;
            case 'join':
                $sep = '';
                if (count($args) > 0) {
                    $sep = self::plain($this->evalExpr($args[0]));
                }
                if (is_array($v)) {
                    $parts = [];
                    foreach ($v as $x) {
                        $parts[] = self::plain($x);
                    }
                    return implode($sep, $parts);
                }
                return self::plain($v);
            case 'wordcount':
                $s = trim(self::plain($v));
                return $s === '' ? 0 : count(preg_split('/\s+/', $s));
            case 'striptags':
                // 去 <...> 标签，返回安全串（内部实体不二次转义）
                return new SafeString(preg_replace('/<[^>]*>/', '', self::plain($v)));
            case 'replace':
                $s = self::plain($v);
                if (count($args) >= 2) {
                    return str_replace(self::plain($this->evalExpr($args[0])), self::plain($this->evalExpr($args[1])), $s);
                }
                return $s;
            case 'title':
                return self::title(self::plain($v));
            case 'capitalize':
                $s = self::plain($v);
                if ($s === '') return '';
                return mb_strtoupper(mb_substr($s, 0, 1)) . mb_strtolower(mb_substr($s, 1));
            case 'trim':
                return trim(self::plain($v));
        }
        return $v;
    }

    // Jinja title: 每词首字母大写其余小写；apostrophe/underscore 不算词边界
    private static function title(string $s): string
    {
        $out = '';
        $newWord = true;
        $len = mb_strlen($s);
        for ($i = 0; $i < $len; $i++) {
            $c = mb_substr($s, $i, 1);
            if (preg_match('/[\p{L}\p{N}]/u', $c)) {
                $out .= $newWord ? mb_strtoupper($c) : mb_strtolower($c);
                $newWord = false;
            } elseif ($c === "'" || $c === '_') {
                $out .= $c; // 不重置 newWord
            } else {
                $out .= $c;
                $newWord = true;
            }
        }
        return $out;
    }

    // ---------- 值工具 ----------

    private static function stringify(mixed $v, bool $autoescape): string
    {
        if ($v instanceof SafeString) {
            return $v->value;
        }
        if ($v instanceof JinjaUndefined) {
            return '';
        }
        if ($v === null) {
            return 'None';
        }
        if (is_bool($v)) {
            return $v ? 'True' : 'False';
        }
        if (is_int($v)) {
            return (string) $v;
        }
        if (is_float($v)) {
            return rtrim(rtrim(sprintf('%.14F', $v), '0'), '.');
        }
        if (is_string($v)) {
            return $autoescape ? self::escape($v) : $v;
        }
        if (is_array($v)) {
            return json_encode($v, JSON_UNESCAPED_UNICODE) ?: '';
        }
        return (string) $v;
    }

    private static function plain(mixed $v): string
    {
        if ($v instanceof SafeString) {
            return $v->value;
        }
        if ($v instanceof JinjaUndefined) {
            return '';
        }
        return self::stringify($v, false);
    }

    private static function escape(string $s): string
    {
        return str_replace(
            ['&', '<', '>', '"', "'"],
            ['&amp;', '&lt;', '&gt;', '&#34;', '&#39;'],
            $s
        );
    }

    private static function truthy(mixed $v): bool
    {
        if ($v instanceof JinjaUndefined || $v === null) {
            return false;
        }
        if (is_bool($v)) {
            return $v;
        }
        if (is_string($v)) {
            return $v !== '';
        }
        if (is_int($v) || is_float($v)) {
            return $v != 0;
        }
        if (is_array($v)) {
            return count($v) > 0;
        }
        return true;
    }

    private static function toSlice(mixed $v): array
    {
        if (is_array($v)) {
            return array_values($v);
        }
        if ($v === null || $v instanceof JinjaUndefined) {
            return [];
        }
        return [$v];
    }

    private static function compare(mixed $l, mixed $r, string $op): bool
    {
        if (is_numeric($l) && is_numeric($r)) {
            $lf = (float) $l;
            $rf = (float) $r;
            switch ($op) {
                case '>=': return $lf >= $rf;
                case '<=': return $lf <= $rf;
                case '>':  return $lf > $rf;
                case '<':  return $lf < $rf;
                case '==': return $lf == $rf;
                case '!=': return $lf != $rf;
            }
        }
        $ls = self::plain($l);
        $rs = self::plain($r);
        switch ($op) {
            case '>=': return $ls >= $rs;
            case '<=': return $ls <= $rs;
            case '>':  return $ls > $rs;
            case '<':  return $ls < $rs;
            case '==': return $ls === $rs;
            case '!=': return $ls !== $rs;
        }
        return false;
    }

    private function resolvePath(string $expr): mixed
    {
        $segs = self::pathSegs(trim($expr));
        if (count($segs) === 0) {
            return new JinjaUndefined();
        }
        // 注意：不能用 ?? —— PHP 的 ?? 对「存在但为 null」也返回右侧，
        // 会把 v=null 误判成 undefined（V05 null 应渲染 None）。
        $val = array_key_exists($segs[0], $this->vars)
            ? $this->vars[$segs[0]]
            : new JinjaUndefined();
        for ($i = 1; $i < count($segs); $i++) {
            $val = self::access($val, $segs[$i]);
            if ($val instanceof JinjaUndefined) {
                return $val;
            }
        }
        return $val;
    }

    private static function access(mixed $v, string $key): mixed
    {
        if (is_array($v)) {
            if (array_key_exists($key, $v)) {
                return $v[$key];
            }
            if (is_numeric($key) && array_key_exists((int) $key, $v)) {
                return $v[(int) $key];
            }
        }
        return new JinjaUndefined();
    }

    /** @return array<int, string> */
    private static function pathSegs(string $s): array
    {
        $segs = [];
        $i = 0;
        $n = strlen($s);
        while ($i < $n && (ctype_alnum($s[$i]) || $s[$i] === '_')) {
            $i++;
        }
        if ($i === 0) {
            return [];
        }
        $segs[] = substr($s, 0, $i);
        while ($i < $n) {
            if ($s[$i] === '.') {
                $i++;
                $j = $i;
                while ($j < $n && (ctype_alnum($s[$j]) || $s[$j] === '_')) {
                    $j++;
                }
                if ($j === $i) {
                    return $segs;
                }
                $segs[] = substr($s, $i, $j - $i);
                $i = $j;
            } elseif ($s[$i] === '[') {
                $i++;
                $j = $i;
                $quote = '';
                while ($j < $n) {
                    if ($quote !== '') {
                        if ($s[$j] === $quote) {
                            $quote = '';
                        }
                        $j++;
                        continue;
                    }
                    if ($s[$j] === "'" || $s[$j] === '"') {
                        $quote = $s[$j];
                        $j++;
                        continue;
                    }
                    if ($s[$j] === ']') {
                        break;
                    }
                    $j++;
                }
                if ($j >= $n) {
                    return $segs;
                }
                $inner = trim(substr($s, $i, $j - $i), "'\" ");
                $segs[] = $inner;
                $i = $j + 1;
            } else {
                return $segs;
            }
        }
        return $segs;
    }

    private static function unquote(string $s): string
    {
        $s = trim($s);
        if (strlen($s) >= 2) {
            $first = $s[0];
            $last = $s[strlen($s) - 1];
            if (($first === "'" && $last === "'") || ($first === '"' && $last === '"')) {
                return substr($s, 1, -1);
            }
        }
        return $s;
    }

    /** @return array{0: string, 1: array<int, string>} */
    private static function filterSpec(string $spec): array
    {
        $spec = trim($spec);
        $i = strpos($spec, '(');
        if ($i === false) {
            return [$spec, []];
        }
        $name = trim(substr($spec, 0, $i));
        $j = strrpos($spec, ')');
        if ($j === false || $j < $i) {
            $j = strlen($spec);
        }
        $inner = trim(substr($spec, $i + 1, $j - $i - 1));
        $args = $inner !== '' ? self::splitTop($inner, ',') : [];
        return [$name, $args];
    }

    /** @return array<int, string> */
    private static function splitTop(string $s, string $sep): array
    {
        $parts = [];
        $depth = 0;
        $quote = '';
        $start = 0;
        $n = strlen($s);
        for ($i = 0; $i < $n; $i++) {
            $c = $s[$i];
            if ($quote !== '') {
                if ($c === $quote && ($i === 0 || $s[$i - 1] !== '\\')) {
                    $quote = '';
                }
                continue;
            }
            if ($c === "'" || $c === '"') {
                $quote = $c;
                continue;
            }
            if ($c === '(' || $c === '[') {
                $depth++;
                continue;
            }
            if ($c === ')' || $c === ']') {
                $depth--;
                continue;
            }
            if ($c === $sep && $depth === 0) {
                $parts[] = trim(substr($s, $start, $i - $start));
                $start = $i + 1;
            }
        }
        $parts[] = trim(substr($s, $start));
        return $parts;
    }

    private static function findTop(string $s, string $op): int
    {
        $depth = 0;
        $quote = '';
        $n = strlen($s);
        $ol = strlen($op);
        for ($i = 0; $i + $ol <= $n; $i++) {
            $c = $s[$i];
            if ($quote !== '') {
                if ($c === $quote && ($i === 0 || $s[$i - 1] !== '\\')) {
                    $quote = '';
                }
                continue;
            }
            if ($c === "'" || $c === '"') {
                $quote = $c;
                continue;
            }
            if ($c === '(' || $c === '[') {
                $depth++;
                continue;
            }
            if ($c === ')' || $c === ']') {
                $depth--;
                continue;
            }
            if ($depth === 0 && substr($s, $i, $ol) === $op) {
                return $i;
            }
        }
        return -1;
    }
}
