<?php

declare(strict_types=1);

namespace Pboot;

use Pboot\Attribute\Field;
use Pboot\Exception\ValidationException;

/**
 * 数据模型。
 *
 * <p>对应 FastAPI 的 Pydantic {@code BaseModel}：用类型声明字段，
 * 框架在进入控制器前完成校验与转换，校验不过直接返回 422。</p>
 *
 * <pre>{@code
 * class Item extends Model {
 *     public string $name;          // 必填
 *     public int $qty = 0;          // 有默认值，可省略
 *     public ?string $note = null;  // 可空
 * }
 * }</pre>
 *
 * <p>字段级约束用 {@see Field} 属性声明；嵌套模型会递归校验。</p>
 *
 * @phpstan-consistent-constructor
 */
abstract class Model implements \JsonSerializable
{
    /**
     * 字段元数据缓存（按类）。
     *
     * @var array<class-string, array<int, array{name:string,type:?string,nullable:bool,hasDefault:bool,field:?Field}>>
     */
    private static array $schemaCache = [];

    /**
     * 取字段元数据（进程级缓存，避免每次校验都做反射）。
     *
     * @return array<int, array{name:string,type:?string,nullable:bool,hasDefault:bool,field:?Field}>
     */
    private static function schema(): array
    {
        $class = static::class;
        if (isset(self::$schemaCache[$class])) {
            return self::$schemaCache[$class];
        }

        $schema = [];
        foreach ((new \ReflectionClass($class))->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->isStatic()) {
                continue;
            }
            $type = $property->getType();
            $field = $property->getAttributes(Field::class)[0] ?? null;
            $schema[] = [
                'name' => $property->getName(),
                'type' => $type instanceof \ReflectionNamedType ? $type->getName() : null,
                'nullable' => $type === null || $type->allowsNull(),
                'hasDefault' => $property->hasDefaultValue(),
                'field' => $field?->newInstance(),
                'itemModel' => self::itemModelOf($property),
            ];
        }

        return self::$schemaCache[$class] = $schema;
    }

    /**
     * 从属性的 {@code @var} 注解里解析数组元素类型。
     *
     * <p>{@code @var array<int, OrderItemInput>} → {@code OrderItemInput}，
     * 用于把数组里的每个元素转成对应模型并递归校验（对应 Pydantic 的 {@code list[Item]}）。</p>
     */
    private static function itemModelOf(\ReflectionProperty $property): ?string
    {
        $doc = $property->getDocComment();
        if ($doc === false) {
            return null;
        }

        // PHP 单引号里 \\\\ 才是正则中的一个字面反斜杠（支持 Foo\Bar  fully-qualified 名）
        if (preg_match('/@var\s+array\s*<[^>]*,\s*([A-Za-z_][A-Za-z0-9_\\\\]*)/', $doc, $matches) !== 1) {
            return null;
        }

        $candidate = trim($matches[1], '\\');
        // 短类名 → 当前命名空间优先，再走 use 别名映射（与属性类型解析保持一致）
        if (!class_exists($candidate)) {
            $namespace = $property->getDeclaringClass()->getNamespaceName();
            $qualified = $namespace !== '' ? $namespace . '\\' . $candidate : $candidate;
            if (class_exists($qualified)) {
                $candidate = $qualified;
            } else {
                $file = $property->getDeclaringClass()->getFileName();
                $aliases = [];
                if ($file !== false && preg_match_all('/^use\s+([^;]+);/m', (string) file_get_contents($file), $mm) > 0) {
                    foreach ($mm[1] as $use) {
                        $parts = preg_split('/\s+as\s+/i', trim($use));
                        $aliases[end($parts)] = $parts[0];
                    }
                }
                $short = strstr($candidate, '\\', true) ?: $candidate;
                if (isset($aliases[$short])) {
                    $candidate = $aliases[$short] . substr($candidate, strlen($short));
                }
            }
        }

        return is_subclass_of($candidate, self::class) ? $candidate : null;
    }

    /**
     * 校验并填充字段；返回校验错误列表（空数组表示通过）。
     *
     * <p>错误项结构与 Pydantic 对齐：{@code ['loc' => [...], 'msg' => ..., 'type' => ...]}。</p>
     *
     * @param array<string, mixed> $data
     * @param array<int, string> $loc 字段位置（嵌套时逐级追加）
     * @return array<int, array{loc: array<int, string>, msg: string, type: string}>
     */
    public function validate(array $data, array $loc = []): array
    {
        $errors = [];

        foreach (self::schema() as $field) {
            $name = $field['name'];
            $path = [...$loc, $name];

            if (!array_key_exists($name, $data) || $data[$name] === null) {
                if ($field['nullable'] || $field['hasDefault']) {
                    continue;
                }
                $errors[] = self::error($path, 'field required', 'missing');
                continue;
            }

            // 嵌套模型：递归校验
            $typeName = $field['type'];
            if ($typeName !== null && is_subclass_of($typeName, Model::class)) {
                $nested = $data[$name];
                if (!is_array($nested)) {
                    $errors[] = self::error($path, 'Input should be a valid object', 'model_type');
                    continue;
                }
                $nestedModel = new $typeName();
                foreach ($nestedModel->validate($nested, $path) as $nestedError) {
                    $errors[] = $nestedError;
                }
                $this->{$name} = $nestedModel;
                continue;
            }

            try {
                $coerced = self::coerce($data[$name], $typeName, $field['nullable']);
            } catch (\TypeError $e) {
                $errors[] = self::error($path, $e->getMessage(), 'value_error');
                continue;
            }

            // 数组元素：转成对应模型并递归校验
            $itemModel = $field['itemModel'] ?? null;
            if ($itemModel !== null && is_array($coerced)) {
                $items = [];
                foreach ($coerced as $index => $item) {
                    if (!is_array($item)) {
                        $errors[] = self::error(
                            [...$path, (string) $index],
                            'Input should be a valid object',
                            'model_type'
                        );
                        continue;
                    }
                    /** @var Model $itemInstance */
                    $itemInstance = new $itemModel();
                    foreach ($itemInstance->validate($item, [...$path, (string) $index]) as $itemError) {
                        $errors[] = $itemError;
                    }
                    $items[] = $itemInstance;
                }
                $coerced = $items;
            }

            if ($field['field'] !== null) {
                $constraintError = self::checkConstraints($coerced, $field['field'], $path);
                if ($constraintError !== null) {
                    $errors[] = $constraintError;
                    continue;
                }
            }

            $this->{$name} = $coerced;
        }

        return $errors;
    }

    /**
     * 从数组构造模型；校验不通过抛 {@see ValidationException}。
     */
    public static function fromArray(array $data): static
    {
        $model = new static();
        $errors = $model->validate($data);
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        return $model;
    }

    /**
     * 构造一条校验错误。
     *
     * @param array<int, string> $loc
     * @return array{loc: array<int, string>, msg: string, type: string}
     */
    private static function error(array $loc, string $msg, string $type): array
    {
        return ['loc' => $loc, 'msg' => $msg, 'type' => $type];
    }

    /**
     * 字段约束检查。
     *
     * @param array<int, string> $path
     * @return array{loc: array<int, string>, msg: string, type: string}|null
     */
    private static function checkConstraints(mixed $value, Field $field, array $path): ?array
    {
        $error = static fn (string $msg, string $type): array => [
            'loc' => $path,
            'msg' => $msg,
            'type' => $type,
        ];

        if (is_string($value)) {
            $length = mb_strlen($value);
            if ($field->minLength !== null && $length < $field->minLength) {
                return $error(
                    sprintf('String should have at least %d characters', $field->minLength),
                    'string_too_short'
                );
            }
            if ($field->maxLength !== null && $length > $field->maxLength) {
                return $error(
                    sprintf('String should have at most %d characters', $field->maxLength),
                    'string_too_long'
                );
            }
            if ($field->pattern !== null) {
                $pattern = $field->pattern;
                if (!str_starts_with($pattern, '/')) {
                    $pattern = '/' . str_replace('/', '\/', $pattern) . '/';
                }
                if (preg_match($pattern, $value) !== 1) {
                    return $error(
                        sprintf('String should match pattern %s', $pattern),
                        'string_pattern_mismatch'
                    );
                }
            }
            // 邮箱（行为规范 W11 ✓）
            if ($field->email === true && preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]+$/', $value) !== 1) {
                return $error('value is not a valid email address', 'value_error.email');
            }
        }

        // 枚举（行为规范 W11 ✓）
        if ($field->oneof !== null && !in_array($value, $field->oneof, true)) {
            return $error(
                sprintf('Input should be one of %s', implode(', ', array_map(
                    static fn (mixed $item): string => (string) $item,
                    $field->oneof
                ))),
                'oneof'
            );
        }

        if (is_int($value) || is_float($value)) {
            if ($field->ge !== null && $value < $field->ge) {
                return $error(
                    sprintf('Input should be greater than or equal to %s', $field->ge),
                    'greater_than_equal'
                );
            }
            if ($field->gt !== null && $value <= $field->gt) {
                return $error(
                    sprintf('Input should be greater than %s', $field->gt),
                    'greater_than'
                );
            }
            if ($field->le !== null && $value > $field->le) {
                return $error(
                    sprintf('Input should be less than or equal to %s', $field->le),
                    'less_than_equal'
                );
            }
            if ($field->lt !== null && $value >= $field->lt) {
                return $error(
                    sprintf('Input should be less than %s', $field->lt),
                    'less_than'
                );
            }
        }

        if (is_array($value)) {
            $count = count($value);
            if ($field->minItems !== null && $count < $field->minItems) {
                return $error(
                    sprintf('List should have at least %d items', $field->minItems),
                    'too_short'
                );
            }
            if ($field->maxItems !== null && $count > $field->maxItems) {
                return $error(
                    sprintf('List should have at most %d items', $field->maxItems),
                    'too_long'
                );
            }
        }

        return null;
    }

    /**
     * JSON Schema（OpenAPI 用）。
     *
     * <p>字段类型、可空性、必填性与 {@see Field} 约束都会体现在 schema 里，
     * 生成的文档与实际校验规则一致。</p>
     */
    public static function jsonSchema(): array
    {
        $properties = [];
        $required = [];

        foreach (self::schema() as $field) {
            $typeName = $field['type'];

            // 嵌套模型：引用它自己的 schema
            if ($typeName !== null && is_subclass_of($typeName, Model::class)) {
                $properties[$field['name']] = ['$ref' => '#/components/schemas/' . self::schemaName($typeName)];
                if (!$field['nullable'] && !$field['hasDefault']) {
                    $required[] = $field['name'];
                }
                continue;
            }

            $property = ['type' => self::jsonType($typeName)];
            if ($field['nullable']) {
                $property['nullable'] = true;
            }

            $constraint = $field['field'];
            if ($constraint !== null) {
                if ($constraint->description !== null) {
                    $property['description'] = $constraint->description;
                }
                if ($constraint->minLength !== null) {
                    $property['minLength'] = $constraint->minLength;
                }
                if ($constraint->maxLength !== null) {
                    $property['maxLength'] = $constraint->maxLength;
                }
                if ($constraint->ge !== null) {
                    $property['minimum'] = $constraint->ge;
                }
                if ($constraint->le !== null) {
                    $property['maximum'] = $constraint->le;
                }
                if ($constraint->gt !== null) {
                    $property['exclusiveMinimum'] = $constraint->gt;
                }
                if ($constraint->lt !== null) {
                    $property['exclusiveMaximum'] = $constraint->lt;
                }
                if ($constraint->pattern !== null) {
                    $property['pattern'] = $constraint->pattern;
                }
                if ($constraint->minItems !== null) {
                    $property['minItems'] = $constraint->minItems;
                }
                if ($constraint->maxItems !== null) {
                    $property['maxItems'] = $constraint->maxItems;
                }
            }

            $properties[$field['name']] = $property;
            if (!$field['nullable'] && !$field['hasDefault']) {
                $required[] = $field['name'];
            }
        }

        return [
            'type' => 'object',
            'properties' => $properties,
            'required' => $required,
        ];
    }

    /**
     * schema 名（短类名）。
     *
     * @param class-string|null $class 目标类（默认当前类）
     */
    public static function schemaName(?string $class = null): string
    {
        $parts = explode('\\', $class ?? static::class);
        return (string) end($parts);
    }

    /** PHP 类型 → JSON Schema 类型。 */
    private static function jsonType(?string $typeName): string
    {
        return match ($typeName) {
            'int' => 'integer',
            'float' => 'float',
            'bool' => 'boolean',
            'string' => 'string',
            'array', 'iterable' => 'array',
            default => 'string',
        };
    }

    /** 转为数组（只含已声明的字段）。 */
    public function toArray(): array
    {
        $out = [];
        foreach (self::schema() as $field) {
            $value = $this->{$field['name']} ?? null;
            $out[$field['name']] = $value instanceof \JsonSerializable ? $value->jsonSerialize() : $value;
        }
        return $out;
    }

    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /**
     * 类型转换：做 FastAPI/Pydantic 那套宽松转换（数字字符串转数字、"true"/"1" 转布尔）。
     *
     * @throws \TypeError 类型不匹配
     */
    private static function coerce(mixed $value, ?string $typeName, bool $nullable): mixed
    {
        if ($value === null) {
            if ($nullable) {
                return null;
            }
            throw new \TypeError('null is not allowed');
        }

        return match ($typeName) {
            'int' => is_int($value)
                ? $value
                : (is_numeric($value) ? (int) $value : throw new \TypeError('Input should be a valid integer')),
            'float' => is_float($value)
                ? $value
                : (is_numeric($value) ? (float) $value : throw new \TypeError('Input should be a valid number')),
            'string' => is_string($value)
                ? $value
                : (is_scalar($value) ? (string) $value : throw new \TypeError('Input should be a valid string')),
            'bool' => is_bool($value)
                ? $value
                : (in_array($value, [1, '1', 'true', 'on', 'yes'], true)
                    ? true
                    : (in_array($value, [0, '0', 'false', 'off', 'no', ''], true)
                        ? false
                        : throw new \TypeError('Input should be a valid boolean'))),
            'array', 'iterable' => is_array($value)
                ? $value
                : throw new \TypeError('Input should be a valid array'),
            default => $value,
        };
    }
}
