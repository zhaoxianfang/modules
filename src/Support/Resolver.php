<?php

declare(strict_types=1);

namespace zxf\Modules\Support;

use Illuminate\Contracts\Container\Container;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionUnionType;

/**
 * 轻量方法调用解析器（替代 helper.php 中的 after_class_calling）
 *
 * 职责：调用对象的某个方法，并按方法签名自动解析参数（依赖注入）。
 * 例如控制器里的 initialize(Request $request, UserRepository $repo) 会被自动
 * 解析为「容器中的 Request 实例 + 容器中的 UserRepository 实例」。
 *
 * 为何不直接用 Laravel 的 app()->call()：
 *  - app()->call() 要求完整 Foundation 容器（$this->app 上 getClosure 等），
 *    而本包的定位是「最小框架依赖」，裸 Container 场景下要可用；
 *  - 本实现只依赖 Illuminate\Contracts\Container\Container 契约，
 *    参数类型解析失败时按「可空→null / 有默认值→默认值 / 否则报错」收敛。
 *
 * 使用约定：
 *  - 目标方法不存在：静默返回（钩子方法本就是可选的）；
 *  - 参数无法解析：抛出 InvalidArgumentException 并指明参数位置与名称，
 *    不再像旧实现那样把异常整体吞掉导致「钩子悄悄失效」，便于定位。
 */
final class Resolver
{
    private function __construct()
    {
    }

    /**
     * 调用对象方法并自动注入依赖
     *
     * @param  object  $target  目标对象
     * @param  string  $method  方法名（不存在则跳过）
     * @param  array<int, mixed>  $provided  调用方显式提供的参数（按位置对应）
     *
     * @throws \InvalidArgumentException 参数无法解析时抛出
     */
    public static function call(object $target, string $method, array $provided = []): mixed
    {
        if (! method_exists($target, $method)) {
            return null;
        }

        $reflection = new ReflectionMethod($target, $method);
        $arguments = self::resolveParameters($reflection->getParameters(), $provided);

        return $reflection->invokeArgs($target, $arguments);
    }

    /**
     * 解析方法参数列表
     *
     * @param  array<int, ReflectionParameter>  $parameters
     * @param  array<int, mixed>  $provided
     * @return array<int, mixed>
     *
     * @throws \InvalidArgumentException
     */
    private static function resolveParameters(array $parameters, array $provided): array
    {
        $arguments = [];
        $providedIndex = 0;

        foreach ($parameters as $position => $parameter) {
            // 1. 调用方显式提供的值优先（按位置对应，支持 0 / false / '' 等「假值」）
            if ($providedIndex < count($provided)) {
                $arguments[] = $provided[$providedIndex++];

                continue;
            }

            // 2. 可解析为类/接口 → 走容器
            $class = self::classNameFromType($parameter);

            if ($class !== null) {
                $resolved = self::resolveFromContainer($class);

                if ($resolved !== null) {
                    $arguments[] = $resolved;

                    continue;
                }
            }

            // 3. 有默认值 → 用默认值
            if ($parameter->isDefaultValueAvailable()) {
                $arguments[] = $parameter->getDefaultValue();

                continue;
            }

            // 4. 可空 → null
            if ($parameter->allowsNull()) {
                $arguments[] = null;

                continue;
            }

            throw new \InvalidArgumentException(sprintf(
                '无法解析方法参数 #%d $%s（类型: %s）',
                $position + 1,
                $parameter->getName(),
                self::describeType($parameter)
            ));
        }

        return $arguments;
    }

    /**
     * 从参数类型声明中提取可解析的类名
     *
     * 支持 NamedType 与 UnionType（取第一个非内置类类型）。
     */
    private static function classNameFromType(ReflectionParameter $parameter): ?string
    {
        $type = $parameter->getType();

        if ($type instanceof ReflectionNamedType) {
            return $type->isBuiltin() ? null : $type->getName();
        }

        if ($type instanceof ReflectionUnionType) {
            foreach ($type->getTypes() as $child) {
                if ($child instanceof ReflectionNamedType && ! $child->isBuiltin()) {
                    return $child->getName();
                }
            }
        }

        return null;
    }

    /**
     * 从容器解析（容器不存在/未绑定/解析失败时返回 null，交由后续兜底）
     */
    private static function resolveFromContainer(string $class): ?object
    {
        if (! function_exists('app')) {
            return null;
        }

        try {
            $container = app();

            if (! $container instanceof Container) {
                return null;
            }

            if ($container->bound($class)) {
                $resolved = $container->make($class);

                return is_object($resolved) ? $resolved : null;
            }

            // 未显式绑定但类可实例化 → 交给容器自动构建（会递归解析其构造函数依赖）
            if (class_exists($class) && ! (new \ReflectionClass($class))->isAbstract()) {
                $resolved = $container->make($class);

                return is_object($resolved) ? $resolved : null;
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    /**
     * 生成类型描述（用于错误信息）
     */
    private static function describeType(ReflectionParameter $parameter): string
    {
        $type = $parameter->getType();

        if ($type === null) {
            return '无类型声明（未注入容器）';
        }

        return (string) $type;
    }
}
