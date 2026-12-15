<?php

declare(strict_types=1);

namespace zxf\Modules\Support;

use Illuminate\Support\Str;

/**
 * Stub 生成器
 * 提供模板文件处理和变量替换功能
 * 支持完善的变量定义、替换验证和错误检测机制
 * 主要功能：
 * - 从 stub 模板文件生成目标文件
 * - 支持变量替换（如 {{NAME}}, {{NAMESPACE}}, {{LOWER_NAME}} 等）
 * - 自动检测未替换的变量
 * - 支持严格模式（stub 中未定义的变量会报错）
 * - 自动创建必要的目录结构
 */
class StubGenerator
{
    /**
     * 模块名称
     * 格式：StudlyCase（如 Blog）
     */
    protected string $moduleName;

    /**
     * 模块路径
     * 模块的根目录路径
     */
    protected string $modulePath;

    /**
     * 模块命名空间
     * 格式：Modules（即根命名空间）
     */
    protected string $namespace;

    /**
     * Stub 路径
     * 模板文件存储目录
     */
    protected string $stubPath;

    /**
     * 替换变量
     * 存储所有变量名和对应的替换值
     * 格式：['{{NAME}}' => 'Blog', '{{LOWER_NAME}}' => 'blog']
     *
     * @var array<string, mixed>
     */
    protected array $replacements = [];

    /**
     * stub 模板进程内缓存 [path => ['mtime'=>int, 'content'=>string, 'found'=>array<string,int>]]
     *
     * 以文件 mtime 作为失效依据；module:make 生成 30+ 文件时可省下大量重复读盘与正则扫描。
     *
     * @var array<string, array{mtime:int, content:string, found:array<string,int>}>
     */
    protected static array $stubCache = [];

    /**
     * 已按变量名长度降序排好的替换表（null = 需要重新排序）
     *
     * @var array<string, mixed>|null
     */
    private ?array $sortedReplacementsCache = null;

    /**
     * 变量替换统计
     * 用于检测未替换的变量
     * 格式：['{{NAME}}' => ['found' => 5, 'replaced' => 5]]
     *
     * @var array<string, array{found: int, replaced: int}>
     */
    protected array $replacementStats = [];

    /**
     * 已定义的变量白名单
     * 用于验证 stub 中的变量是否有效
     * 严格模式下，stub 中出现的变量必须在白名单中
     *
     * @var array<string, bool>
     */
    protected array $definedVariables = [];

    /**
     * 严格模式
     * 开启后，stub 中未定义的变量会报错
     * 默认开启以确保代码质量
     */
    protected bool $strictMode = true;

    /**
     * 包内置 stub 目录（始终作为自定义 stub 缺失时的兜底）
     */
    protected string $defaultStubPath;

    /**
     * 是否优先使用项目自定义 stub（对应 config('modules.stubs.override')）
     */
    protected bool $allowOverride;

    /**
     * 创建新实例
     *
     * 按 config/modules.php 的两个配置项语义决定行为：
     *  - stubs.override：是否优先使用项目自定义 stub（false 可临时切回包内模板）；
     *  - stubs.strict：严格模式，找不到 stub 直接报错。
     * 并保留「自定义目录不存在时回退包内目录」的兜底。
     *
     * @param  string  $moduleName  模块名称或 ModuleInterface 实例
     * @param  string|null  $modulePath  模块路径（可选，默认从配置读取）
     * @param  string|null  $namespace  模块命名空间（可选，默认从配置读取）
     */
    public function __construct(
        string $moduleName,
        ?string $modulePath = null,
        ?string $namespace = null
    ) {
        $this->moduleName = Str::studly($moduleName);
        $this->modulePath = $modulePath ?? $this->config('modules.path', $this->defaultBasePath()).'/'.$this->moduleName;
        $this->namespace = $namespace ?? $this->config('modules.namespace', 'Modules');

        $this->defaultStubPath = __DIR__.'/../Commands/stubs';

        $customStubPath = (string) $this->config('modules.stubs.path', $this->defaultStubPath);
        $this->allowOverride = (bool) $this->config('modules.stubs.override', true);

        $this->stubPath = ($this->allowOverride && is_dir($customStubPath)) ? $customStubPath : $this->defaultStubPath;

        // 严格模式：stub 中出现未定义变量时告警（默认开启，可用 stubs.strict 关闭）
        $this->strictMode = (bool) $this->config('modules.stubs.strict', true);

        // 初始化默认替换变量
        $this->setReplacements();
    }

    /**
     * 读取配置（本包强调「最小框架依赖」：未启动 Laravel 容器时安全回退默认值）
     */
    protected function config(string $key, mixed $default = null): mixed
    {
        try {
            if (function_exists('config') && function_exists('app') && app()->bound('config')) {
                return config($key, $default);
            }
        } catch (\Throwable) {
            // 容器未就绪：按默认值处理
        }

        return $default;
    }

    /**
     * base_path() 的安全封装（未启动容器时回退到当前工作目录）
     */
    protected function defaultBasePath(): string
    {
        try {
            return function_exists('base_path') ? base_path('Modules') : (getcwd() ?: '.').'/Modules';
        } catch (\Throwable) {
            return (getcwd() ?: '.').'/Modules';
        }
    }

    /**
     * 获取 Stub 路径
     *
     * 逐级回退：自定义 stub 目录 → 包内置 stub 目录。
     * 项目只发布部分 stub 时，其余类型仍回退到包内模板，
     * 不会静默返回「生成失败」。
     *
     * @param  string  $stub  stub文件名
     * @return string 完整的 stub 文件路径（不保证存在，由调用方判断）
     */
    public function getStubPath(string $stub): string
    {
        $stub = ltrim(str_replace('\\', '/', $stub), '/');

        if ($this->stubPath !== $this->defaultStubPath) {
            $custom = $this->stubPath.'/'.$stub;
            if (is_file($custom)) {
                return $custom;
            }
        }

        return $this->defaultStubPath.'/'.$stub;
    }

    /**
     * 设置默认替换变量
     * 自动定义所有常用的stub变量
     * 包括：模块名称的各种变体、命名空间、日期时间等
     */
    protected function setReplacements(): void
    {
        // 整体重建替换表 → 已排序缓存必须失效
        $this->sortedReplacementsCache = null;

        $this->replacements = [
            // === 模块名称相关变量 ===
            '{{NAME}}' => $this->moduleName,                                    // 首字母大写: Blog
            '{{NAME_FIRST_LETTER}}' => substr($this->moduleName, 0, 1),        // 首字母: B
            '{{CAMEL_NAME}}' => Str::camel($this->moduleName),                // 驼峰命名: blog
            '{{LOWER_CAMEL_NAME}}' => lcfirst(Str::camel($this->moduleName)), // 小驼峰命名: blog
            '{{LOWER_NAME}}' => strtolower($this->moduleName),                // 全小写: blog
            '{{UPPER_NAME}}' => strtoupper($this->moduleName),                // 全大写: BLOG
            '{{SLUG_NAME}}' => Str::slug($this->moduleName),                  // 虚线命名: blog-module
            '{{SNAKE_NAME}}' => Str::snake($this->moduleName),               // 蛇形命名: blog

            // === 命名空间相关变量 ===
            '{{NAMESPACE}}' => $this->namespace,                              // 根命名空间: Modules
            '{{MODULE_NAMESPACE}}' => $this->namespace.'\\'.$this->moduleName, // 模块命名空间: Modules\Blog
            '{{EVENT_NAMESPACE}}' => $this->namespace.'\\'.$this->moduleName.'\\Events', // 事件命名空间: Modules\Blog\Events

            // === 路径相关变量 ===
            '{{MODULE_PATH}}' => $this->modulePath,                           // 模块绝对路径

            // === 控制器相关变量 ===
            '{{CONTROLLER_SUBNAMESPACE}}' => '',                               // 控制器子命名空间（动态设置）

            // === 其他常用变量 ===
            '{{CLASS}}' => $this->moduleName,                                  // 类名（动态设置）
            '{{BASE_CLASS}}' => $this->moduleName.'BaseController',            // 基础类名（动态设置）
            '{{DATE}}' => date('Y-m-d'),                                       // 当前日期: 2026-01-19
            '{{YEAR}}' => date('Y'),                                           // 当前年份: 2026
            '{{TIME}}' => date('H:i:s'),                                       // 当前时间: 14:30:45
            '{{DATETIME}}' => date('Y-m-d H:i:s'),                             // 日期时间: 2026-01-19 14:30:45

            // === 路由相关变量 ===
            '{{ROUTE_PREFIX_VALUE}}' => strtolower($this->moduleName),        // 路由前缀值（动态设置）
            '{{ROUTE_NAME_PREFIX_VALUE}}' => '',                                // 路由名称前缀值（动态设置）
            '{{ROUTE_PREFIX_COMMENT}}' => '',                                  // 路由前缀注释（动态设置）
            '{{ROUTE_NAME_PREFIX_COMMENT}}' => '',                              // 路由名称前缀注释（动态设置）

            // === 命令相关变量 ===
            '{{SIGNATURE}}' => '',                                              // 命令签名（动态设置）
            '{{DESCRIPTION}}' => '',                                            // 命令描述（动态设置）

            // === 事件相关变量 ===
            '{{EVENT}}' => '',                                                  // 事件类名（动态设置）

            // === 数据库相关变量 ===
            '{{TABLE}}' => strtolower($this->moduleName),                      // 表名（动态设置）

            // === 版本信息 ===
            '{{VERSION}}' => '1.0.0',                                           // 默认版本号
        ];

        // 将所有变量添加到白名单
        $this->definedVariables = array_fill_keys(array_keys($this->replacements), true);
    }

    /**
     * 添加替换变量
     *
     * @param  string  $key  变量键名（格式：{{VAR_NAME}}）
     * @param  mixed  $value  变量值
     * @return self 支持链式调用
     */
    public function addReplacement(string $key, mixed $value): self
    {
        // 验证变量名格式
        if (! str_starts_with($key, '{{') || ! str_ends_with($key, '}}')) {
            // 自动添加大括号
            $key = '{{'.trim($key, '{}').'}}';
        }

        $this->replacements[$key] = $value;
        $this->definedVariables[$key] = true;

        // 替换表变了 → 已排序缓存失效（否则会按旧顺序替换，导致长短变量名互相覆盖）
        $this->sortedReplacementsCache = null;

        return $this;
    }

    /**
     * 批量添加替换变量
     *
     * @param  array<string, mixed>  $replacements  变量数组
     * @return self 支持链式调用
     */
    public function addReplacements(array $replacements): self
    {
        foreach ($replacements as $key => $value) {
            $this->addReplacement($key, $value);
        }

        return $this;
    }

    /**
     * 获取替换变量
     *
     * @return array<string, mixed> 所有替换变量
     */
    public function getReplacements(): array
    {
        return $this->replacements;
    }

    /**
     * 获取单个替换变量的值
     *
     * @param  string  $key  变量键名
     * @param  mixed  $default  默认值（当变量不存在时）
     * @return mixed 变量值或默认值
     */
    public function getReplacement(string $key, mixed $default = null): mixed
    {
        return $this->replacements[$key] ?? $default;
    }

    /**
     * 检查变量是否已定义
     *
     * @param  string  $key  变量键名
     * @return bool 是否已定义
     */
    public function hasReplacement(string $key): bool
    {
        return isset($this->replacements[$key]);
    }

    /**
     * 设置严格模式
     *
     * @param  bool  $strict  是否开启严格模式
     * @return self 支持链式调用
     */
    public function setStrictMode(bool $strict): self
    {
        $this->strictMode = $strict;

        return $this;
    }

    /**
     * 获取严格模式状态
     *
     * @return bool 是否开启严格模式
     */
    public function isStrictMode(): bool
    {
        return $this->strictMode;
    }

    /**
     * 生成文件
     * 从 stub 模板生成目标文件
     * 自动执行变量替换、目录创建等操作
     *
     * @param  string  $stub  stub 文件名（相对于 stubs 目录）
     * @param  string  $destination  目标文件路径（相对于模块根目录）
     * @param  bool  $overwrite  是否覆盖已存在的文件
     * @return bool 是否成功生成文件
     */
    public function generate(string $stub, string $destination, bool $overwrite = false): bool
    {
        try {
            // 获取 stub 文件的完整路径
            $stubPath = $this->getStubPath($stub);

            // 检查 stub 文件是否存在
            if (! file_exists($stubPath)) {
                return false;
            }

            // 获取 stub 内容并执行变量替换
            $content = $this->getStubContent($stubPath);

            // 获取目标文件的完整路径
            $fullPath = $this->getFullPath($destination);

            // 如果文件已存在且不覆盖，直接返回 false
            if (file_exists($fullPath) && ! $overwrite) {
                return false;
            }

            // 确保目标目录存在（递归创建）
            $directory = dirname($fullPath);
            if (! is_dir($directory)) {
                SafeFilesystem::makeDirectory($directory, 0755, true);
            }

            // 写入文件内容
            return SafeFilesystem::put($fullPath, $content) !== false;
        } catch (\InvalidArgumentException $e) {
            // 非法路径（如含 '..'）属于调用方错误，必须让异常冒泡以给出明确原因，
            // 而不是被降级成一句含糊的「生成失败」
            throw $e;
        } catch (\Throwable $e) {
            // 记录错误但不抛出异常（生成失败绝不应让整个命令流程崩溃）
            $this->report("生成文件失败: {$destination}", [
                'stub' => $stub,
                'error' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return false;
        }
    }

    /**
     * 检查文件是否存在
     */
    public function fileExists(string $destination): bool
    {
        return file_exists($this->getFullPath($destination));
    }

    /**
     * 删除文件
     */
    public function deleteFile(string $destination): bool
    {
        $fullPath = $this->getFullPath($destination);

        if (file_exists($fullPath)) {
            return SafeFilesystem::delete($fullPath);
        }

        return false;
    }

    /**
     * 检查目录是否存在
     */
    public function directoryExists(string $destination): bool
    {
        return is_dir($this->getFullPath($destination));
    }

    /**
     * 获取完整路径
     *
     * @param  string  $path  相对路径
     * @return string 完整路径
     */
    public function getFullPath(string $path): string
    {
        // 归一化分隔符并压缩重复斜杠
        $normalized = preg_replace('#/+#', '/', str_replace('\\', '/', $path)) ?? $path;

        // 防御路径穿越：目标路径中若含 '..'，可能被用于写到模块目录之外
        // （例如把实体名构造成 '../../config/app'）。这里直接拒绝并给出明确原因。
        if (in_array('..', explode('/', $normalized), true)) {
            throw new \InvalidArgumentException(sprintf(
                '非法的目标路径 [%s]：不允许包含 ".."（防止写到模块目录之外）。',
                $path
            ));
        }

        // 绝对路径：历史上 generateFiles() 需要该能力，但绝不允许「绝对路径逃出模块目录」——
        // 调用方一旦传入 /etc/xxx 或 base_path('config/app.php') 就会静默写到模块之外。
        // 因此绝对路径必须先归一化（解软链）确认落在模块根目录内，否则拒绝。
        if (str_starts_with($normalized, '/') || preg_match('#^[A-Za-z]:/#', $normalized) === 1) {
            $root = $this->canonicalizePath($this->modulePath);
            $target = $this->canonicalizePath($normalized);

            // 判定采用「规范路径包含」：归一化（解析软链）后再比较，避免
            // macOS 的 /tmp -> /private/tmp 这类软链造成误判。
            if ($root === null || $target === null
                || ($target !== $root && ! str_starts_with($target, $root.'/'))) {
                throw new \InvalidArgumentException(sprintf(
                    '非法的目标路径 [%s]：绝对路径必须位于模块目录 [%s] 内。',
                    $path,
                    $this->modulePath
                ));
            }

            return $target;
        }

        return rtrim($this->modulePath, '/').'/'.$normalized;
    }

    /**
     * 将绝对路径归一化为真实路径（目标或其父目录可能尚不存在）
     *
     * 逐级向上寻找「最近一个存在的祖先目录」，对其做 realpath 后把剩余片段拼回。
     * 这样即使目标文件/中间目录还没创建，也能得到解软链后的规范路径，
     * 用于「是否在模块目录内」的包含判断（否则 macOS 的 /tmp 软链会误判为越界）。
     */
    private function canonicalizePath(string $path): ?string
    {
        $path = preg_replace('#/+#', '/', str_replace('\\', '/', $path)) ?? $path;

        $real = realpath($path);

        if ($real !== false) {
            return $real;
        }

        $suffix = [];
        $cursor = dirname($path);

        while ($cursor !== '' && $cursor !== '.' && $cursor !== '/') {
            $suffix[] = basename($path);
            $path = $cursor;
            $real = realpath($cursor);

            if ($real !== false) {
                return $real.'/'.implode('/', array_reverse($suffix));
            }

            $cursor = dirname($cursor);
        }

        return null;
    }

    /**
     * 读取 stub 模板（带按 mtime 失效的进程内缓存）
     *
     * module:make 一次生成 30+ 文件，多个文件共用同一份 stub；
     * 每次都读盘 + preg_match_all 全量扫描属于纯重复开销，这里缓存一次。
     * 以 mtime 作为失效依据，编辑器改过 stub 后自动重新读取，不会拿到过期内容。
     *
     * @return array{content:string, found:array<string,int>}
     */
    private function fetchStubTemplate(string $stubPath): array
    {
        $mtime = @filemtime($stubPath);

        if ($mtime !== false
            && isset(self::$stubCache[$stubPath])
            && self::$stubCache[$stubPath]['mtime'] === $mtime) {
            return self::$stubCache[$stubPath];
        }

        $content = SafeFilesystem::get($stubPath);

        $found = [];
        preg_match_all('/\{\{[\w]+\}\}/', $content, $matches);

        foreach ($matches[0] as $variable) {
            $found[$variable] = ($found[$variable] ?? 0) + 1;
        }

        if ($mtime !== false) {
            self::$stubCache[$stubPath] = [
                'mtime' => $mtime,
                'content' => $content,
                'found' => $found,
            ];
        }

        return ['content' => $content, 'found' => $found];
    }

    /**
     * 取「按变量名长度降序」排列的替换表（结果缓存，replacements 变化时自动重排）
     *
     * @return array<string, mixed>
     */
    private function sortedReplacements(): array
    {
        if ($this->sortedReplacementsCache !== null) {
            return $this->sortedReplacementsCache;
        }

        $sorted = $this->replacements;
        uksort($sorted, fn (string $a, string $b): int => strlen($b) - strlen($a));

        return $this->sortedReplacementsCache = $sorted;
    }

    /**
     * 清空进程内 stub 模板缓存（测试用）
     */
    public static function clearTemplateCache(): void
    {
        self::$stubCache = [];
    }

    /**
     * 获取 Stub 内容并替换变量
     * 执行变量替换，并记录替换统计信息
     * 在严格模式下，会检测未替换的变量
     *
     * @param  string  $stubPath  stub文件路径
     * @return string 替换后的内容
     */
    protected function getStubContent(string $stubPath): string
    {
        // ---- 性能：stub 模板内容与变量出现次数做「按 mtime 失效」的进程内缓存 ----
        // module:make 一次会生成 30+ 文件，其中多个文件共用同一份 stub，
        // 每次都 SafeFilesystem::get() 读盘 + preg_match_all() 全量扫描是纯粹的重复 IO 与 CPU 开销。
        $cache = $this->fetchStubTemplate($stubPath);

        $content = $cache['content'];

        // 统计信息：found 来自缓存，replaced 每次替换后重算（替换值可能变）
        $this->replacementStats = [];

        foreach ($cache['found'] as $variable => $times) {
            $this->replacementStats[$variable] = ['found' => $times, 'replaced' => 0];
        }

        // 执行替换（按变量名长度降序排序，防止短变量名干扰长变量名替换）
        // 例如：{{MODULE_NAMESPACE}} 必须在 {{NAMESPACE}} 之前替换，
        // 否则 {{NAMESPACE}} 会先替换 {{MODULE_NAMESPACE}} 中的部分内容
        // 排序结果同样缓存：replacements 未变化时无需重复 uksort。
        $replacements = $this->sortedReplacements();

        foreach ($replacements as $search => $replace) {
            $count = 0;
            $content = str_replace($search, $replace, $content, $count);

            // 记录替换次数
            if (isset($this->replacementStats[$search])) {
                $this->replacementStats[$search]['replaced'] = $count;
            }
        }

        // 严格模式检查
        if ($this->strictMode) {
            $this->validateReplacements($stubPath);
        }

        return $content;
    }

    /**
     * 验证变量替换结果
     * 在严格模式下，检测以下情况：
     * 1. stub中使用了未定义的变量
     * 2. 定义的变量在stub中未被使用
     * 3. 变量值为null或空字符串
     *
     * @param  string  $stubPath  stub文件路径
     */
    protected function validateReplacements(string $stubPath): void
    {
        $errors = [];

        // 检查stub中是否有未替换的变量
        foreach ($this->replacementStats as $variable => $stats) {
            // 如果变量在stub中出现但未被替换
            if ($stats['found'] > 0 && $stats['replaced'] === 0) {
                // 检查变量是否定义且值不为空
                if (! isset($this->replacements[$variable])) {
                    $errors[] = "变量 {$variable} 在stub中出现但未定义";
                } elseif ($this->replacements[$variable] === '' || $this->replacements[$variable] === null) {
                    $errors[] = "变量 {$variable} 的值为空，无法替换";
                } else {
                    $errors[] = "变量 {$variable} 替换失败，可能存在重复或冲突";
                }
            }
        }

        if (! empty($errors)) {
            $stubName = basename($stubPath);
            $message = "Stub [{$stubName}] 变量替换验证失败:\n".implode("\n", $errors);

            $this->report($message, [
                'stub' => $stubName,
                'module' => $this->moduleName,
                'errors' => $errors,
                'stats' => $this->replacementStats,
                'replacements' => array_keys($this->replacements),
            ]);
        }
    }

    /**
     * 记录一条错误日志（容器不可用时静默跳过）。
     *
     * 本包支持脱离完整 Laravel 应用使用（最小框架依赖），
     * 因此此处不能直接调用 logger()/app()：在未启动容器的场景下会抛二次异常，
     * 把「生成失败」这个原本可忽略的问题升级为致命错误。
     *
     * @param  array<string, mixed>  $context
     */
    protected function report(string $message, array $context = []): void
    {
        try {
            if (! function_exists('logger') || ! function_exists('app') || ! app()->bound('log')) {
                return;
            }
            logger()->error($message, $context);
        } catch (\Throwable) {
            // 日志系统不可用时静默忽略，绝不影响主流程
        }
    }

    /**
     * 获取变量替换统计信息
     *
     * @return array<string, array{found: int, replaced: int}> 统计信息
     */
    public function getReplacementStats(): array
    {
        return $this->replacementStats;
    }

    /**
     * 获取所有已定义的变量
     *
     * @return array<string, bool> 已定义的变量列表
     */
    public function getDefinedVariables(): array
    {
        return $this->definedVariables;
    }

    /**
     * 从自定义路径生成文件
     */
    public static function generateFromPath(
        string $stubPath,
        string $destination,
        ?array $replacements = null,
        bool $overwrite = false
    ): bool {
        if (! file_exists($stubPath)) {
            return false;
        }

        self::assertNoTraversal($destination);

        $content = SafeFilesystem::get($stubPath);

        if ($replacements) {
            // 按变量名长度降序排序，防止短变量名干扰长变量名替换
            uksort($replacements, fn (string $a, string $b): int => strlen($b) - strlen($a));
            foreach ($replacements as $search => $replace) {
                $content = str_replace($search, $replace, $content);
            }
        }

        if (file_exists($destination) && ! $overwrite) {
            return false;
        }

        $directory = dirname($destination);
        if (! is_dir($directory)) {
            SafeFilesystem::makeDirectory($directory, 0755, true);
        }

        return SafeFilesystem::put($destination, $content) !== false;
    }

    /**
     * 生成目录结构
     */
    public function generateDirectories(array $directories): void
    {
        foreach ($directories as $directory) {
            $path = $this->modulePath.'/'.$directory;
            self::assertNoTraversal($path);

            if (! is_dir($path)) {
                SafeFilesystem::makeDirectory($path, 0755, true);
            }
        }
    }

    /**
     * 拒绝含 `..` 路径段的目标
     *
     * 供所有「写文件 / 建目录」入口共用，避免每个入口各写一遍判断而漏掉。
     *
     * @throws \InvalidArgumentException
     */
    public static function assertNoTraversal(string $path): void
    {
        if (str_contains($path, "\0")) {
            throw new \InvalidArgumentException("非法路径 [{$path}]：包含空字节。");
        }

        foreach (explode('/', str_replace('\\', '/', $path)) as $segment) {
            if ($segment === '..') {
                throw new \InvalidArgumentException("非法路径 [{$path}]：不允许包含 \"..\"。");
            }
        }
    }

    /**
     * 批量生成文件
     *
     * @return array 生成结果
     */
    public function generateFiles(array $files, bool $overwrite = false): array
    {
        $results = [];

        foreach ($files as $stub => $destination) {
            $fullPath = $this->modulePath.'/'.$destination;
            $results[$destination] = $this->generate($stub, $fullPath, $overwrite);
        }

        return $results;
    }

    /**
     * 获取模块路径
     */
    public function getModulePath(): string
    {
        return $this->modulePath;
    }

    /**
     * 获取模块名称
     *
     * @return string 模块名称
     */
    public function getModuleName(): string
    {
        return $this->moduleName;
    }

    /**
     * 获取模块小写名称
     *
     * @return string 小写的模块名称
     */
    public function getLowerModuleName(): string
    {
        return strtolower($this->moduleName);
    }

    /**
     * 获取模块驼峰名称
     *
     * @return string 驼峰命名的模块名称
     */
    public function getCamelModuleName(): string
    {
        return Str::camel($this->moduleName);
    }

    /**
     * 获取模块命名空间
     *
     * @return string 模块命名空间
     */
    public function getModuleNamespace(): string
    {
        return $this->namespace.'\\'.$this->moduleName;
    }

    /**
     * 获取根命名空间
     *
     * @return string 根命名空间
     */
    public function getNamespace(): string
    {
        return $this->namespace;
    }
}
