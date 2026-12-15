<?php

declare(strict_types=1);

namespace zxf\Modules\Controller\Trait;

use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Validator;
use Throwable;

/**
 * 控制器通用响应 Trait
 *
 * 面向 Blade + Ajax 混合页面的统一响应层：
 *  - Ajax / expectsJson 请求：返回统一结构 JSON（code / message / data / url / wait）
 *  - 普通请求：成功/失败回跳上一页并带 flash 消息；无站内来源页时渲染模块错误页
 *
 * 设计约束：
 *  - 不依赖构造函数注入（基类已提供 $this->request，未注入时回退容器解析）；
 *  - 所有分支都有明确返回类型，避免「有时 View 有时 JsonResponse」让调用方无法约束。
 */
trait ControllerTrait
{
    /**
     * 返回上一页并带上错误信息
     *
     * @param  mixed  $errors  错误信息「字符串、数组、Exception」
     */
    public function backWithError(mixed $errors = '出错啦!'): RedirectResponse
    {
        return redirect()->back()->withInput()->withErrors($errors);
    }

    /**
     * 返回上一页并带上成功提示
     */
    public function backWithSuccess(string $info = ''): RedirectResponse
    {
        return redirect()->back()->withInput()->with('success', $info);
    }

    /**
     * 输出统一结构 JSON 响应
     *
     * `code` 缺省时取 HTTP 状态码；调用方显式传入（含 0）则保留原值，
     * 早期用 empty() 判断会把 code=0 这类「业务失败码」误改成 HTTP 状态码。
     */
    public function json(array $data = [], int $status = 200, string $jumpUrl = '', int $wait = 3): JsonResponse
    {
        if (! array_key_exists('code', $data) || $data['code'] === null || $data['code'] === '') {
            $data['code'] = $status;
        }

        // message 缺省时按 HTTP 状态码语义给默认提示（保持早期行为：成功文案「操作成功」）
        if (empty($data['message'])) {
            $data['message'] = $status >= 400 ? '操作失败' : '操作成功';
        }

        if ($jumpUrl !== '') {
            $data['url'] = $jumpUrl;
            $data['wait'] = $wait;
        }

        return response()->json($data, $status);
    }

    /**
     * 输出标准 API 结构（code / message / data）
     */
    public function api_json(array $data = [], int $code = 200, string $message = '成功', int $status = 200): JsonResponse
    {
        return $this->json([
            'code' => $code,
            'message' => $message,
            'data' => $data,
        ], $status);
    }

    /**
     * DataTables 服务器端分页响应
     *
     * @param  array  $list  当前页数据
     * @param  int  $total  总记录数
     * @param  string  $errorMsg  错误信息
     */
    public function dataTables(array $list = [], int $total = 0, string $errorMsg = ''): JsonResponse
    {
        $draw = (int) $this->resolveRequest()->input('draw', 1);

        $payload = ['rows' => $list, 'total' => $total, 'draw' => $draw];

        if ($errorMsg !== '') {
            $payload['error'] = $errorMsg;
        }

        return $this->json($payload);
    }

    /**
     * 统一成功响应
     *
     * @param  string|array  $resp  字符串=提示语；数组=业务数据或含 code/message 的完整结构
     */
    public function success(string|array $resp = '', string $jumpUrl = ''): JsonResponse|RedirectResponse|View
    {
        $data = ['code' => 200, 'message' => '操作成功'];

        if (is_string($resp)) {
            if ($resp !== '') {
                $data['message'] = $resp;
            }
        } else {
            $data = $this->mergeResponsePayload($data, $resp);
        }

        return $this->respond($data, 200, $jumpUrl, true);
    }

    /**
     * 统一失败响应
     */
    public function error(string|array|Validator|Throwable $resp = '', string $jumpUrl = ''): View|JsonResponse|RedirectResponse
    {
        if ($resp instanceof Validator) {
            $resp = $resp->errors()->first() ?: '操作失败';
        }

        if ($resp instanceof Throwable) {
            $resp = $resp->getMessage() ?: '操作失败';
        }

        $data = ['code' => 500, 'message' => '操作失败'];

        if (is_string($resp)) {
            if ($resp !== '') {
                $data['message'] = $resp;
            }
        } else {
            $data = $this->mergeResponsePayload($data, $resp);
        }

        return $this->respond($data, 500, $jumpUrl, false);
    }

    /**
     * 合并调用方传入的数组负载
     *
     * 含 `code` 或 `message` 视为「完整结构」直接合并；
     * 否则视为业务数据放入 `data` 字段，避免把业务字段摊平污染响应契约。
     */
    protected function mergeResponsePayload(array $base, array $payload): array
    {
        if (array_key_exists('code', $payload) || array_key_exists('message', $payload)) {
            return array_merge($base, $payload);
        }

        $base['data'] = $payload;

        return $base;
    }

    /**
     * 按请求类型分派响应
     */
    protected function respond(array $data, int $code, string $jumpUrl, bool $success): JsonResponse|RedirectResponse|View
    {
        $request = $this->resolveRequest();

        if ($request->ajax() || $request->expectsJson()) {
            // is_layer 表示弹出层内提交：不跳转，只回传结果
            if ($request->filled('is_layer')) {
                $jumpUrl = '';
            }

            return $this->json($data, $code, $jumpUrl);
        }

        $message = (string) ($data['message'] ?? '');

        // 无站内来源页（直接访问 / 外部来源）→ 渲染独立提示页，避免回退到空白页
        if (! source_local_website('status')) {
            return view('modules::error', [
                'title' => $success ? '提示' : '出错啦',
                'message' => $message,
            ]);
        }

        return $success ? $this->backWithSuccess($message) : $this->backWithError($message);
    }

    /**
     * 解析当前请求（基类已注入 $this->request；未注入时回退容器）
     */
    protected function resolveRequest(): Request
    {
        if (isset($this->request) && $this->request instanceof Request) {
            return $this->request;
        }

        return app('request');
    }
}
