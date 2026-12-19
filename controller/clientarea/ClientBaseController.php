<?php

namespace addon\mianyu_buy_gift\controller\clientarea;

require_once dirname(dirname(__DIR__)) . '/common.php';

/**
 * @title 买赠插件前台控制器基类
 * @desc 统一前台请求参数合并、登录客户读取与响应格式
 * @author 免域云
 * @version v1.0.0
 */
abstract class ClientBaseController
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
        $param = request()->param();
        if (!is_array($param)) {
            $param = [];
        }
        $raw = request()->getContent();
        if ($raw !== null && $raw !== '') {
            $json = json_decode($raw, true);
            if (is_array($json)) {
                $param = array_merge($json, $param);
            }
        }
        return $param;
    }

    /**
     * @title 当前客户
     * @desc 读取前台登录客户ID
     * @author 免域云
     * @version v1.0.0
     * @return int
     */
    protected function clientId()
    {
        return function_exists('get_client_id') ? intval(get_client_id(false)) : 0;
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
     * @desc 标准失败 JSON 响应，默认 400
     * @author 免域云
     * @version v1.0.0
     * @param string $msg - 提示
     * @param array $data - 附加数据
     * @param int $status - 业务状态码
     * @return \think\response\Json
     */
    protected function fail($msg, $data = [], $status = 400)
    {
        return json(['status' => intval($status), 'msg' => (string) $msg, 'data' => $data]);
    }

    /**
     * @title 未登录响应
     * @desc 前台接口未识别到登录客户时返回 401
     * @author 免域云
     * @version v1.0.0
     * @return \think\response\Json
     */
    protected function notLogin()
    {
        return $this->fail(mianyu_buy_gift_lang('please_login'), [], 401);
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
