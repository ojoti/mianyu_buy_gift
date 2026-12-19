<?php

namespace addon\mianyu_buy_gift\controller\clientarea;

use addon\mianyu_buy_gift\logic\ActivityLogic;
use addon\mianyu_buy_gift\logic\OrderLogic;
use addon\mianyu_buy_gift\logic\QualifyLogic;

require_once dirname(dirname(__DIR__)) . '/common.php';

/**
 * @title 前台买赠订单
 * @desc 买赠主订单创建、取消与支付状态查询
 * @use addon\mianyu_buy_gift\controller\clientarea\OrderController
 */
class OrderController extends ClientBaseController
{
    /**
     * @title 创建买赠主订单
     * @desc 校验准入资格与协议后调用原生订单创建买赠主单
     * @author 免域云
     * @version v1.0.0
     * @url /console/v1/mianyu_buy_gift/order/create
     * @method POST
     * @namespace console/v1
     * @param int activity_id - 活动ID validate:required
     * @param int agreement_accept - 是否同意协议 validate:optional
     * @param string agreement_hash - 协议哈希 validate:optional
     * @return \think\response\Json
     */
    public function create()
    {
        try {
            $clientId = $this->clientId();
            if ($clientId <= 0) {
                return $this->notLogin();
            }
            $param = $this->params();
            $activityId = intval($param['activity_id'] ?? 0);
            $activity = ActivityLogic::findAvailable($activityId);
            if ($activity === null) {
                return $this->fail(mianyu_buy_gift_lang('activity_unavailable'), ['code' => 'activity_unavailable']);
            }
            $qualify = QualifyLogic::check($activity, $clientId, [
                'agreement_accept' => $param['agreement_accept'] ?? 0,
                'agreement_hash'   => $param['agreement_hash'] ?? '',
            ]);
            if (empty($qualify['pass'])) {
                $code = (string) ($qualify['code'] ?? '');
                $data = ['code' => $code];
                if ($code === 'exist_pending' && !empty($qualify['pending'])) {
                    $data['pending_order'] = $qualify['pending'];
                }
                return $this->fail((string) ($qualify['msg'] ?? mianyu_buy_gift_lang('param_error')), $data);
            }
            $res = OrderLogic::createMainOrder($activity, $clientId, $qualify, $qualify['agreement'], $param);
            if (!is_array($res)) {
                return $this->fail(mianyu_buy_gift_lang('order_create_failed'), ['code' => 'order_create_failed']);
            }
            if (intval($res['status'] ?? 0) !== 200) {
                $data = is_array($res['data'] ?? null) ? $res['data'] : [];
                if (!isset($data['code'])) {
                    $data['code'] = 'order_create_failed';
                }
                return $this->fail((string) ($res['msg'] ?? mianyu_buy_gift_lang('order_create_failed')), $data);
            }
            return $this->ok($res['data'] ?? [], $res['msg'] ?? null);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    /**
     * @title 取消待支付买赠主订单
     * @desc 仅允许取消当前客户处于待支付状态的买赠主订单
     * @author 免域云
     * @version v1.0.0
     * @url /console/v1/mianyu_buy_gift/order/cancel
     * @method POST
     * @namespace console/v1
     * @param int order_id - 主订单ID validate:required
     * @return \think\response\Json
     */
    public function cancel()
    {
        try {
            $clientId = $this->clientId();
            if ($clientId <= 0) {
                return $this->notLogin();
            }
            $param = $this->params();
            $orderId = intval($param['order_id'] ?? 0);
            if ($orderId <= 0) {
                return $this->fail(mianyu_buy_gift_lang('id_error'));
            }
            return $this->respond(OrderLogic::cancelPending($clientId, $orderId));
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    /**
     * @title 买赠订单状态
     * @desc 支付后轮询主订单与买赠关系状态
     * @author 免域云
     * @version v1.0.0
     * @url /console/v1/mianyu_buy_gift/order/:id/status
     * @method GET
     * @namespace console/v1
     * @param int id - 主订单ID
     * @return \think\response\Json
     */
    public function status($id = 0)
    {
        try {
            $clientId = $this->clientId();
            if ($clientId <= 0) {
                return $this->notLogin();
            }
            $orderId = intval($id);
            if ($orderId <= 0) {
                return $this->fail(mianyu_buy_gift_lang('id_error'));
            }
            return $this->respond(OrderLogic::clientOrderStatus($clientId, $orderId));
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }
}
