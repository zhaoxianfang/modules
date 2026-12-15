<?php

declare(strict_types=1);

namespace zxf\Modules\Controller;

use Illuminate\Auth\Access\Gate as AuthGate;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use zxf\Modules\Controller\Trait\ControllerTrait;
use zxf\Modules\Support\Resolver;

/**
 * 扩展基础控制器
 *
 * 生命周期（在控制器中间件管道中执行，此时 auth / session 等中间件已生效）：
 *   构造 → before() → initialize()
 *
 * `initialize()` / `before()` 支持依赖注入（参数声明类名即从容器解析），
 * 可用于「需要认证用户」的初始化，而无需写构造函数。
 *
 * 说明：生命周期钩子通过控制器中间件闭包触发——它在路由分发时执行，
 * 早于控制器方法、晚于路由中间件（含 auth），保证依赖已就绪。
 */
class BaseController extends Controller
{
    use ControllerTrait;

    /**
     * 授权门面/实例引用
     *
     * 约定用法：
     *   $this->gate::authorize('update', $post);                      // 默认用户
     *   $this->gate::forUser(auth('admin')->user())->authorize(...);  // 指定用户
     *
     * 默认在 initHandle() 中绑定为 Gate 门面类名（门面支持静态转发）；
     * 子类也可在 initialize() 中替换为注入的 Gate 实例。
     */
    protected string|null|Gate|AuthGate $gate = null;

    /**
     * 当前请求实例（由控制器中间件注入，保证 auth 等中间件已执行）
     */
    protected Request $request;

    public function __construct()
    {
        // 最后执行的中间件：此时路由中间件（含 auth）均已跑完
        $this->middleware(function (Request $request, \Closure $next) {
            $this->request = $request;

            $this->initHandle($request);
            Resolver::call($this, 'before');
            Resolver::call($this, 'initialize');

            return $next($request);
        });
    }

    /**
     * 初始化句柄（子类可覆写，例如注入自定义 Gate 实例）
     */
    protected function initHandle(Request $request): void
    {
        $this->gate ??= Gate::class;
    }
}
