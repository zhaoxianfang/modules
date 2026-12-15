<?php

declare(strict_types=1);

/**
 * 控制器响应、依赖注入解析器与关键 stub 的回归验证。
 *
 * 覆盖本轮修复：
 *  1. ControllerTrait：json() 保留显式 code=0；success()/error() 返回类型统一；
 *     业务数组进入 data；api_json 结构正确；非 Ajax 无来源页返回 View；
 *  2. Resolver：按签名注入容器依赖、默认值、可空参数；无法解析时报明确异常；
 *  3. controller.attributes.stub 引用的属性类在宿主 Laravel 中真实存在；
 *  4. resource.json-api.stub 可编译、可实例化，toType()/toId() 与父类签名兼容。
 *
 * 运行：php tests/verify_controller_and_stubs.php
 * 退出码：0 全部通过；1 存在失败；2 宿主不可用。
 */

$registerPackageAutoloader = static function (): void {
    spl_autoload_register(static function (string $class): void {
        $prefix = 'zxf\\Modules\\';
        if (! str_starts_with($class, $prefix)) {
            return;
        }
        $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
        $file = '/Users/aha/www/modules/src/'.$relative.'.php';
        if (is_file($file)) {
            require $file;
        }
    }, true, true);
};
$registerPackageAutoloader();

$autoload = '/Users/aha/www/wsf/vendor/autoload.php';
if (! is_file($autoload)) {
    fwrite(STDERR, "SKIP 宿主 vendor 不存在: {$autoload}\n");
    exit(2);
}
require $autoload;
$registerPackageAutoloader();

use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\ResponseFactory;
use Illuminate\View\Factory as ViewFactory;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Routing\Redirector;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Facades\Route;
use Illuminate\View\ViewServiceProvider;
use Illuminate\Routing\RoutingServiceProvider;
use zxf\Modules\Controller\Trait\ControllerTrait;
use zxf\Modules\Support\Resolver;

$pass = 0;
$fail = 0;

function check(string $name, bool $cond, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "PASS  {$name}\n";
    } else {
        $fail++;
        echo "FAIL  {$name} {$detail}\n";
    }
}

// ---------- 轻量容器引导（只装配控制器响应所需服务） ----------
$app = new Container;
Container::setInstance($app);
$app->instance('config', new ConfigRepository([
    'app' => ['url' => 'http://localhost', 'name' => 'Test'],
    'modules' => [],
]));
$request = Request::create('/demo', 'POST', ['is_layer' => 1]);
$request->headers->set('X-Requested-With', 'XMLHttpRequest');
$app->instance('request', $request);

// 视图工厂（View 门面需要）
$app->instance('events', new Illuminate\Events\Dispatcher($app));
$app->bind('view', function ($app) {
    return new ViewFactory(
        $app->make('view.engine.resolver'),
        $app->make('view.finder'),
        $app->make('events')
    );
});
$app->bind('view.engine.resolver', function ($app) {
    $resolver = new Illuminate\View\Engines\EngineResolver;
    $resolver->register('blade', fn () => new Illuminate\View\Engines\CompilerEngine(
        $app->make('blade.compiler'), $app->make('files')
    ));
    $resolver->register('php', fn () => new Illuminate\View\Engines\PhpEngine($app->make('files')));

    return $resolver;
});
$app->singleton('blade.compiler', fn ($app) => new Illuminate\View\Compilers\BladeCompiler(
    $app->make('files'), '/tmp/xf_views_compiled'
));
$app->bind('view.finder', function ($app) {
    $finder = new Illuminate\View\FileViewFinder($app->make('files'), ['/tmp/xf_views']);
    $finder->addNamespace('modules', '/Users/aha/www/modules/resources/views');

    return $finder;
});
$app->bind('files', fn () => new Illuminate\Filesystem\Filesystem);
$app->bind('redirect', fn ($app) => new Redirector(
    new UrlGenerator($app->make('router')->getRoutes(), $request)
));
$app->instance('router', new Illuminate\Routing\Router(
    new Illuminate\Events\Dispatcher($app), $app
));
$app->instance('url', new UrlGenerator($app->make('router')->getRoutes(), $request));
$app->instance('response', new ResponseFactory($app->make('view'), $app->make('redirect')));
$app->instance(Illuminate\Contracts\Routing\ResponseFactory::class, $app->make('response'));
$app->alias('response', Illuminate\Contracts\Routing\ResponseFactory::class);
$app->alias('view', Illuminate\Contracts\View\Factory::class);
Facade::setFacadeApplication($app);
Facade::clearResolvedInstances();

// ============================================================================
//  1. ControllerTrait
// ============================================================================

final class ControllerStub
{
    use ControllerTrait;

    protected Request $request;

    public function __construct(Request $request)
    {
        $this->request = $request;
    }
}

$controller = new ControllerStub($request);

$json = $controller->json(['code' => 0, 'message' => '业务失败']);
check('json() 保留显式 code=0', $json->getData(true)['code'] === 0, json_encode($json->getData(true)));

$jsonDefault = $controller->json(['data' => 1]);
check('json() code 缺省取 HTTP 状态码', $jsonDefault->getData(true)['code'] === 200);
check('json() message 缺省为成功文案', $jsonDefault->getData(true)['message'] === '操作成功');

$jsonErr = $controller->json([], 500);
check('json() 5xx 默认提示为操作失败', $jsonErr->getData(true)['message'] === '操作失败');

$api = $controller->api_json(['id' => 3], 201, 'Created', 201);
$apiData = $api->getData(true);
check('api_json 结构正确', $apiData['code'] === 201 && $apiData['message'] === 'Created' && $apiData['data'] === ['id' => 3]);

$success = $controller->success('保存成功');
check('success() Ajax 返回 JsonResponse', $success instanceof JsonResponse);
$successData = $success->getData(true);
check('success() 负载结构', $successData['code'] === 200 && $successData['message'] === '保存成功');
check('success() is_layer 时不带 url', ! isset($successData['url']));

$successData2 = $controller->success(['list' => [1, 2]])->getData(true);
check('success() 业务数组进入 data 字段', $successData2['data'] === ['list' => [1, 2]]);

$successData3 = $controller->success(['code' => 201, 'message' => '已创建', 'data' => []])->getData(true);
check('success() 完整结构合并', $successData3['code'] === 201 && $successData3['message'] === '已创建');

$errorResp = $controller->error('失败原因');
$errorData = $errorResp->getData(true);
check('error() 返回 500 JSON', $errorResp instanceof JsonResponse && $errorResp->getStatusCode() === 500);
check('error() 业务结构', $errorData['code'] === 500 && $errorData['message'] === '失败原因');

$validator = new class extends Illuminate\Validation\Validator
{
    public function __construct()
    {
    }

    public function errors()
    {
        return new class
        {
            public function first(): string
            {
                return '第一条校验错误';
            }
        };
    }
};
$errorValidator = $controller->error($validator)->getData(true);
check('error() 支持 Validator', $errorValidator['message'] === '第一条校验错误');

$errorException = $controller->error(new RuntimeException('异常文本'))->getData(true);
check('error() 支持 Throwable', $errorException['message'] === '异常文本');

$tables = $controller->dataTables([['id' => 1]], 1, 'boom')->getData(true);
check('dataTables() 带 error 字段', $tables['error'] === 'boom' && $tables['total'] === 1 && $tables['draw'] === 1);

// 非 Ajax 且无来源页 → 返回 View
$plainRequest = Request::create('/demo', 'GET');
$app->instance('request', $plainRequest);
Facade::clearResolvedInstances();
$plainController = new ControllerStub($plainRequest);
$view = $plainController->success('完成');
check('success() 非 Ajax 无来源页返回 View', $view instanceof Illuminate\Contracts\View\View, is_object($view) ? $view::class : gettype($view));

// ============================================================================
//  2. Resolver
// ============================================================================

final class DepA
{
    public string $value = 'A';
}

final class TargetWithDeps
{
    public array $received = [];

    public function initialize(DepA $a, string $label = '默认', ?int $optional = null): void
    {
        $this->received = [$a->value, $label, $optional];
    }

    public function noDeps(int $x, int $y = 5): int
    {
        return $x + $y;
    }
}

$container = new Container;
$container->instance(DepA::class, new DepA);
Container::setInstance($container);

$target = new TargetWithDeps;
Resolver::call($target, 'initialize');
check('Resolver 注入容器依赖 + 默认值 + 可空', $target->received === ['A', '默认', null], json_encode($target->received));

$target3 = new TargetWithDeps;
$sum = Resolver::call($target3, 'noDeps', [3, 4]);
check('Resolver 显式参数优先并透传返回值', $sum === 7);

$missing = Resolver::call($target3, 'notExists');
check('Resolver 方法不存在静默返回 null', $missing === null);

$threw = false;
try {
    Resolver::call($target3, 'noDeps', []);
} catch (InvalidArgumentException $e) {
    $threw = str_contains($e->getMessage(), '$x');
}
check('Resolver 无法解析的必填参数抛出明确异常', $threw);

// ============================================================================
//  3. controller.attributes.stub 属性类必须存在于宿主
// ============================================================================

$stub = (string) file_get_contents('/Users/aha/www/modules/src/Commands/stubs/controller.attributes.stub');
check('controller.attributes.stub 不再引用不存在的 Get/Post', ! str_contains($stub, 'Routing\\Attributes\\Get') && ! str_contains($stub, 'Routing\\Attributes\\Post'));
check('controller.attributes.stub 使用 Controllers\\Middleware', str_contains($stub, 'Illuminate\\Routing\\Attributes\\Controllers\\Middleware'));
check('controller.attributes.stub 使用 Controllers\\Authorize', str_contains($stub, 'Illuminate\\Routing\\Attributes\\Controllers\\Authorize'));
check('宿主存在 Controllers\\Middleware 属性类', class_exists('Illuminate\\Routing\\Attributes\\Controllers\\Middleware'));
check('宿主存在 Controllers\\Authorize 属性类', class_exists('Illuminate\\Routing\\Attributes\\Controllers\\Authorize'));
check('宿主不存在 Routing\\Attributes\\Get（属第三方能力）', ! class_exists('Illuminate\\Routing\\Attributes\\Get'));

$compiled = str_replace(
    ['{{NAMESPACE}}', '{{NAME}}', '{{CLASS}}', '{{BASE_CLASS}}', '{{LOWER_NAME}}', '{{CONTROLLER_SUBNAMESPACE}}'],
    ['Modules', 'Demo', 'DemoController', 'DemoBaseController', 'demo', '\\Web'],
    $stub
);
$tmpAttr = '/tmp/xf_controller_attributes_check.php';
file_put_contents($tmpAttr, $compiled);
exec('php -l '.escapeshellarg($tmpAttr).' 2>&1', $lintOut, $lintCode);
check('controller.attributes.stub 替换后语法合法', $lintCode === 0, implode("\n", $lintOut));
@unlink($tmpAttr);

// ============================================================================
//  4. resource.json-api.stub 与父类签名兼容
// ============================================================================

$resourceStub = (string) file_get_contents('/Users/aha/www/modules/src/Commands/stubs/resource.json-api.stub');
$resourceCompiled = str_replace(
    ['{{NAMESPACE}}', '{{NAME}}', '{{CLASS}}'],
    ['Modules', 'Demo', 'DemoResource'],
    $resourceStub
);
$tmpResource = '/tmp/xf_resource_jsonapi_check.php';
file_put_contents($tmpResource, $resourceCompiled);
exec('php -l '.escapeshellarg($tmpResource).' 2>&1', $resLintOut, $resLintCode);
check('resource.json-api.stub 语法合法', $resLintCode === 0, implode("\n", $resLintOut));
require $tmpResource;
$resourceRef = new ReflectionClass('Modules\\Demo\\Http\\Resources\\DemoResource');
check('JSON:API 资源类可加载', $resourceRef->getName() === 'Modules\\Demo\\Http\\Resources\\DemoResource');
check('JSON:API 资源继承 JsonApiResource', $resourceRef->isSubclassOf('Illuminate\\Http\\Resources\\JsonApi\\JsonApiResource'));
$toType = $resourceRef->getMethod('toType');
check('toType 参数数量与父类一致（1 个 Request）', $toType->getNumberOfParameters() === 1 && $toType->getParameters()[0]->getName() === 'request');
$instance = new Modules\Demo\Http\Resources\DemoResource(['id' => 9]);
check('toType 返回蛇形复数', $instance->toType(Request::create('/')) === 'demos', $instance->toType(Request::create('/')));
check('toId 取主键字符串', $instance->toId(Request::create('/')) === '9');
@unlink($tmpResource);

$parentType = new ReflectionMethod('Illuminate\\Http\\Resources\\JsonApi\\JsonApiResource', 'toType');
check('父类 JsonApiResource::toType 要求 Request 参数（stub 必须同步）', $parentType->getNumberOfParameters() === 1);

// ============================================================================
echo "\n结果: {$pass} PASS / {$fail} FAIL\n";

exit($fail === 0 ? 0 : 1);
