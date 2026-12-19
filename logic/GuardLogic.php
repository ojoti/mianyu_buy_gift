<?php

namespace addon\mianyu_buy_gift\logic;

use think\facade\Db;

require_once dirname(__DIR__) . '/common.php';

/**
 * 买赠安全防护：支付拦截、退款/终止/过户/取消/删除时的关系停止
 */
class GuardLogic
{
    /**
     * 停止或取消买赠关系，并取消未开始的交付单（已发放赠品不回收）
     */
    public static function stopRelation($relationId, $reason)
    {
        $relationId = intval($relationId);
        $table = mianyu_buy_gift_table('relation');
        $relation = Db::table($table)->where('id', $relationId)->find();
        if (empty($relation)) {
            return false;
        }
        if (!in_array($relation['status'], [MIANYU_BUY_GIFT_REL_PENDING, MIANYU_BUY_GIFT_REL_FULFILLING], true)) {
            return false;
        }
        $newStatus = $relation['status'] === MIANYU_BUY_GIFT_REL_PENDING
            ? MIANYU_BUY_GIFT_REL_CANCELLED
            : MIANYU_BUY_GIFT_REL_STOPPED;
        $now = time();
        $affected = Db::table($table)
            ->where('id', $relationId)
            ->where('status', $relation['status'])
            ->update([
                'status'      => $newStatus,
                'stop_reason' => mb_substr((string) $reason, 0, 64),
                'stop_time'   => $now,
                'update_time' => $now,
            ]);
        if (!$affected) {
            return false;
        }
        DeliveryLogic::stopUnstarted($relationId, $reason);
        mianyu_buy_gift_log('relation#' . $relationId . ' stopped: ' . $reason, 'info');
        return true;
    }

    /**
     * 主订单退款：停止/取消对应关系
     */
    public static function onMainOrderRefund($orderId)
    {
        $relation = OrderLogic::findRelationByMainOrder(intval($orderId));
        if ($relation === null) {
            return;
        }
        self::stopRelation(intval($relation['id']), 'refund');
    }

    /**
     * 续费单退款：取消该触发单尚未开始的续送交付；已完成的仅记录
     */
    public static function onRenewOrderRefund($orderId)
    {
        $orderId = intval($orderId);
        if ($orderId <= 0) {
            return;
        }
        $table = mianyu_buy_gift_table('delivery');
        $rows = Db::table($table)
            ->where('type', 'renew')
            ->where('trigger_order_id', $orderId)
            ->select()->toArray();
        if (empty($rows)) {
            return;
        }
        $now = time();
        foreach ($rows as $row) {
            if (in_array($row['status'], [MIANYU_BUY_GIFT_DLV_WAITING, MIANYU_BUY_GIFT_DLV_FAILED], true)) {
                Db::table($table)
                    ->where('id', intval($row['id']))
                    ->whereIn('status', [MIANYU_BUY_GIFT_DLV_WAITING, MIANYU_BUY_GIFT_DLV_FAILED])
                    ->update([
                        'status'      => MIANYU_BUY_GIFT_DLV_CANCELLED,
                        'last_error'  => 'trigger_refunded',
                        'update_time' => $now,
                        'finish_time' => $now,
                    ]);
            } elseif (in_array($row['status'], [MIANYU_BUY_GIFT_DLV_SUCCESS, MIANYU_BUY_GIFT_DLV_PROCESSING, MIANYU_BUY_GIFT_DLV_PENDING_VERIFY], true)) {
                mianyu_buy_gift_log('renew delivery#' . $row['id'] . ' trigger order #' . $orderId . ' refunded, status=' . $row['status'], 'warning');
            }
        }
    }

    /**
     * 主主机被终止
     */
    public static function onHostTerminate($hostId)
    {
        $relation = OrderLogic::findActiveRelationByMainHost(intval($hostId));
        if ($relation !== null) {
            self::stopRelation(intval($relation['id']), 'terminated');
        }
    }

    /**
     * 主主机被删除（硬删/软删）
     */
    public static function onHostDelete($hostId)
    {
        $relation = OrderLogic::findActiveRelationByMainHost(intval($hostId));
        if ($relation !== null) {
            self::stopRelation(intval($relation['id']), 'host_delete');
        }
    }

    /**
     * 主主机被过户
     */
    public static function onHostTransfer($hostId)
    {
        $relation = OrderLogic::findActiveRelationByMainHost(intval($hostId));
        if ($relation !== null) {
            self::stopRelation(intval($relation['id']), 'transfer');
        }
    }

    /**
     * 主订单被客户取消
     */
    public static function onOrderCancel($orderId)
    {
        $relation = OrderLogic::findRelationByMainOrder(intval($orderId));
        if ($relation === null) {
            return;
        }
        if ($relation['status'] === MIANYU_BUY_GIFT_REL_PENDING) {
            self::stopRelation(intval($relation['id']), 'cancel');
        }
    }

    /**
     * 主订单被删除
     */
    public static function onOrderDelete($orderId)
    {
        $relation = OrderLogic::findRelationByMainOrder(intval($orderId));
        if ($relation === null) {
            return;
        }
        self::stopRelation(intval($relation['id']), 'deleted');
    }

    /**
     * before_order_pay：阻止赠品单/续送单/已失效主单/含买赠单的合并单被支付
     *
     * @return array|null 400 数组表示拦截，null 放行
     */
    public static function beforePayCheck(array $param)
    {
        $orderId = intval($param['order_id'] ?? 0);
        if ($orderId <= 0) {
            return null;
        }
        $order = $param['order'] ?? null;
        $orderArr = [];
        if (is_object($order)) {
            $orderArr = method_exists($order, 'toArray') ? $order->toArray() : (array) $order;
        } elseif (is_array($order)) {
            $orderArr = $order;
        }
        if (empty($orderArr)) {
            $orderArr = Db::name('order')->where('id', $orderId)->find() ?: [];
        }
        if (empty($orderArr)) {
            return null;
        }
        if (mianyu_buy_gift_order_has_marker($orderId)) {
            return ['status' => 400, 'msg' => mianyu_buy_gift_lang('gift_order_no_pay')];
        }
        if ((string) ($orderArr['type'] ?? '') === 'combine') {
            $childIds = Db::name('order_item')
                ->where('order_id', $orderId)
                ->where('type', 'combine')
                ->column('rel_id');
            foreach ($childIds as $childId) {
                $childId = intval($childId);
                if ($childId <= 0) {
                    continue;
                }
                if (mianyu_buy_gift_order_has_marker($childId)) {
                    return ['status' => 400, 'msg' => mianyu_buy_gift_lang('gift_order_no_pay')];
                }
                $relation = OrderLogic::findRelationByMainOrder($childId);
                if ($relation !== null && !in_array($relation['status'], [MIANYU_BUY_GIFT_REL_PENDING, MIANYU_BUY_GIFT_REL_FULFILLING], true)) {
                    return ['status' => 400, 'msg' => mianyu_buy_gift_lang('main_order_invalid')];
                }
            }
            return null;
        }
        $relation = OrderLogic::findRelationByMainOrder($orderId);
        if ($relation !== null && !in_array($relation['status'], [MIANYU_BUY_GIFT_REL_PENDING, MIANYU_BUY_GIFT_REL_FULFILLING], true)) {
            return ['status' => 400, 'msg' => mianyu_buy_gift_lang('main_order_invalid')];
        }
        return null;
    }
}
