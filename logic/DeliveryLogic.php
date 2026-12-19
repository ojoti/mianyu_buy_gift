<?php

namespace addon\mianyu_buy_gift\logic;

use think\facade\Db;

require_once dirname(__DIR__) . '/common.php';

/**
 * 买赠交付单状态机与首次赠品交付
 */
class DeliveryLogic
{
    /**
     * 主单支付后：推进关系并创建首次交付任务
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
        $relation = OrderLogic::findRelationByMainOrder($orderId);
        if ($relation === null || $relation['status'] !== MIANYU_BUY_GIFT_REL_PENDING) {
            return;
        }
        $order = Db::name('order')->where('id', $orderId)->find();
        if (empty($order) || ($order['status'] ?? '') !== 'Paid' || ($order['type'] ?? '') !== 'new') {
            return;
        }
        $hostIds = OrderLogic::orderHostIds($orderId);
        $mainHostId = intval($hostIds[0] ?? 0);
        $now = time();
        $affected = Db::table(mianyu_buy_gift_table('relation'))
            ->where('id', intval($relation['id']))
            ->where('status', MIANYU_BUY_GIFT_REL_PENDING)
            ->update([
                'status'       => MIANYU_BUY_GIFT_REL_FULFILLING,
                'main_host_id' => $mainHostId,
                'update_time'  => $now,
            ]);
        if (!$affected) {
            return;
        }
        $relation['status'] = MIANYU_BUY_GIFT_REL_FULFILLING;
        $relation['main_host_id'] = $mainHostId;
        $delivery = self::createFirstDelivery($relation, $mainHostId);
        if (!empty($delivery)) {
            self::enqueue(intval($delivery['id']));
        }
    }

    /**
     * 创建首次赠品交付单（幂等）
     */
    public static function createFirstDelivery(array $relation, $mainHostId)
    {
        $relationId = intval($relation['id'] ?? 0);
        if ($relationId <= 0) {
            return null;
        }
        $key = 'first:' . $relationId;
        $exists = Db::table(mianyu_buy_gift_table('delivery'))->where('idempotency_key', $key)->find();
        if (!empty($exists)) {
            return $exists;
        }
        $snapshot = mianyu_buy_gift_json_decode($relation['activity_snapshot'] ?? '');
        $gift = $snapshot['gift'] ?? [];
        $copies = max(1, intval($snapshot['copies'] ?? 1));
        $now = time();
        try {
            $id = (int) Db::table(mianyu_buy_gift_table('delivery'))->insertGetId([
                'relation_id'       => $relationId,
                'activity_id'       => intval($relation['activity_id'] ?? 0),
                'client_id'         => intval($relation['client_id'] ?? 0),
                'type'              => 'first',
                'idempotency_key'   => $key,
                'trigger_order_id'  => intval($relation['main_order_id'] ?? 0),
                'main_host_id'      => intval($mainHostId),
                'gift_host_id'      => 0,
                'gift_order_id'     => 0,
                'renew_id'          => 0,
                'gift_host_ids'     => '',
                'copies'            => $copies,
                'billing_cycle'     => (string) ($gift['billing_cycle'] ?? ''),
                'billing_cycle_time' => intval($gift['billing_cycle_time'] ?? 0),
                'status'            => MIANYU_BUY_GIFT_DLV_WAITING,
                'attempts'          => 0,
                'last_error'        => '',
                'create_time'       => $now,
                'update_time'       => $now,
                'finish_time'       => 0,
            ]);
            return Db::table(mianyu_buy_gift_table('delivery'))->where('id', $id)->find();
        } catch (\Throwable $e) {
            $exists = Db::table(mianyu_buy_gift_table('delivery'))->where('idempotency_key', $key)->find();
            return empty($exists) ? null : $exists;
        }
    }

    /**
     * 入原生任务队列（重复任务异常安全忽略）
     */
    public static function enqueue($deliveryId)
    {
        $deliveryId = intval($deliveryId);
        if ($deliveryId <= 0 || !function_exists('add_task')) {
            return false;
        }
        try {
            add_task([
                'type'        => 'addon_mianyu_buy_gift_deliver',
                'rel_id'      => $deliveryId,
                'description' => '买赠交付#' . $deliveryId,
                'task_data'   => ['delivery_id' => $deliveryId],
            ]);
            return true;
        } catch (\Throwable $e) {
            mianyu_buy_gift_log('enqueue delivery#' . $deliveryId . ' skipped: ' . $e->getMessage(), 'info');
            return false;
        }
    }

    /**
     * 任务 worker 入口（由主类 taskRun 钩子调用）
     *
     * 注意：原生任务队列对 task_id=0 的任务返回 Failed 不会累加 retry，会反复重试；
     * 因此这里无论成败都返回 Finish，由交付单状态 + 每日对账/后台重试驱动后续处理。
     */
    public static function run($deliveryId)
    {
        $deliveryId = intval($deliveryId);
        if ($deliveryId <= 0) {
            return ['result' => 'Finish', 'status' => ''];
        }
        $claimed = self::claim($deliveryId);
        if ($claimed === null) {
            $row = self::get($deliveryId);
            return ['result' => 'Finish', 'status' => (string) ($row['status'] ?? '')];
        }
        $status = $claimed['status'];
        try {
            if (mianyu_buy_gift_delivery_marker_item($deliveryId) !== null) {
                $verified = self::verify($deliveryId, false);
                $status = (string) ($verified['status'] ?? $status);
            } elseif ($claimed['type'] === 'first') {
                self::deliverFirst($claimed);
                $row = self::get($deliveryId);
                $status = (string) ($row['status'] ?? $status);
            } else {
                RenewLogic::deliverRenew($claimed);
                $row = self::get($deliveryId);
                $status = (string) ($row['status'] ?? $status);
            }
        } catch (\Throwable $e) {
            if (mianyu_buy_gift_delivery_marker_item($deliveryId) !== null) {
                $verified = self::verify($deliveryId, false);
                $status = (string) ($verified['status'] ?? 'success');
            } else {
                self::markPendingVerify($deliveryId, mb_substr($e->getMessage(), 0, 480));
                $status = MIANYU_BUY_GIFT_DLV_PENDING_VERIFY;
            }
        }
        return ['result' => 'Finish', 'status' => $status];
    }

    /**
     * CAS 认领交付单：waiting/failed -> processing
     */
    public static function claim($deliveryId)
    {
        $deliveryId = intval($deliveryId);
        $table = mianyu_buy_gift_table('delivery');
        $now = time();
        $affected = Db::table($table)
            ->where('id', $deliveryId)
            ->whereIn('status', [MIANYU_BUY_GIFT_DLV_WAITING, MIANYU_BUY_GIFT_DLV_FAILED])
            ->update([
                'status'      => MIANYU_BUY_GIFT_DLV_PROCESSING,
                'attempts'    => Db::raw('attempts+1'),
                'update_time' => $now,
            ]);
        if (!$affected) {
            return null;
        }
        $row = Db::table($table)->where('id', $deliveryId)->find();
        return empty($row) ? null : $row;
    }

    /**
     * 首次赠品交付：以原生订单创建赠品单，after_order_create 内冲抵为 0 元
     */
    public static function deliverFirst(array $delivery)
    {
        $deliveryId = intval($delivery['id']);
        $relation = Db::table(mianyu_buy_gift_table('relation'))
            ->where('id', intval($delivery['relation_id']))
            ->find();
        if (empty($relation) || $relation['status'] !== MIANYU_BUY_GIFT_REL_FULFILLING) {
            self::markCancelled($deliveryId, 'relation_inactive');
            return;
        }
        $mainOrder = Db::name('order')->where('id', intval($relation['main_order_id']))->find();
        if (empty($mainOrder) || ($mainOrder['status'] ?? '') !== 'Paid'
            || ($mainOrder['type'] ?? '') !== 'new'
            || intval($mainOrder['is_refund'] ?? 0) === 1) {
            self::markCancelled($deliveryId, 'main_order_invalid');
            return;
        }
        if (!self::mainHostValid($delivery)) {
            self::markCancelled($deliveryId, 'main_host_invalid');
            return;
        }
        $snapshot = mianyu_buy_gift_json_decode($relation['activity_snapshot'] ?? '');
        $gift = $snapshot['gift'] ?? [];
        $copies = max(1, intval($snapshot['copies'] ?? intval($delivery['copies'] ?? 1)));
        $productId = intval($gift['product_id'] ?? 0);
        $configOptions = $gift['config_options'] ?? [];
        if ($productId <= 0 || empty($configOptions)) {
            self::markFailed($deliveryId, 'gift_config_missing');
            return;
        }
        $products = [];
        for ($i = 0; $i < $copies; $i++) {
            $products[] = [
                'product_id'     => $productId,
                'config_options' => $configOptions,
                'qty'            => 1,
            ];
        }
        $OrderModel = new \app\common\model\OrderModel();
        $res = $OrderModel->createOrder([
            'type'        => 'new',
            'client_id'   => intval($relation['client_id']),
            'products'    => $products,
            'customfield' => OrderLogic::giftOrderCustomfield($deliveryId, intval($relation['client_id'])),
        ]);
        if (!is_array($res) || intval($res['status'] ?? 0) !== 200) {
            self::markFailed($deliveryId, mb_substr((string) ($res['msg'] ?? 'order_create_failed'), 0, 480));
            return;
        }
        if (mianyu_buy_gift_delivery_marker_item($deliveryId) !== null) {
            self::verify($deliveryId, false);
        } else {
            self::markPendingVerify($deliveryId, 'marker_missing_after_create');
        }
    }

    /**
     * 按订单项标记核验交付结果并回填
     *
     * @return array ['status' => string]
     */
    public static function verify($deliveryId, $requeue = false)
    {
        $deliveryId = intval($deliveryId);
        $table = mianyu_buy_gift_table('delivery');
        $delivery = Db::table($table)->where('id', $deliveryId)->find();
        if (empty($delivery)) {
            return ['status' => ''];
        }
        if (in_array($delivery['status'], [MIANYU_BUY_GIFT_DLV_SUCCESS, MIANYU_BUY_GIFT_DLV_CANCELLED], true)) {
            return ['status' => $delivery['status']];
        }
        $marker = mianyu_buy_gift_delivery_marker_item($deliveryId);
        $now = time();
        if ($marker !== null) {
            $orderId = intval($marker['order_id'] ?? 0);
            $order = $orderId > 0 ? Db::name('order')->where('id', $orderId)->find() : null;
            if (empty($order)) {
                Db::table($table)->where('id', $deliveryId)->update([
                    'status'      => MIANYU_BUY_GIFT_DLV_FAILED,
                    'gift_order_id' => $orderId,
                    'last_error'  => 'marker_order_missing',
                    'update_time' => $now,
                    'finish_time' => $now,
                ]);
                return ['status' => MIANYU_BUY_GIFT_DLV_FAILED];
            }
            if ($delivery['type'] === 'renew') {
                $renewId = 0;
                try {
                    $renewId = intval(Db::table(mianyu_buy_gift_db_prefix() . 'addon_idcsmart_renew')
                        ->where('order_id', $orderId)
                        ->value('id'));
                } catch (\Throwable $e) {
                    $renewId = 0;
                }
                Db::table($table)->where('id', $deliveryId)->update([
                    'status'        => MIANYU_BUY_GIFT_DLV_SUCCESS,
                    'gift_order_id' => $orderId,
                    'renew_id'      => $renewId > 0 ? $renewId : intval($delivery['renew_id']),
                    'last_error'    => '',
                    'update_time'   => $now,
                    'finish_time'   => $now,
                ]);
                return ['status' => MIANYU_BUY_GIFT_DLV_SUCCESS, 'order_id' => $orderId];
            }
            $hostIds = OrderLogic::orderHostIds($orderId);
            if (!empty($hostIds)) {
                Db::table($table)->where('id', $deliveryId)->update([
                    'status'        => MIANYU_BUY_GIFT_DLV_SUCCESS,
                    'gift_order_id' => $orderId,
                    'gift_host_ids' => json_encode($hostIds),
                    'last_error'    => '',
                    'update_time'   => $now,
                    'finish_time'   => $now,
                ]);
                return ['status' => MIANYU_BUY_GIFT_DLV_SUCCESS, 'order_id' => $orderId, 'host_ids' => $hostIds];
            }
            Db::table($table)->where('id', $deliveryId)->update([
                'status'        => MIANYU_BUY_GIFT_DLV_FAILED,
                'gift_order_id' => $orderId,
                'last_error'    => 'gift_host_missing',
                'update_time'   => $now,
                'finish_time'   => $now,
            ]);
            return ['status' => MIANYU_BUY_GIFT_DLV_FAILED, 'order_id' => $orderId];
        }
        if ($requeue) {
            $maxRetry = max(1, intval(mianyu_buy_gift_settings('max_retry')));
            if (in_array($delivery['status'], [MIANYU_BUY_GIFT_DLV_PROCESSING, MIANYU_BUY_GIFT_DLV_PENDING_VERIFY], true)) {
                if (intval($delivery['attempts']) < $maxRetry) {
                    Db::table($table)->where('id', $deliveryId)->update([
                        'status'      => MIANYU_BUY_GIFT_DLV_WAITING,
                        'update_time' => $now,
                    ]);
                    self::enqueue($deliveryId);
                    return ['status' => MIANYU_BUY_GIFT_DLV_WAITING, 'requeued' => true];
                }
                Db::table($table)->where('id', $deliveryId)->update([
                    'status'      => MIANYU_BUY_GIFT_DLV_PENDING_VERIFY,
                    'update_time' => $now,
                ]);
                return ['status' => MIANYU_BUY_GIFT_DLV_PENDING_VERIFY, 'requeued' => false];
            }
        }
        return ['status' => (string) $delivery['status'], 'no_marker' => true];
    }

    /**
     * 后台手动重试交付
     */
    public static function retry($deliveryId)
    {
        $deliveryId = intval($deliveryId);
        $table = mianyu_buy_gift_table('delivery');
        $delivery = Db::table($table)->where('id', $deliveryId)->find();
        if (empty($delivery)) {
            return ['status' => 400, 'msg' => mianyu_buy_gift_lang('delivery_not_exist')];
        }
        if (!in_array($delivery['status'], [MIANYU_BUY_GIFT_DLV_FAILED, MIANYU_BUY_GIFT_DLV_PENDING_VERIFY, MIANYU_BUY_GIFT_DLV_WAITING], true)) {
            return ['status' => 400, 'msg' => mianyu_buy_gift_lang('delivery_not_retryable')];
        }
        if ($delivery['status'] === MIANYU_BUY_GIFT_DLV_PROCESSING) {
            return ['status' => 400, 'msg' => mianyu_buy_gift_lang('delivery_not_retryable')];
        }
        if (mianyu_buy_gift_delivery_marker_item($deliveryId) !== null) {
            $verified = self::verify($deliveryId, false);
            return ['status' => 200, 'msg' => mianyu_buy_gift_lang('verify_done'), 'data' => $verified];
        }
        Db::table($table)->where('id', $deliveryId)->update([
            'status'      => MIANYU_BUY_GIFT_DLV_WAITING,
            'attempts'    => 0,
            'last_error'  => '',
            'update_time' => time(),
        ]);
        self::enqueue($deliveryId);
        return ['status' => 200, 'msg' => mianyu_buy_gift_lang('retry_queued'), 'data' => ['id' => $deliveryId]];
    }

    /**
     * 取消未开始的交付单（waiting/failed/pending_verify）
     */
    public static function stopUnstarted($relationId, $reason, $triggerOrderId = null)
    {
        $table = mianyu_buy_gift_table('delivery');
        $query = Db::table($table)
            ->where('relation_id', intval($relationId))
            ->whereIn('status', [MIANYU_BUY_GIFT_DLV_WAITING, MIANYU_BUY_GIFT_DLV_FAILED, MIANYU_BUY_GIFT_DLV_PENDING_VERIFY]);
        if ($triggerOrderId !== null) {
            $query->where('trigger_order_id', intval($triggerOrderId));
        }
        $now = time();
        return $query->update([
            'status'      => MIANYU_BUY_GIFT_DLV_CANCELLED,
            'last_error'  => mb_substr((string) $reason, 0, 480),
            'update_time' => $now,
            'finish_time' => $now,
        ]);
    }

    /**
     * 首次交付成功的赠品主机ID列表
     */
    public static function getFirstHostIds(array $relation)
    {
        $rows = Db::table(mianyu_buy_gift_table('delivery'))
            ->where('relation_id', intval($relation['id'] ?? 0))
            ->where('type', 'first')
            ->where('status', MIANYU_BUY_GIFT_DLV_SUCCESS)
            ->column('gift_host_ids');
        $ids = [];
        foreach ($rows as $raw) {
            $list = mianyu_buy_gift_json_decode($raw);
            foreach ($list as $id) {
                $id = intval($id);
                if ($id > 0) {
                    $ids[] = $id;
                }
            }
        }
        return array_values(array_unique($ids));
    }

    public static function get($deliveryId)
    {
        $row = Db::table(mianyu_buy_gift_table('delivery'))->where('id', intval($deliveryId))->find();
        return empty($row) ? null : $row;
    }

    public static function markFailed($deliveryId, $message)
    {
        Db::table(mianyu_buy_gift_table('delivery'))
            ->where('id', intval($deliveryId))
            ->where('status', MIANYU_BUY_GIFT_DLV_PROCESSING)
            ->update([
                'status'      => MIANYU_BUY_GIFT_DLV_FAILED,
                'last_error'  => mb_substr((string) $message, 0, 480),
                'update_time' => time(),
            ]);
    }

    public static function markPendingVerify($deliveryId, $message)
    {
        Db::table(mianyu_buy_gift_table('delivery'))
            ->where('id', intval($deliveryId))
            ->where('status', MIANYU_BUY_GIFT_DLV_PROCESSING)
            ->update([
                'status'      => MIANYU_BUY_GIFT_DLV_PENDING_VERIFY,
                'last_error'  => mb_substr((string) $message, 0, 480),
                'update_time' => time(),
            ]);
    }

    public static function markCancelled($deliveryId, $message)
    {
        $now = time();
        Db::table(mianyu_buy_gift_table('delivery'))
            ->where('id', intval($deliveryId))
            ->where('status', MIANYU_BUY_GIFT_DLV_PROCESSING)
            ->update([
                'status'      => MIANYU_BUY_GIFT_DLV_CANCELLED,
                'last_error'  => mb_substr((string) $message, 0, 480),
                'update_time' => $now,
                'finish_time' => $now,
            ]);
    }

    private static function mainHostValid(array $delivery)
    {
        $mainHostId = intval($delivery['main_host_id'] ?? 0);
        if ($mainHostId <= 0) {
            return false;
        }
        $host = Db::name('host')->where('id', $mainHostId)->find();
        if (empty($host) || intval($host['is_delete'] ?? 0) === 1) {
            return false;
        }
        return !in_array($host['status'], ['Terminated', 'Cancelled', 'Deleted', 'Failed'], true);
    }
}
