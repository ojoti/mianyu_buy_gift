<?php

namespace addon\mianyu_buy_gift\logic;

use think\facade\Db;

require_once dirname(__DIR__) . '/common.php';

/**
 * 续费续送：主商品有效续费后，为每份已发放赠品续期一个原约定周期
 */
class RenewLogic
{
    /**
     * 主商品续费单支付后创建续送交付单
     */
    public static function onOrderPaid($orderId)
    {
        $orderId = intval($orderId);
        if ($orderId <= 0) {
            return;
        }
        if (mianyu_buy_gift_order_has_marker($orderId)) {
            return;
        }
        $order = Db::name('order')->where('id', $orderId)->find();
        if (empty($order) || ($order['type'] ?? '') !== 'renew' || ($order['status'] ?? '') !== 'Paid') {
            return;
        }
        if (self::orderRefunded($order)) {
            return;
        }
        $hostIds = Db::name('order_item')
            ->where('order_id', $orderId)
            ->where('type', 'renew')
            ->where('host_id', '>', 0)
            ->column('host_id');
        $hostIds = array_values(array_unique(array_filter(array_map('intval', $hostIds))));
        if (empty($hostIds)) {
            return;
        }
        $relationTable = mianyu_buy_gift_table('relation');
        foreach ($hostIds as $mainHostId) {
            $relation = Db::table($relationTable)
                ->where('main_host_id', $mainHostId)
                ->where('status', MIANYU_BUY_GIFT_REL_FULFILLING)
                ->find();
            if (empty($relation)) {
                continue;
            }
            $giftHostIds = DeliveryLogic::getFirstHostIds($relation);
            foreach ($giftHostIds as $giftHostId) {
                $delivery = self::createRenewDelivery($relation, $orderId, $giftHostId);
                if (empty($delivery)) {
                    continue;
                }
                if ($delivery['status'] === MIANYU_BUY_GIFT_DLV_WAITING) {
                    DeliveryLogic::enqueue(intval($delivery['id']));
                }
            }
        }
    }

    /**
     * 创建续送交付单（幂等键 renew:{relation_id}:{trigger_order_id}:{gift_host_id}）
     */
    public static function createRenewDelivery(array $relation, $triggerOrderId, $giftHostId)
    {
        $relationId = intval($relation['id'] ?? 0);
        $triggerOrderId = intval($triggerOrderId);
        $giftHostId = intval($giftHostId);
        if ($relationId <= 0 || $triggerOrderId <= 0 || $giftHostId <= 0) {
            return null;
        }
        $table = mianyu_buy_gift_table('delivery');
        $key = 'renew:' . $relationId . ':' . $triggerOrderId . ':' . $giftHostId;
        $exists = Db::table($table)->where('idempotency_key', $key)->find();
        if (!empty($exists)) {
            return $exists;
        }
        $snapshot = mianyu_buy_gift_json_decode($relation['activity_snapshot'] ?? '');
        $gift = $snapshot['gift'] ?? [];
        $now = time();
        try {
            $id = (int) Db::table($table)->insertGetId([
                'relation_id'        => $relationId,
                'activity_id'        => intval($relation['activity_id'] ?? 0),
                'client_id'          => intval($relation['client_id'] ?? 0),
                'type'               => 'renew',
                'idempotency_key'    => $key,
                'trigger_order_id'   => $triggerOrderId,
                'main_host_id'       => intval($relation['main_host_id'] ?? 0),
                'gift_host_id'       => $giftHostId,
                'gift_order_id'      => 0,
                'renew_id'           => 0,
                'gift_host_ids'      => '',
                'copies'             => 1,
                'billing_cycle'      => (string) ($gift['billing_cycle'] ?? ''),
                'billing_cycle_time' => intval($gift['billing_cycle_time'] ?? 0),
                'status'             => MIANYU_BUY_GIFT_DLV_WAITING,
                'attempts'           => 0,
                'last_error'         => '',
                'create_time'        => $now,
                'update_time'        => $now,
                'finish_time'        => 0,
            ]);
            return Db::table($table)->where('id', $id)->find();
        } catch (\Throwable $e) {
            $exists = Db::table($table)->where('idempotency_key', $key)->find();
            return empty($exists) ? null : $exists;
        }
    }

    /**
     * 执行续送交付（worker 调用）
     */
    public static function deliverRenew(array $delivery)
    {
        $deliveryId = intval($delivery['id'] ?? 0);
        if ($deliveryId <= 0) {
            return;
        }
        $deliveryTable = mianyu_buy_gift_table('delivery');
        $relation = Db::table(mianyu_buy_gift_table('relation'))
            ->where('id', intval($delivery['relation_id'] ?? 0))
            ->find();
        if (empty($relation) || $relation['status'] !== MIANYU_BUY_GIFT_REL_FULFILLING) {
            DeliveryLogic::markCancelled($deliveryId, 'relation_inactive');
            return;
        }
        $triggerOrder = Db::name('order')->where('id', intval($delivery['trigger_order_id'] ?? 0))->find();
        if (empty($triggerOrder) || ($triggerOrder['status'] ?? '') !== 'Paid' || self::orderRefunded($triggerOrder)) {
            DeliveryLogic::markCancelled($deliveryId, 'trigger_refunded');
            return;
        }
        $giftHostId = intval($delivery['gift_host_id'] ?? 0);
        $giftHost = Db::name('host')->where('id', $giftHostId)->find();
        if (empty($giftHost)
            || intval($giftHost['is_delete'] ?? 0) === 1
            || intval($giftHost['client_id'] ?? 0) !== intval($relation['client_id'] ?? 0)
            || !in_array($giftHost['status'] ?? '', ['Active', 'Suspended'], true)) {
            DeliveryLogic::markCancelled($deliveryId, 'gift_host_invalid');
            return;
        }
        if (in_array($giftHost['billing_cycle'] ?? '', ['onetime', 'on_demand'], true)
            || intval($giftHost['change_billing_cycle_id'] ?? 0) > 0) {
            Db::table($deliveryTable)->where('id', $deliveryId)->update([
                'status'      => MIANYU_BUY_GIFT_DLV_WAITING,
                'last_error'  => 'gift_host_not_renewable',
                'update_time' => time(),
            ]);
            return;
        }
        // 客户对赠品主机存在未支付续费单：原生 renew() 会删除该未支付单，必须先避让
        $conflictOrderId = self::unpaidRenewOrderOfHost($giftHostId);
        if ($conflictOrderId > 0) {
            Db::table($deliveryTable)->where('id', $deliveryId)->update([
                'status'      => MIANYU_BUY_GIFT_DLV_WAITING,
                'last_error'  => 'exists_unpaid_renew_order',
                'update_time' => time(),
            ]);
            return;
        }
        try {
            $OrderModel = new \app\common\model\OrderModel();
            if (method_exists($OrderModel, 'haveUnpaidOnDemandOrder')
                && $OrderModel->haveUnpaidOnDemandOrder(intval($relation['client_id'] ?? 0))) {
                Db::table($deliveryTable)->where('id', $deliveryId)->update([
                    'status'      => MIANYU_BUY_GIFT_DLV_WAITING,
                    'last_error'  => 'exists_unpaid_on_demand_order',
                    'update_time' => time(),
                ]);
                return;
            }
        } catch (\Throwable $e) {
            // 预检失败不阻断，后续由原生 renew() 给出明确结果
        }
        $billingCycle = (string) ($delivery['billing_cycle'] ?? '');
        if ($billingCycle === '') {
            $snapshot = mianyu_buy_gift_json_decode($relation['activity_snapshot'] ?? '');
            $billingCycle = (string) ($snapshot['gift']['billing_cycle'] ?? '');
        }
        if ($billingCycle === '') {
            DeliveryLogic::markFailed($deliveryId, 'billing_cycle_missing');
            return;
        }
        $RenewModel = new \addon\idcsmart_renew\model\IdcsmartRenewModel();
        $RenewModel->isAdmin = true;
        $res = $RenewModel->renew([
            'id'          => $giftHostId,
            'billing_cycle' => $billingCycle,
            'customfield' => OrderLogic::renewCustomfield($deliveryId, intval($relation['client_id'] ?? 0)),
        ]);
        if (is_array($res) && intval($res['status'] ?? 0) === 200 && (string) ($res['code'] ?? '') === 'Paid') {
            if (mianyu_buy_gift_delivery_marker_item($deliveryId) !== null) {
                DeliveryLogic::verify($deliveryId, false);
            } else {
                DeliveryLogic::markPendingVerify($deliveryId, 'marker_missing_after_renew');
            }
            return;
        }
        $msg = is_array($res) ? (string) ($res['msg'] ?? 'renew_failed') : 'renew_failed';
        if (is_array($res) && intval($res['status'] ?? 0) === 200) {
            $msg = 'unexpected_unpaid_renew_order';
        }
        DeliveryLogic::markFailed($deliveryId, $msg);
    }

    /**
     * 赠品主机是否存在客户未支付的续费订单
     */
    public static function unpaidRenewOrderOfHost($hostId)
    {
        try {
            $prefix = mianyu_buy_gift_db_prefix();
            $orderId = Db::table($prefix . 'order')
                ->alias('o')
                ->join($prefix . 'order_item oi', 'oi.order_id=o.id')
                ->where('oi.type', 'renew')
                ->where('oi.host_id', intval($hostId))
                ->where('o.type', 'renew')
                ->whereIn('o.status', ['Unpaid', 'WaitUpload', 'WaitReview', 'ReviewFail'])
                ->value('o.id');
            return intval($orderId);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * 订单是否已发生退款（全额退款/标记退款）
     */
    private static function orderRefunded(array $order)
    {
        if (intval($order['is_refund'] ?? 0) === 1) {
            return true;
        }
        $amount = floatval($order['amount'] ?? 0);
        $refunded = floatval($order['refund_amount'] ?? 0);
        return $amount > 0 && $refunded >= $amount;
    }
}
