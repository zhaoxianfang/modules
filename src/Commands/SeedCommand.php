<?php

declare(strict_types=1);

namespace zxf\Modules\Commands;

use Illuminate\Console\Command;
use zxf\Modules\Commands\Concerns\EscapesConsoleOutput;
use zxf\Modules\Contracts\ModuleInterface;
use zxf\Modules\Facades\Module;

/**
 * 模块数据填充命令
 * 执行指定模块或全部模块的数据填充器（Seeder）。
 * 参照 nWidart/laravel-modules 的 SeedCommand 设计：
 * - 支持 --class 选项单独运行某个 Seeder 类
 * - 自动从模块配置发现 seeder
 * - 回退到约定命名：{ModuleName}DatabaseSeeder
 * - 支持 --database 和 --force 选项
 * 使用示例：
 *   php artisan module:seed Blog                           # 运行 Blog 模块所有 Seeder
 *   php artisan module:seed Blog --class=PostSeeder        # 运行指定 Seeder
 *   php artisan module:seed Blog --class=UsersTableSeeder  # 运行指定 Seeder
 *   php artisan module:seed                                # 运行所有模块的 Seeder
 */
class SeedCommand extends Command
{
    use EscapesConsoleOutput;

    /**
     * 命令签名
     *
     * @var string
     */
    protected $signature = 'module:seed
                            {module? : 模块名称（可选，不指定则运行所有已启用模块）}
                            {--class= : 指定特定的 Seeder 类名（仅类名，不含命名空间）}
                            {--database= : 指定数据库连接}
                            {--force : 强制运行，不提示确认}';

    /**
     * 命令描述
     *
     * @var string
     */
    protected $description = '运行指定模块或所有模块的数据填充器';

    /**
     * 执行命令
     */
    public function handle(): int
    {
        $moduleName = $this->argument('module');

        if ($moduleName) {
            return $this->seedModule($moduleName);
        }

        return $this->seedAllModules();
    }

    /**
     * 运行指定模块的数据填充
     */
    protected function seedModule(string $moduleName): int
    {
        $module = Module::find($moduleName);

        if (! $module) {
            $this->components->error("模块 [{$this->esc($moduleName)}] 不存在。");
            $this->components->info('提示：使用 \'php artisan module:list\' 查看所有可用模块');

            return Command::FAILURE;
        }

        if (! $module->isEnabled()) {
            $this->components->warn("模块 [{$this->esc($moduleName)}] 未启用，跳过。");

            return Command::SUCCESS;
        }

        $this->components->info("正在运行模块 [{$this->esc($moduleName)}] 的数据填充...");

        $specificClass = $this->option('class');

        if ($specificClass) {
            return $this->runSpecificSeeder($module, $specificClass);
        }

        return $this->runAllModuleSeeders($module);
    }

    /**
     * 运行所有已启用模块的数据填充
     */
    protected function seedAllModules(): int
    {
        $modules = Module::allEnabled();

        if (empty($modules)) {
            $this->components->warn('没有已启用的模块。');

            return Command::SUCCESS;
        }

        // 如果有 --class 选项，拒绝全模块模式（避免在所有模块运行同一个 Seeder）
        $specificClass = $this->option('class');
        if ($specificClass) {
            $this->components->error('使用 --class 选项时必须指定模块名称。');
            $this->components->info("提示：php artisan module:seed <模块名> --class={$specificClass}");

            return Command::FAILURE;
        }

        $this->components->info('正在运行所有已启用模块的数据填充...');
        $this->newLine();

        $totalSuccess = 0;
        $totalFail = 0;
        $totalSkipped = 0;

        foreach ($modules as $module) {
            // 先探测一次 Seeder 清单，再把结果透传给 runAllModuleSeeders()：
            // 既用于区分「跳过（无 Seeder）」与「成功/失败」，
            // 也避免 discoverSeeders()（内含 glob + 目录扫描）被执行两遍。
            $seeders = $this->discoverSeeders($module);

            if ($seeders === []) {
                $totalSkipped++;

                continue;
            }

            $result = $this->runAllModuleSeeders($module, $seeders);

            if ($result === Command::SUCCESS) {
                $totalSuccess++;
            } else {
                $totalFail++;
            }
        }

        $this->newLine();
        $summary = "数据填充完成：{$totalSuccess} 个模块成功";
        if ($totalSkipped > 0) {
            $summary .= "，{$totalSkipped} 个模块无数据填充器（已跳过）";
        }
        if ($totalFail > 0) {
            $summary .= "，{$totalFail} 个模块失败";
        }
        $this->components->info($summary);

        return $totalFail === 0 ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * 运行指定的 Seeder 类
     * 拼接模块完整命名空间：{namespace}\{ModuleName}\Database\Seeders\{ClassName}
     *
     * @param  ModuleInterface  $module
     * @param  string  $className  仅类名（如 PostSeeder）
     */
    protected function runSpecificSeeder($module, string $className): int
    {
        // --class 只允许单个合法标识符：含 \ / .. 等字符会拼出非法类名或路径,
        // 既可能是用户误用，也可能被用来探测 / 构造意外的类名。
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $className) !== 1) {
            $this->error("数据填充器类名 [{$this->esc($className)}] 格式不合法");
            $this->line('提示：--class 只能是单个类名（如 PostSeeder），不要带命名空间或路径');

            return Command::FAILURE;
        }

        // 拼接完整类名：Modules\Blog\Database\Seeders\PostSeeder
        $fullClass = $module->getClassNamespace().'\\Database\\Seeders\\'.$className;

        if (! class_exists($fullClass)) {
            $this->error("数据填充器 [{$this->esc($fullClass)}] 不存在。");
            $this->line('提示：确保文件位于 '.$module->getPath('Database/Seeders/'.$className.'.php'));

            return Command::FAILURE;
        }

        $this->line("  类名: {$this->esc($fullClass)}");

        return $this->callDbSeed($fullClass);
    }

    /**
     * 运行模块的所有 Seeder
     * 发现策略（参照 nWidart）：
     * 1. 优先：模块配置文件中的 seeds 数组（完整类名）
     * 2. 回退：扫描 Database/Seeders 目录下的所有 .php 文件（PSR-4 约定命名）
     *
     * @param  ModuleInterface  $module
     */
    protected function runAllModuleSeeders($module, ?array $seeders = null): int
    {
        $seeders ??= $this->discoverSeeders($module);

        if ($seeders === []) {
            $this->components->warn("模块 [{$this->esc($module->getName())}] 没有数据填充器，跳过。");

            return Command::SUCCESS;
        }

        $this->components->info('  发现 '.count($seeders).' 个数据填充器');

        $hasFailures = false;
        foreach ($seeders as $seederClass) {
            $result = $this->callDbSeed($seederClass);
            if ($result !== Command::SUCCESS) {
                $hasFailures = true;
            }
        }

        return $hasFailures ? Command::FAILURE : Command::SUCCESS;
    }

    /**
     * 发现模块的 Seeder 类列表
     *
     * @param  ModuleInterface  $module
     * @return array<int, string>
     */
    protected function discoverSeeders($module): array
    {
        // 策略 1：从模块配置文件读取 seeds 数组（nWidart 兼容）
        $config = $module->getModuleConfig();
        if (isset($config['seeds']) && is_array($config['seeds'])) {
            $seeders = [];
            foreach ($config['seeds'] as $class) {
                if (is_string($class) && class_exists($class)) {
                    $seeders[] = $class;
                }
            }
            if (! empty($seeders)) {
                return $seeders;
            }
        }

        // 策略 2：扫描 Database/Seeders 目录
        $seederPath = $module->getSeedersPath();

        if (! is_dir($seederPath)) {
            return [];
        }

        $files = glob($seederPath.DIRECTORY_SEPARATOR.'*.php');
        if (empty($files)) {
            return [];
        }

        $seeders = [];
        foreach ($files as $file) {
            $className = basename($file, '.php');
            $fullClass = $module->getClassNamespace().'\\Database\\Seeders\\'.$className;

            if (class_exists($fullClass)) {
                $seeders[] = $fullClass;
            }
        }

        return $seeders;
    }

    /**
     * 调用 Laravel 原生 db:seed 命令
     *
     * @param  string  $fullClass  完整的 Seeder 类名（含命名空间）
     */
    protected function callDbSeed(string $fullClass): int
    {
        $params = [
            '--class' => $fullClass,
        ];

        if ($database = $this->option('database')) {
            $params['--database'] = $database;
        }

        if ($this->option('force')) {
            $params['--force'] = true;
        }

        try {
            $exitCode = $this->call('db:seed', $params);

            // 子命令失败（非 0 退出码）必须透传，否则调用方会误判为成功
            return $exitCode === Command::SUCCESS ? Command::SUCCESS : Command::FAILURE;
        } catch (\Throwable $e) {
            $this->error("运行数据填充器 [{$this->esc($fullClass)}] 失败: ".$e->getMessage());

            return Command::FAILURE;
        }
    }
}
