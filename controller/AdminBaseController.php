<?php

namespace addon\mianyu_buy_gift\controller;

use app\event\controller\PluginAdminBaseController;

require_once dirname(__DIR__) . '/common.php';

/**
 * @title 买赠插件后台控制器基类
 * @desc 统一 JSON 请求参数合并与响应格式
 * @author 免域云
 * @version v1.0.0
 */
abstract class AdminBaseController extends PluginAdminBaseController
{
    /**
     * @title 合并请求参数
     * @desc 路由参数优先，兼容 JSON 请求体
     * @author 免域云
     * @version v1.0.0
     * @return array 请求参数
     */
    protected function params()
    {
        $param = $this->request->param();
        if (!is_array($param)) {
            $param = [];
        }
        $raw = $this->request->getContent();
        if ($raw !== null && $raw !== '') {
            $json = json_decode($raw, true);
            if (is_array($json)) {
                $param = array_merge($json, $param);
            }
        }
        return $param;
    }

    /**
     * @title 成功响应
     * @desc 标准 200 JSON 响应
     * @author 免域云
     * @version v1.0.0
     * @param array $data - 数据
     * @param string|null $msg - 提示
     * @return \think\response\Json
     */
    protected function ok($data = [], $msg = null)
    {
        return json([
            'status' => 200,
            'msg'    => $msg !== null ? $msg : mianyu_buy_gift_lang('success_message'),
            'data'   => $data,
        ]);
    }

    /**
     * @title 失败响应
     * @desc 标准 400 JSON 响应
     * @author 免域云
     * @version v1.0.0
     * @param string $msg - 提示
     * @param array $data - 附加数据
     * @return \think\response\Json
     */
    protected function fail($msg, $data = [])
    {
        return json(['status' => 400, 'msg' => (string) $msg, 'data' => $data]);
    }

    /**
     * @title 透传逻辑层结果
     * @desc 逻辑层返回 ['status'=>200|400,'msg'=>..,'data'=>..] 时转为标准响应
     * @author 免域云
     * @version v1.0.0
     * @param array $res - 逻辑层结果
     * @return \think\response\Json
     */
    protected function respond($res)
    {
        if (!is_array($res)) {
            return $this->fail(mianyu_buy_gift_lang('param_error'));
        }
        if (intval($res['status'] ?? 0) === 200) {
            return $this->ok($res['data'] ?? [], $res['msg'] ?? null);
        }
        return $this->fail((string) ($res['msg'] ?? mianyu_buy_gift_lang('param_error')), $res['data'] ?? []);
    }
}
