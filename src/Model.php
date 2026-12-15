<?php

declare(strict_types=1);

namespace Hboot;

use Hboot\Exception\ValidationException;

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
 */
abstract class Model implements \JsonSerializable
{
    /**
     * 字段元数据缓存（按类）。
     *
     * @var array<class-string, array<int, array{name:string,type:?string,nullable:bool,hasDefault:bool}>>
     */
    private static array $schemaCache = [];

    /**
     * 取字段元数据（进程级缓存，避免每次校验都做反射）。
     *
     * @return array<int, array{name:string,type:?string,nullable:bool,hasDefault:bool}>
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
            $schema[] = [
                'name' => $property->getName(),
                'type' => $type instanceof \ReflectionNamedType ? $type->getName() : null,
                'nullable' => $type === null || $type->allowsNull(),
                'hasDefault' => $property->hasDefaultValue(),
            ];
        }

        return self::$schemaCache[$class] = $schema;
    }

    /** 校验并填充字段；返回校验错误列表（空数组表示通过）。 */
    public function validate(array $data): array
    {
        $errors = [];

        foreach (self::schema() as $field) {
            $name = $field['name'];

            if (!array_key_exists($name, $data) || $data[$name] === null) {
                if ($field['nullable'] || $field['hasDefault']) {
                    continue;
                }
                $errors[$name] = 'field required';
                continue;
            }

            try {
                $coerced = self::coerce($data[$name], $field['type'], $field['nullable']);
            } catch (\TypeError $e) {
                $errors[$name] = $e->getMessage();
                continue;
            }
            $this->{$name} = $coerced;
        }

        return $errors;
    }

    /** 从数组构造模型；校验不通过抛 {@see ValidationException}。 */
    public static function fromArray(array $data): static
    {
        $model = new static();
        $errors = $model->validate($data);
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        return $model;
    }

    /** 转为数组（只含已声明的字段）。 */
    public function toArray(): array
    {
        $out = [];
        $reflection = new \ReflectionClass($this);
        foreach ($reflection->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->isStatic()) {
                continue;
            }
            $value = $property->isInitialized($this) ? $property->getValue($this) : null;
            $out[$property->getName()] = $value instanceof \JsonSerializable ? $value->jsonSerialize() : $value;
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
