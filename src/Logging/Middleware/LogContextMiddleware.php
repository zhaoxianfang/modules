<?php

declare(strict_types=1);

namespace zxf\Modules\Logging\Middleware;

use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log as LogFacade;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;
use zxf\Modules\Logging\Config\LoggingConfig;
use zxf\Modules\Logging\Contracts\RedactorContract;
use zxf\Modules\Logging\LogContext;
use zxf\Modules\Logging\Support\BotDetector;
use zxf\Modules\Logging\Support\BotSignature;
use zxf\Modules\Logging\Support\Redactor;

/**
 * 请求 / 响应上下文中间件（同时是「每个 HTTP 请求写一条请求日志」的执行者）。
 *
 * 生命周期：
 *  - 请求开始：LogContext::reset()，采集丰富请求信息（方法 / URL / 路由 / 控制器 / IP / UA /
 *             来源 / 会话 / 认证用户 / 入参 / 请求头）+ 机器人识别结果，写入 LogContext
 *             并同步进 Context 门面；同时把**已脱敏**的上下文压平为两组 extra 片段
 *             （轻量标量 + 大体积载荷），供后续每条日志零成本注入；
 *  - 请求期间：业务代码的 Log::xxx() 由 DatabaseLogHandler 逐条落库；
 *  - 请求结束：采集最终响应（状态码 / 短语 / 耗时 / 峰值内存 / 响应头 / 响应体），
 *             然后向 database 通道写入一条带 __request__ 标记的**请求日志**。
 *
 * 关键设计：
 *  1. 「每请求一条请求日志」由 LogContext::claimRequestLog() 做幂等守卫，
 *     配合 RequestHandled 兜底，既保证异常请求也会落库，又绝不会重复写两条；
 *  2. 同步采集响应（而非 app()->terminating()），避免 Octane / Swoole 常驻进程下回调跨请求累积；
 *  3. 异常路径（$next 抛出）同样走 finish()，保证 5xx 请求也有日志；
 *  4. 命中 logging.db.skip_paths 名单（健康检查 / 调试面板 / Livewire 轮询等）时置跳过标记，
 *     请求日志与业务日志一并不落库；
 *  5. 脱敏统一交由 Redactor（全模块唯一事实来源），避免与落库侧口径不一致。
 *
 * 仅 HTTP 模式生效；CLI 无请求上下文，database 通道默认不落库（见 DatabaseLogHandler）。
 */
class LogContextMiddleware
{
    private LoggingConfig $config;

    private RedactorContract $redactor;

    // 注意：类型必须是【契约】而不是 Redactor 具体类。
    // 若写成 `?Redactor`，容器会优先 make(Redactor::class) 解析成功（final 类 + 全默认参数），
    // 使下面的 ?? 分支永不执行，自定义 sensitive_keys / max_field_length 被静默丢弃。
    // 用契约则与 LoggingServiceProvider 注册的单例天然对齐，同时保留手工 new 的兜底。
    public function __construct(?RedactorContract $redactor = null)
    {
        $this->config = LoggingConfig::fromConfig();
        $this->redactor = $redactor ?? new Redactor($this->config->sensitiveKeys, $this->config->maxFieldLength);
    }

    /**
     * @return mixed
     */
    public function handle(Request $request, Closure $next)
    {
        // 每次请求开始时重置上下文（含去重集合），避免 Octane / Swoole 常驻进程跨请求串味
        LogContext::reset();
        LogContext::setStart(microtime(true));

        // 跳过名单：命中则请求日志与业务日志一律不落库
        LogContext::setSkipped($this->config->isSkippedPath($request->path()));

        // 构建请求上下文：任何失败都绝不影响主业务流程（只是少记录一些上下文），
        // 故整体包裹 try/catch，确保日志采集异常不会中断正常请求。
        try {
            [$context, $baseExtra, $payloadExtra] = $this->buildRequestContext($request);
            LogContext::setRequest($context, $baseExtra, $payloadExtra);
        } catch (Throwable) {
            LogContext::setRequest([], [], []);
        }

        // 同步到 Laravel Context 门面（其他日志通道 / 处理器可共享同一上下文）。
        // 注意：Laravel 13 的 LogManager 会给每个通道自动挂 ContextLogProcessor，
        // 把 Context::all() 全量注入每条日志的 extra —— 因此这里必须注入【脱敏后】的副本，
        // 否则 url/referer 中的 ?token= 等凭证会经此旁路明文进入所有通道日志。
        try {
            Context::add('request', $this->redactContext(LogContext::getRequest()));
        } catch (Throwable) {
            // Context 门面不可用时静默跳过（不影响主流程）
        }

        try {
            $response = $next($request);
        } catch (Throwable $e) {
            // 异常路径：此刻尚未经过异常处理器的 render()，$response 还不存在，
            // 若在这里用 null 响应写日志，只能记下状态码/堆栈，拿不到「给用户看的异常页面」。
            // 因此只暂存异常并原样抛出；由 RequestHandled 兜底监听在内核渲染完成后，
            // 用最终响应（异常页面 HTML / JSON 错误体）补写完整日志。
            //
            // RequestHandled 是 Illuminate\Foundation\Http\Kernel::handle() 在
            // reportException + renderException 之后必定派发的内核级事件，
            // 其 $event->response 对异常请求而言正是用户实际看到的异常页面。
            // 这样既不重复渲染异常（性能无损），又能把异常页面与 exception_* 详情写进同一行。
            LogContext::setPendingException($e);

            throw $e;
        }

        $this->finish($request, $response, null);

        return $response;
    }

    /**
     * 兜底入口：由 RequestHandled 监听在「中间件未写出请求日志」时调用。
     *
     * 与 handle() 中的 finish() 共用同一套幂等守卫与逻辑，因此：
     *  - 正常路径已写 → 本方法直接返回（不会出现第二条日志）；
     *  - 中间件漏写 → 用 RequestHandled 携带的最终响应补写。
     */
    public function finishForSafetyNet(Request $request, mixed $response): void
    {
        // 把暂存的异常一并交给 finish()，使兜底路径也能把异常详情落到请求日志行。
        $this->finish($request, $response, LogContext::pendingException());
    }

    /**
     * 请求结束处理：采集响应 → 写入本请求唯一的请求日志。
     *
     * @param  mixed  $response  正常响应（任意具备 getStatusCode()/headers 的响应对象）；异常路径为 null
     * @param  Throwable|null  $error  下游抛出的异常（若存在）
     */
    protected function finish(Request $request, mixed $response, ?Throwable $error): void
    {
        // 跳过名单命中的请求：不采集、不落库，也必须让兜底监听判定为「已处理」，
        // 否则 RequestHandled 会凭空造出一条与「跳过」语义矛盾的记录。
        if (LogContext::isSkipped()) {
            LogContext::claimRequestLog();

            return;
        }

        // 幂等守卫：中间件 + RequestHandled 兜底，两处都调用也只会写一条
        if (LogContext::requestLogWritten()) {
            return;
        }

        try {
            $this->captureResponse($request, $response, $error);

            // 幂等标记的占用交给落库处理器（write() 内 claimRequestLog）：
            // 只有真正走到落库才置位。若在这里先置位，一旦 captureResponse() 抛异常，
            // 汇总行一条都没写，兜底又会因「已写」直接返回，
            // 该请求的日志彻底消失且无任何痕迹。
        } catch (Throwable) {
            // 采集失败不影响主流程；由 RequestHandled 兜底再试一次
        }
    }

    /**
     * 构建请求上下文（Laravel 13+ 丰富的请求信息）。
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, mixed>}
     *                                                                                          [原始上下文, 轻量 extra 片段, 大体积载荷 extra 片段]
     */
    protected function buildRequestContext(Request $request): array
    {
        $route = $request->route();
        $routeName = $route?->getName();
        $controller = $route?->getActionName(); // "App\Http\Controllers\X@method" 或 "Closure"

        // 会话 ID：仅在「会话已启动」时读取，绝不主动调用 session()->getId() 去强制启动会话。
        //
        // 关键点：session()->getId() 内部会启动会话，从而强制为「本不需要会话」的请求
        // （如 stateless API、纯接口调用）创建一个会话；框架随后在响应体已发送后
        // 保存该会话并设置 Set-Cookie，触发 "Cannot modify header information" 警告。
        // hasSession() 仅判断会话实例是否已存在，不会启动会话；
        // 从而避免为无会话请求强制创建/保存会话，从源头消除上述警告。
        $sessionId = null;
        try {
            if ($request->hasSession()) {
                $sessionId = $request->session()->getId();
            }
        } catch (Throwable) {
            // 无会话（如 stateless API）时忽略
        }

        $user = null;
        try {
            $u = $request->user();
            if ($u !== null) {
                $user = [
                    'id' => $u->getAuthIdentifier(),
                    'type' => $u::class,
                ];
            }
        } catch (Throwable) {
            // 未认证时忽略
        }

        // 模块名称：优先使用宿主应用提供的 module_name() 助手（由 zxf/modules 的 helper.php 注入，
        // 返回当前路由所属的小写蛇形模块名）。传入 true 取小写下划线形式。
        $moduleName = null;
        try {
            if (function_exists('module_name')) {
                $moduleName = module_name(true) ?: null;
            }
        } catch (Throwable) {
            $moduleName = null;
        }

        // 机器人 / 自动化客户端识别（含脱壳伪装与各语言 HTTP 脚本指纹）
        $bot = $this->detectBot($request);

        // 完整采集「请求侧数据」：查询串（GET 的主要入参）+ 请求体（表单 / JSON / 原始文本）
        // + 上传文件元信息，并统一脱敏。三路分开记录、语义清晰，避免同名键互相覆盖。
        // 上传文件只记录可排查的元数据（字段名 / 文件名 / 大小 / MIME），
        // 绝不把文件内容读入内存或写进日志，兼顾「完整记录」与「低资源占用」。
        $input = [];
        $headers = [];
        if ($this->config->captureRequestBody) {
            $query = $request->query->all();
            $body = $this->collectRequestBody($request);
            $files = $this->collectUploadFileMeta($request);

            if ($query !== []) {
                $input['_query'] = $query;
            }
            // 请求体参数保持顶层，兼容既有后台对 request_input 的展示习惯
            foreach ($body as $bodyKey => $bodyValue) {
                $input[$bodyKey] = $bodyValue;
            }
            if ($files !== []) {
                $input['_files'] = $files;
            }

            $input = $this->redactor->maskArray($input);
            $headers = $this->redactor->maskHeaders($request->headers->all());
        }

        $context = [
            'method' => $request->method(),
            'url' => $request->fullUrl(),
            'path' => $request->path(),
            'route' => $routeName,
            'controller' => ($controller === 'Closure' || $controller === null) ? null : $controller,
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'referer' => $request->header('referer'),
            'session_id' => $sessionId,
            'module_name' => $moduleName,
            'is_crawler' => $bot->isCrawler,
            'bot' => $bot,
            'user' => $user,
            'input' => $input,
            'headers' => $headers,
        ];

        // 轻量片段：每条日志都注入（纯标量，数组合并成本极低）
        $baseExtra = [
            'request_method' => $context['method'],
            // fullUrl() 含 query string。?token= / ?password= / ?api_key= 这类凭证若在这里
            // 存明文，落库侧的脱敏只是"最终补偿"，而**绕过中间件写出的其它日志**
            // （stack 通道的 line/json formatter 会直接拿到 baseExtra 的未脱敏值）
            // 就会把凭证写进日志文件。旁路泄露比主路更隐蔽，因此源头就脱敏。
            'request_url' => $this->redactor->maskText((string) $context['url']),
            'request_path' => $context['path'],
            'request_route' => $context['route'],
            'request_controller' => $context['controller'],
            'request_ip' => $context['ip'],
            'request_user_agent' => $context['user_agent'],
            // referer 同样可能携带 ?token=
            'request_referer' => $context['referer'] === null ? null : $this->redactor->maskText((string) $context['referer']),
            'request_session_id' => $sessionId,
            'module_name' => $moduleName,
            'is_crawler' => $bot->isCrawler,
            'bot_type' => $bot->type,
            'bot_score' => $bot->score,
            'bot_client' => $bot->client,
        ];

        if ($user !== null) {
            $baseExtra['user_id'] = $user['id'];
            $baseExtra['user_type'] = $user['type'];
        }

        return [$context, $baseExtra, [
            'request_input' => $input === [] ? null : $input,
            'request_headers' => $headers === [] ? null : $headers,
        ]];
    }

    /**
     * 采集请求体入参，兼容三种常见载荷形态（由调用方在写方法时调用）：
     *  1. 表单 / multipart：$request->request->all()（Symfony ParameterBag）；
     *  2. JSON：$request->json()->all()（Laravel 会解析 php://input，request bag 为空）；
     *  3. 其它原始载荷（text/plain、XML 等）：$request->getContent() 后按 maxBodyLength 截断。
     *
     * 关键点：原实现只取 $request->request->all()，导致 JSON 接口（现代 API 主流）的
     * 整个请求体、以及 GET 的查询串都不入库 —— 与「完整记录请求数据」目标相悖。
     * 查询串在 buildRequestContext 中单独以 _query 采集；此处专注请求体。
     *
     * @return array<string, mixed>
     */
    protected function collectRequestBody(Request $request): array
    {
        if (! in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return [];
        }

        // 统一读取一次 Content-Type（小写），后续 multipart / JSON 判定共用，避免重复访问头容器。
        $contentType = strtolower((string) $request->headers->get('Content-Type'));

        // 1) 表单参数（含 multipart 的非文件字段）
        $form = $request->request->all();
        if ($form !== []) {
            return $form;
        }

        // 2) JSON 请求体：不单纯依赖 $request->isJson()（各 Symfony 版本对 +json 结构化后缀
        //    判定口径不一，部分版本返回 false，使整段 JSON 载荷退化成 _raw、字段结构丢失）。
        //    以 content-type 正则为准，同时覆盖裸 application/json 与 problem+json / vnd.api+json。
        //    json() 解析为空时手动 decode 兜底，确保「完整记录请求数据」不因版本差异打折扣。
        if (preg_match('#application/(?:[a-z0-9][a-z0-9.\-]*\+)?json#i', $contentType) === 1) {
            $json = $request->json()->all();
            if (! is_array($json) || $json === []) {
                $rawForJson = $request->getContent();
                // 载荷体积保护：超大伪 JSON 直接走下方 _raw 截断分支，
                // 避免对攻击者可控的超大 body 再做一次 json_decode 造成内存翻倍。
                if (is_string($rawForJson)
                    && $rawForJson !== ''
                    && strlen($rawForJson) <= max(1, $this->config->maxBodyLength) * 4) {
                    $decoded = json_decode($rawForJson, true);
                    $json = is_array($decoded) ? $decoded : [];
                }
            }
            if (is_array($json) && $json !== []) {
                return $json;
            }
        }

        // 3) 原始请求体：multipart 上传的二进制载荷绝不采集（文件元信息由
        //    collectUploadFileMeta() 单独负责），否则会把整个文件二进制写进日志、形成资源放大。
        if (str_contains($contentType, 'multipart/')) {
            return [];
        }

        // 先截断再交给上层脱敏，避免对超大载荷做无谓处理。
        // 用 mb_strcut 按字节裁剪，防止多字节字符被从中间劈开产生非法 UTF-8。
        $raw = $request->getContent();
        if (! is_string($raw) || $raw === '') {
            return [];
        }

        return ['_raw' => mb_strcut($raw, 0, max(1, $this->config->maxBodyLength), 'UTF-8')];
    }

    /**
     * 采集上传文件的元信息（不读取文件内容）。
     *
     * 只记录字段名 / 客户端文件名 / 字节数 / MIME / 扩展名，足以定位「谁在何时传了什么文件」，
     * 又绝不把文件二进制读入内存或写进日志表，满足低资源占用要求。
     * 文件名来自客户端、可能含敏感信息或超长内容，交由上层 Redactor 统一脱敏 + 截断。
     *
     * @return array<int, array<string, mixed>>
     */
    protected function collectUploadFileMeta(Request $request): array
    {
        $out = [];
        try {
            $files = $request->allFiles();
            if ($files === []) {
                return [];
            }

            // allFiles() 对 name[] 多文件返回嵌套数组，这里递归解析到每个 UploadedFile
            $walk = static function (mixed $node, string $field) use (&$walk, &$out): void {
                if (is_array($node)) {
                    foreach ($node as $key => $child) {
                        $walk($child, $field === '' ? (string) $key : $field.'.'.$key);
                    }

                    return;
                }
                if (! is_object($node) || ! method_exists($node, 'getClientOriginalName')) {
                    return;
                }
                $meta = [
                    'field' => $field,
                    'name' => $node->getClientOriginalName(),
                    'size' => method_exists($node, 'getSize') ? $node->getSize() : null,
                    'mime_type' => method_exists($node, 'getClientMimeType') ? $node->getClientMimeType() : null,
                ];
                $out[] = array_filter($meta, static fn ($v): bool => $v !== null && $v !== '');
            };
            $walk($files, '');
        } catch (Throwable) {
            // 文件元信息采集失败不影响主流程
        }

        return $out;
    }

    /**
     * 生成「脱敏后的上下文副本」，用于写入 Laravel Context 门面。
     *
     * 为什么必须单独做一份：
     *  - LogContext 内的原始 context 供本模块内部使用（语义完整）；
     *  - 而 Laravel 13 的 LogManager 会给每个通道自动挂 ContextLogProcessor，
     *    把 Context::all() 全量注入每条日志的 extra —— 若把含 ?token= 的 url /
     *    referer 原样写进 Context，凭证会经此旁路明文进入所有日志通道。
     *
     * 只处理「自由文本可能携带凭证」的字段（url / referer），其余字段本就已脱敏或非敏感。
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function redactContext(array $context): array
    {
        foreach (['url', 'referer', 'body', 'content'] as $key) {
            if (isset($context[$key]) && is_string($context[$key])) {
                $context[$key] = $this->redactor->maskText($context[$key]);
            }
        }

        return $context;
    }

    /**
     * 机器人 / 自动化客户端识别（可被应用层覆盖以接入自有规则）。
     */
    protected function detectBot(Request $request): BotSignature
    {
        $cached = LogContext::bot();
        if ($cached !== null) {
            return $cached;
        }

        // 与静态入口 detectBotSignature() 共用同一实现（配置口径天然一致）
        $signature = self::detectBotSignature($request, $this->config);
        LogContext::setBot($signature);

        return $signature;
    }

    /**
     * 是否为爬虫 / 机器人请求（兼容入口，内部统一走 {@see self::detectBotSignature()}）。
     *
     * @param  Request  $request  当前请求
     */
    public static function detectCrawler(Request $request): bool
    {
        try {
            return self::detectBotSignature($request)->isCrawler;
        } catch (Throwable) {
            // 极端情况下（如 headers 结构异常）保守按爬虫处理，绝不抛错影响主流程
            return true;
        }
    }

    /**
     * 返回完整的机器人识别结果（供应用层复用，遵循与中间件相同的配置口径）。
     *
     * 与 {@see self::detectBot()} 共用同一实现，避免「静态入口不读配置」造成
     * 调用方与中间件得到相反判定（如已关闭检测时静态入口仍返回 isCrawler=true）。
     */
    public static function detectBotSignature(Request $request, ?LoggingConfig $config = null): BotSignature
    {
        $config ??= LoggingConfig::fromConfig();

        if (! $config->botEnabled) {
            return new BotSignature(false, BotSignature::TYPE_HUMAN, 0, ['bot-detection-disabled']);
        }

        try {
            $signature = BotDetector::detect(
                $request->userAgent(),
                $request->headers->all(),
                $request->path(),
                $config->botThreshold,
            );
        } catch (Throwable) {
            return BotSignature::human();
        }

        if (! $config->botMarkUnknownUa && $signature->type === BotSignature::TYPE_NO_UA) {
            return BotSignature::human();
        }

        return $signature;
    }

    /**
     * 捕获最终响应结果（Laravel 13+ 的响应信息）。
     *
     * @param  mixed  $response  响应对象（Symfony Response / 任意兼容对象 / null）
     * @param  Throwable|null  $error  下游抛出的异常（若存在）
     */
    protected function captureResponse(Request $request, mixed $response, ?Throwable $error = null): void
    {
        // 守卫：若响应内容已经发送（headers_sent = true），则不再采集响应。
        // 此时任何日志采集都无意义，且可避免在「输出已开始」的状态下再次触碰会话 / 触发
        // "Cannot modify header information - headers already sent" 类问题。
        //
        // 必须排除 CLI / phpdbg：这两个 SAPI 不使用 HTTP 头，但 headers_sent()
        // 在**任何输出之后**都会返回 true。artisan 命令、队列 worker、测试脚本
        // 一旦打印过内容（进度条、提示、FAIL 信息……），不加区分的判断会让
        // 该守卫把后续所有响应采集全部吞掉。
        if (! LogContext::isCliSapi() && headers_sent()) {
            return;
        }

        // 耗时：优先用中间件记录的请求开始时间；
        // 都拿不到时返回 0（而不是用「当前时间戳 × 1000」——
        // 那会得到 1.7e12 这种量级的值，远超 unsignedInteger 列上限 4294967295，
        // PostgreSQL / MySQL 会直接拒绝写入，日志整体丢失）。
        $startedAt = LogContext::getStart();
        if ($startedAt <= 0.0 && defined('LARAVEL_START')) {
            $startedAt = (float) constant('LARAVEL_START');
        }
        $duration = $startedAt > 0.0 ? (microtime(true) - $startedAt) * 1000 : 0.0;
        $duration = max(0.0, min($duration, 4294967295.0));
        $memory = memory_get_peak_usage(true) / 1024 / 1024;

        $code = self::resolveStatusCode($response, $error);
        $statusText = self::resolveReasonPhrase($response, $code);

        $maxBody = $this->config->maxBodyLength;
        $body = null;

        // 统一从响应中取出 Content-Type。
        // Laravel / Symfony 的 Response 以「headers 属性」（ResponseHeaderBag 实例）暴露头信息，
        // 而**不是** headers() 方法；method_exists($response, 'headers') 对真实 Response 恒为 false，
        // 若用该写法取 Content-Type 会得到 null，进而使 shouldCaptureBody(null) 返回 false、
        // 响应体永不采集、response_content（JSON 数据 / 视图响应）恒为空。
        // 故此处同时兼容「headers 属性」与「headers() 方法」两种形态。
        $headerBag = self::resolveHeaderBag($response);
        $contentType = ($headerBag !== null && method_exists($headerBag, 'get'))
            ? $headerBag->get('content-type')
            : null;

        // 此处**不**按 Illuminate\Http\Response 收窄类型：
        // Laravel 的 JSON 接口通常返回 JsonResponse（并非 Illuminate\Http\Response 子类），
        // 若仅按 Illuminate\Http\Response 判断，会导致 JSON 响应的响应体永远无法采集，
        // 使 response_content（JSON 数据）恒为 null。
        // 任意具备 getContent() 且属于文本类（text/html / application/json …）的响应均可采集。
        if ($this->config->captureResponseBody
            && $this->shouldCaptureBody($contentType)
            && $response !== null
            && method_exists($response, 'getContent')
        ) {
            $raw = $response->getContent();
            $body = is_string($raw) ? mb_substr($raw, 0, $maxBody) : null;
        }

        // 响应内容语义化：视图页面响应记录「视图页面地址」（视图名），JSON 响应记录「JSON 数据」。
        // 其它类型（重定向、文件下载、纯文本等）不记录到 response_content，避免存储无意义的冗余内容。
        $responseContent = self::resolveResponseContent($response, $contentType, $body);

        // 与请求上下文同理：该数组会被 Context 门面经 ContextLogProcessor 注入所有通道日志的 extra，
        // 因此 headers / body / content 必须在源头脱敏（不能依赖落库侧的二次脱敏）。
        //
        // 性能：JSON 响应下 response_content 与 body 是同一段文本，只脱敏一次、两处复用；
        // 省掉对同一段最长 20000 字符文本重复跑 5 条正则的开销。
        $maskedBody = $body === null ? null : $this->redactor->maskText($body);
        $maskedContent = null;
        if ($responseContent !== null) {
            $maskedContent = ($responseContent === $body)
                ? $maskedBody
                : $this->redactor->maskText($responseContent);
        }

        $data = [
            'code' => $code,
            'status' => $statusText,
            'duration_ms' => (int) round($duration),
            'memory_mb' => round($memory, 2),
            'headers' => $this->redactor->maskHeaders(
                ($headerBag !== null && method_exists($headerBag, 'all')) ? $headerBag->all() : []
            ),
            'body' => $maskedBody,
            'content' => $maskedContent,
        ];

        LogContext::setResponse($data);
        try {
            // $data 在构造时已完成脱敏（headers/body/content），无需再经 redactContext()
            // 重复脱敏一遍 —— 那会对已脱敏文本再跑一轮正则，纯属浪费。
            // 这里直接注入即可，request 侧因 url/referer 为原始值才需要 redactContext()。
            Context::add('response', $data);
        } catch (Throwable) {
            // 忽略
        }

        // 向 database 通道写入本次请求的**请求日志**：DatabaseLogHandler 识别到
        // __request__ 标记后应用「每请求恰好一条」的幂等守卫，并把这行落库。
        try {
            $req = LogContext::getRequest();
            $msg = sprintf(
                '%s %s → %d %s (%.1f ms, %.1f MB)',
                $req['method'] ?? '?',
                $req['path'] ?? '/',
                $code,
                $statusText,
                $data['duration_ms'],
                $data['memory_mb']
            );

            // 异常请求：把 Throwable 作为 context['exception'] 一并写入，
            // DatabaseLogHandler::trace() 会据此提取 exception_class / exception_message /
            // file / trace 独立列，使「异常页面响应体」与「异常详情」落在同一行请求日志，
            // 一次检索即可完整复盘一次 5xx。非异常请求不注入，保持 context 干净。
            $logContext = [LogContext::REQUEST_LOG_FLAG => true];
            if ($error !== null) {
                $logContext['exception'] = $error;
            }

            LogFacade::channel('database')->info($msg, $logContext);
        } catch (Throwable) {
            // 数据库通道未就绪时静默跳过（由 RequestHandled 兜底再试一次）
        }
    }

    /**
     * 是否值得捕获响应体（仅文本类响应，避免二进制 / 大体积）。
     *
     * 结构化后缀 MIME（RFC 6839）必须一并覆盖：现代 API 广泛返回
     * application/problem+json（RFC 7807 错误体）、application/vnd.api+json（JSON:API）、
     * application/hal+json、application/ld+json、application/atom+xml 等。
     * 原实现只认裸 application/json / application/xml，导致这些响应体
     * 与「给用户看的错误数据」全部丢失 —— 与「完整记录所有响应数据」的目标相悖。
     * 用 (?:[a-z0-9][a-z0-9.\-]*\+)? 可选前缀同时兼容裸类型与 +json / +xml 后缀。
     */
    protected function shouldCaptureBody(?string $ct): bool
    {
        if ($ct === null) {
            return false;
        }

        return (bool) preg_match(
            '#(text/html|application/(?:[a-z0-9][a-z0-9.\-]*\+)?json|text/plain|application/(?:[a-z0-9][a-z0-9.\-]*\+)?xml|text/xml|text/csv)#i',
            $ct
        );
    }

    /**
     * 解析「响应内容」语义字段（写入 logs.response_content）。
     * 规则：
     *   - JSON 响应（content-type 含 application/json）：记录 JSON 数据（即响应体原文，已截断）。
     *   - 视图页面响应（原始内容为 Illuminate\Contracts\View\View）：记录视图页面地址（视图名）。
     *   - 其它（重定向 / 文件 / 纯文本 / 无原始内容）：返回 null，不冗余存储。
     * 声明为 public static：不依赖实例状态（仅基于入参推导），便于单元测试直接调用，
     * 也便于在需要时于其它上下文复用。
     *
     * @param  mixed  $response  响应对象
     * @param  string|null  $contentType  响应 Content-Type
     * @param  string|null  $body  已截断的响应体（JSON 场景复用）
     */
    public static function resolveResponseContent($response, ?string $contentType, ?string $body): ?string
    {
        // 1) JSON：记录 JSON 数据本身。
        //    与 shouldCaptureBody() 同口径覆盖 +json 结构化后缀（problem+json / vnd.api+json 等），
        //    否则这类响应虽采集了 body，response_content 却恒为 null，业务数据视图缺失。
        if ($contentType !== null
            && preg_match('#application/(?:[a-z0-9][a-z0-9.\-]*\+)?json#i', $contentType) === 1
            && $body !== null && $body !== '') {
            return $body;
        }

        // 2) 视图页面：记录视图名（页面地址）
        if (is_object($response) && method_exists($response, 'getOriginalContent')) {
            $original = $response->getOriginalContent();
            if ($original instanceof View) {
                return $original->getName();
            }
        }

        return null;
    }

    /**
     * 解析响应状态码（异常路径下从 HttpException 取状态码）。
     */
    private static function resolveStatusCode(mixed $response, ?Throwable $error): int
    {
        if ($response !== null && method_exists($response, 'getStatusCode')) {
            return (int) $response->getStatusCode();
        }

        if ($error instanceof HttpExceptionInterface) {
            return (int) $error->getStatusCode();
        }

        return $error !== null ? 500 : 200;
    }

    /**
     * 解析状态短语（无响应对象时使用标准 HTTP 短语表）。
     */
    private static function resolveReasonPhrase(mixed $response, int $code): string
    {
        if ($response !== null && method_exists($response, 'getReasonPhrase')) {
            $phrase = (string) $response->getReasonPhrase();

            return $phrase !== '' ? mb_substr($phrase, 0, 50) : self::phrase($code);
        }

        return self::phrase($code);
    }

    /**
     * HTTP 状态短语：直接复用 Symfony Response 的完整 IANA 标准表
     * （不另行维护一份，避免与框架重复且缺项/过期）。
     */
    private static function phrase(int $code): string
    {
        $text = \Symfony\Component\HttpFoundation\Response::$statusTexts[$code] ?? null;

        return is_string($text) && $text !== '' ? mb_substr($text, 0, 50) : 'Unknown';
    }

    /**
     * 取响应头容器（兼容 ResponseHeaderBag 属性与 headers() 方法两种形态）。
     *
     * @return mixed
     */
    private static function resolveHeaderBag(mixed $response)
    {
        if ($response === null) {
            return null;
        }

        // 形参是 mixed，因此 $response 可能是**数组或标量**：
        //  - property_exists() 对数组/标量会抛 TypeError
        //    （PHP 8: property_exists(): Argument #1 ($object_or_class) must be
        //     of type object|string, array given）
        //  - 数组上做 `$response->headers` 同样致命
        // 即便 is_object() 通过，读取未声明的 public 属性也可能触发
        // 魔术 __get 而产生副作用。
        //
        // 现在按「对象 → 属性 → 方法」的顺序做完整类型收敛，
        // 任何非对象输入直接返回 null，绝不抛异常。
        if (! is_object($response)) {
            return null;
        }

        // ① 属性式（Symfony Response 的 $response->headers 是 HeaderBag 实例）
        if (property_exists($response, 'headers')) {
            $bag = $response->headers ?? null;

            if ($bag !== null && ! is_callable($bag)) {
                return $bag;
            }
        }

        // ② 方法式（Laravel JsonResponse::headers() 等）
        if (method_exists($response, 'headers')) {
            try {
                $bag = $response->headers();

                if ($bag !== null) {
                    return $bag;
                }
            } catch (Throwable) {
                // 读取响应头失败不应影响日志写入
            }
        }

        // ③ 兜底：Symfony Response::headers 可能通过 __get 暴露
        if (method_exists($response, '__get') || property_exists($response, 'headers')) {
            try {
                $bag = $response->headers ?? null;

                return is_object($bag) || is_array($bag) ? $bag : null;
            } catch (Throwable) {
                return null;
            }
        }

        return null;
    }
}
