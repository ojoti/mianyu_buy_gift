<?php

namespace addon\mianyu_buy_gift\logic;

use think\facade\Db;

require_once dirname(__DIR__) . '/common.php';

/**
 * 对账：核验卡住的交付、补发缺失交付、重试失败交付、扫描来源找回候选
 */
class ReconcileLogic
{
    /**
     * 执行一轮对账
     */
    public static function run()
    {
        $result = [
            'verified'             => 0,
            'requeued'             => 0,
            'first_deliveries'     => 0,
            'renew_deliveries'     => 0,
            'waiting_requeued'     => 0,
            'failed_retried'       => 0,
            'recovered_candidates' => 0,
        ];
        try {
            self::verifyStuck($result);
        } catch (\Throwable $e) {
            mianyu_buy_gift_log('reconcile verifyStuck error: ' . $e->getMessage(), 'error');
        }
        try {
            self::reissueFirst($result);
        } catch (\Throwable $e) {
            mianyu_buy_gift_log('reconcile reissueFirst error: ' . $e->getMessage(), 'error');
        }
        try {
            self::reissueRenew($result);
        } catch (\Throwable $e) {
            mianyu_buy_gift_log('reconcile reissueRenew error: ' . $e->getMessage(), 'error');
        }
        try {
            self::retryWaiting($result);
        } catch (\Throwable $e) {
            mianyu_buy_gift_log('reconcile retryWaiting error: ' . $e->getMessage(), 'error');
        }
        try {
            self::retryFailed($result);
        } catch (\Throwable $e) {
            mianyu_buy_gift_log('reconcile retryFailed error: ' . $e->getMessage(), 'error');
        }
        try {
            $result['recovered_candidates'] = count(self::findRecoverCandidates(50));
        } catch (\Throwable $e) {
            mianyu_buy_gift_log('reconcile recoverCandidates error: ' . $e->getMessage(), 'error');
        }
        return $result;
    }

    /**
     * 核验 processing/pending_verify 的交付单
     */
    private static function verifyStuck(array &$result)
    {
        $table = mianyu_buy_gift_table('delivery');
        $rows = Db::table($table)
            ->where(function ($query) {
                $query->where('status', MIANYU_BUY_GIFT_DLV_PROCESSING)
                    ->where('update_time', '<=', time() - 600);
            })
            ->whereOr('status', MIANYU_BUY_GIFT_DLV_PENDING_VERIFY)
            ->order('id asc')
            ->limit(200)
            ->select()->toArray();
        foreach ($rows as $row) {
            $res = DeliveryLogic::verify(intval($row['id']), true);
            if ((string) ($res['status'] ?? '') === MIANYU_BUY_GIFT_DLV_SUCCESS) {
                $result['verified']++;
            } elseif (!empty($res['requeued'])) {
                $result['requeued']++;
            }
        }
    }

    /**
     * 履约中但缺失首次交付单的关系补建
     */
    private static function reissueFirst(array &$result)
    {
        $deliveryTable = mianyu_buy_gift_table('delivery');
        $relations = Db::table(mianyu_buy_gift_table('relation'))
            ->where('status', MIANYU_BUY_GIFT_REL_FULFILLING)
            ->where('main_host_id', '>', 0)
            ->select()->toArray();
        foreach ($relations as $relation) {
            $hasFirst = Db::table($deliveryTable)
                ->where('relation_id', intval($relation['id']))
                ->where('type', 'first')
                ->count();
            if ($hasFirst > 0) {
                continue;
            }
            $delivery = DeliveryLogic::createFirstDelivery($relation, intval($relation['main_host_id']));
            if (!empty($delivery)) {
                DeliveryLogic::enqueue(intval($delivery['id']));
                $result['first_deliveries']++;
            }
        }
    }

    /**
     * 近 N 天已支付的主商品续费单，缺失续送交付单的补建
     */
    private static function reissueRenew(array &$result)
    {
        $days = max(1, intval(mianyu_buy_gift_settings('reconcile_days')));
        $since = time() - $days * 86400;
        $prefix = mianyu_buy_gift_db_prefix();
        $rows = Db::table($prefix . 'order_item')
            ->alias('oi')
            ->join($prefix . 'order o', 'o.id=oi.order_id')
            ->where('oi.type', 'renew')
            ->where('oi.host_id', '>', 0)
            ->where('o.type', 'renew')
            ->where('o.status', 'Paid')
            ->where('o.is_refund', 0)
            ->where('o.pay_time', '>=', $since)
            ->field('oi.host_id, oi.order_id')
            ->select()->toArray();
        if (empty($rows)) {
            return;
        }
        $relationTable = mianyu_buy_gift_table('relation');
        $deliveryTable = mianyu_buy_gift_table('delivery');
        foreach ($rows as $row) {
            $mainHostId = intval($row['host_id']);
            $orderId = intval($row['order_id']);
            if ($mainHostId <= 0 || $orderId <= 0) {
                continue;
            }
            $relation = Db::table($relationTable)
                ->where('main_host_id', $mainHostId)
                ->where('status', MIANYU_BUY_GIFT_REL_FULFILLING)
                ->find();
            if (empty($relation)) {
                continue;
            }
            $giftHostIds = DeliveryLogic::getFirstHostIds($relation);
            foreach ($giftHostIds as $giftHostId) {
                $key = 'renew:' . intval($relation['id']) . ':' . $orderId . ':' . intval($giftHostId);
                $exists = Db::table($deliveryTable)->where('idempotency_key', $key)->count();
                if ($exists > 0) {
                    continue;
                }
                $delivery = RenewLogic::createRenewDelivery($relation, $orderId, $giftHostId);
                if (!empty($delivery) && $delivery['status'] === MIANYU_BUY_GIFT_DLV_WAITING) {
                    DeliveryLogic::enqueue(intval($delivery['id']));
                    $result['renew_deliveries']++;
                }
            }
        }
    }

    /**
     * 重新入队放置超过 10 分钟仍未执行的 waiting 交付（如避让未支付续费单）
     */
    private static function retryWaiting(array &$result)
    {
        $table = mianyu_buy_gift_table('delivery');
        $rows = Db::table($table)
            ->where('status', MIANYU_BUY_GIFT_DLV_WAITING)
            ->where('update_time', '<=', time() - 600)
            ->order('id asc')
            ->limit(200)
            ->select()->toArray();
        foreach ($rows as $row) {
            if (DeliveryLogic::enqueue(intval($row['id']))) {
                Db::table($table)->where('id', intval($row['id']))->update(['update_time' => time()]);
                $result['waiting_requeued']++;
            }
        }
    }

    /**
     * 自动重试未达次数上限的失败交付
     */
    private static function retryFailed(array &$result)
    {
        $maxRetry = max(1, intval(mianyu_buy_gift_settings('max_retry')));
        $table = mianyu_buy_gift_table('delivery');
        $rows = Db::table($table)
            ->where('status', MIANYU_BUY_GIFT_DLV_FAILED)
            ->where('attempts', '<', $maxRetry)
            ->order('id asc')
            ->limit(200)
            ->select()->toArray();
        foreach ($rows as $row) {
            $affected = Db::table($table)
                ->where('id', intval($row['id']))
                ->where('status', MIANYU_BUY_GIFT_DLV_FAILED)
                ->update([
                    'status'      => MIANYU_BUY_GIFT_DLV_WAITING,
                    'last_error'  => '',
                    'update_time' => time(),
                ]);
            if ($affected) {
                DeliveryLogic::enqueue(intval($row['id']));
                $result['failed_retried']++;
            }
        }
    }

    /**
     * 来源找回候选订单扫描（只读）
     */
    public static function findRecoverCandidates($limit = 50)
    {
        $limit = max(1, intval($limit));
        $days = max(1, intval(mianyu_buy_gift_settings('reconcile_days')));
        $since = time() - $days * 86400;
        $prefix = mianyu_buy_gift_db_prefix();
        $mainProductIds = Db::table(mianyu_buy_gift_table('activity_product'))
            ->where('role', 'main')
            ->column('product_id');
        $mainProductIds = array_values(array_unique(array_filter(array_map('intval', $mainProductIds))));
        if (empty($mainProductIds)) {
            return [];
        }
        $rows = Db::table($prefix . 'order_item')
            ->alias('oi')
            ->join($prefix . 'order o', 'o.id=oi.order_id')
            ->where('oi.type', 'host')
            ->whereIn('oi.product_id', $mainProductIds)
            ->where('o.type', 'new')
            ->where('o.status', 'Paid')
            ->where('o.is_refund', 0)
            ->where('o.create_time', '>=', $since)
            ->field('o.id as order_id, o.client_id, o.amount, o.create_time, oi.rel_id as host_id, oi.product_id')
            ->order('o.id desc')
            ->limit($limit * 4)
            ->select()->toArray();
        if (empty($rows)) {
            return [];
        }
        $orderIds = array_values(array_unique(array_map(function ($v) {
            return intval($v['order_id']);
        }, $rows)));
        $relationOrderIds = Db::table(mianyu_buy_gift_table('relation'))
            ->whereIn('main_order_id', $orderIds)
            ->column('main_order_id');
        $skipOrders = [];
        foreach ($relationOrderIds as $oid) {
            $skipOrders[intval($oid)] = true;
        }
        $markedOrderIds = Db::name('order_item')
            ->whereIn('order_id', $orderIds)
            ->where('type', MIANYU_BUY_GIFT_ITEM_TYPE)
            ->column('order_id');
        foreach ($markedOrderIds as $oid) {
            $skipOrders[intval($oid)] = true;
        }
        $clientIds = array_values(array_unique(array_map(function ($v) {
            return intval($v['client_id']);
        }, $rows)));
        $clientMap = [];
        try {
            $clientMap = Db::name('client')->whereIn('id', $clientIds)->column('username', 'id');
        } catch (\Throwable $e) {
            $clientMap = [];
        }
        $hostIds = array_values(array_unique(array_map(function ($v) {
            return intval($v['host_id']);
        }, $rows)));
        $hostMap = [];
        try {
            $hostMap = Db::name('host')->whereIn('id', $hostIds)->column('name', 'id');
        } catch (\Throwable $e) {
            $hostMap = [];
        }
        $activities = Db::table(mianyu_buy_gift_table('activity'))
            ->order('sort_order desc, id desc')
            ->select()->toArray();
        $activityByProduct = [];
        $activityProducts = Db::table(mianyu_buy_gift_table('activity_product'))
            ->where('role', 'main')
            ->select()->toArray();
        foreach ($activityProducts as $ap) {
            $activityByProduct[intval($ap['product_id'])][] = intval($ap['activity_id']);
        }
        $activityMap = [];
        foreach ($activities as $activity) {
            $activityMap[intval($activity['id'])] = $activity;
        }
        $candidates = [];
        $seenOrders = [];
        foreach ($rows as $row) {
            $orderId = intval($row['order_id']);
            if (isset($seenOrders[$orderId]) || isset($skipOrders[$orderId])) {
                continue;
            }
            $seenOrders[$orderId] = true;
            $productId = intval($row['product_id']);
            $matched = [];
            foreach ($activityByProduct[$productId] ?? [] as $activityId) {
                $activity = $activityMap[$activityId] ?? null;
                if ($activity === null) {
                    continue;
                }
                if (!self::activityWindowOk($activity, intval($row['create_time']))) {
                    continue;
                }
                $matched[] = [
                    'activity_id'   => $activityId,
                    'activity_name' => (string) $activity['name'],
                    'status'        => intval($activity['status']),
                ];
            }
            if (empty($matched)) {
                continue;
            }
            $candidates[] = [
                'order_id'       => $orderId,
                'client_id'      => intval($row['client_id']),
                'client_name'    => (string) ($clientMap[intval($row['client_id'])] ?? ''),
                'amount'         => floatval($row['amount']),
                'create_time'    => intval($row['create_time']),
                'host_id'        => intval($row['host_id']),
                'host_name'      => (string) ($hostMap[intval($row['host_id'])] ?? ''),
                'product_id'     => $productId,
                'activities'     => $matched,
            ];
            if (count($candidates) >= $limit) {
                break;
            }
        }
        return $candidates;
    }

    /**
     * 来源找回预览：展示订单/客户/主机与匹配活动及资格差异
     */
    public static function recoverPreview($orderId)
    {
        $orderId = intval($orderId);
        $order = Db::name('order')->where('id', $orderId)->find();
        if (empty($order) || ($order['type'] ?? '') !== 'new') {
            return ['status' => 400, 'msg' => mianyu_buy_gift_lang('recover_order_invalid')];
        }
        if (($order['status'] ?? '') !== 'Paid' || intval($order['is_refund'] ?? 0) === 1) {
            return ['status' => 400, 'msg' => mianyu_buy_gift_lang('recover_order_not_paid')];
        }
        if (mianyu_buy_gift_order_has_marker($orderId)) {
            return ['status' => 400, 'msg' => mianyu_buy_gift_lang('recover_order_is_gift')];
        }
        if (OrderLogic::findRelationByMainOrder($orderId) !== null) {
            return ['status' => 400, 'msg' => mianyu_buy_gift_lang('recover_order_has_relation')];
        }
        $hostIds = OrderLogic::orderHostIds($orderId);
        $hostId = intval($hostIds[0] ?? 0);
        $host = $hostId > 0 ? Db::name('host')->where('id', $hostId)->find() : null;
        if (empty($host)) {
            return ['status' => 400, 'msg' => mianyu_buy_gift_lang('recover_host_missing')];
        }
        $client = Db::name('client')->field('id,username,email,phone,status,create_time')->where('id', intval($order['client_id']))->find();
        if (empty($client)) {
            return ['status' => 400, 'msg' => mianyu_buy_gift_lang('recover_client_missing')];
        }
        $productId = intval($host['product_id']);
        $activityIds = Db::table(mianyu_buy_gift_table('activity_product'))
            ->where('role', 'main')
            ->where('product_id', $productId)
            ->column('activity_id');
        $candidates = [];
        foreach (array_unique(array_map('intval', $activityIds)) as $activityId) {
            $activity = ActivityLogic::findRaw($activityId);
            if ($activity === null) {
                continue;
            }
            $gift = $activity['gift'];
            $clientId = intval($order['client_id']);
            $certified = QualifyLogic::checkCert($clientId);
            $clientType = QualifyLogic::clientType($clientId);
            $level = QualifyLogic::clientLevel($clientId);
            $levelIds = array_values(array_filter(array_map('intval', explode(',', (string) ($activity['client_level_ids'] ?? '')))));
            $levelMode = (string) ($activity['client_level_mode'] ?? 'all');
            $levelMatch = true;
            if ($levelMode === 'include') {
                $levelMatch = $level['level_id'] > 0 && in_array($level['level_id'], $levelIds, true);
            } elseif ($levelMode === 'exclude') {
                $levelMatch = !($level['level_id'] > 0 && in_array($level['level_id'], $levelIds, true));
            }
            $used = Db::table(mianyu_buy_gift_table('relation'))
                ->where('activity_id', intval($activity['id']))
                ->where('client_id', $clientId)
                ->whereIn('status', [MIANYU_BUY_GIFT_REL_PENDING, MIANYU_BUY_GIFT_REL_FULFILLING])
                ->count();
            $limit = intval($activity['limit_per_client'] ?? 0);
            $candidates[] = [
                'activity_id'   => intval($activity['id']),
                'activity_name' => (string) $activity['name'],
                'activity_status' => intval($activity['status']),
                'gift_name'     => (string) $gift['product_name'],
                'gift_cycle'    => (string) $gift['cycle_name'],
                'copies'        => intval($activity['copies'] ?? 1),
                'in_window'     => self::activityWindowOk($activity, time()),
                'qualification_diff' => [
                    'require_certification' => intval($activity['require_certification'] ?? 0) === 1,
                    'certified'             => $certified,
                    'client_type'           => (string) ($activity['client_type'] ?? 'all'),
                    'actual_client_type'    => $clientType,
                    'client_level_mode'     => $levelMode,
                    'level_match'           => $levelMatch,
                    'limit_per_client'      => $limit,
                    'used'                  => $used,
                    'passed'                => (!$activity['require_certification'] || $certified)
                        && (($activity['client_type'] ?? 'all') === 'all' || $activity['client_type'] === $clientType)
                        && $levelMatch
                        && ($limit === 0 || $used < $limit),
                ],
            ];
        }
        if (empty($candidates)) {
            return ['status' => 400, 'msg' => mianyu_buy_gift_lang('recover_no_activity')];
        }
        return [
            'status' => 200,
            'msg'    => mianyu_buy_gift_lang('success_message'),
            'data'   => [
                'order'      => [
                    'id'          => $orderId,
                    'amount'      => floatval($order['amount'] ?? 0),
                    'status'      => (string) $order['status'],
                    'create_time' => intval($order['create_time'] ?? 0),
                ],
                'client'     => [
                    'id'       => intval($client['id']),
                    'username' => (string) ($client['username'] ?? ''),
                    'email'    => (string) ($client['email'] ?? ''),
                ],
                'host'       => [
                    'id'         => $hostId,
                    'name'       => (string) ($host['name'] ?? ''),
                    'status'     => (string) ($host['status'] ?? ''),
                    'product_id' => $productId,
                    'due_time'   => intval($host['due_time'] ?? 0),
                ],
                'candidates' => $candidates,
            ],
        ];
    }

    /**
     * 来源找回：后台人工确认后补建关系并发起首次赠品交付
     */
    public static function recover($orderId, $activityId)
    {
        $orderId = intval($orderId);
        $activityId = intval($activityId);
        $order = Db::name('order')->where('id', $orderId)->find();
        if (empty($order) || ($order['type'] ?? '') !== 'new') {
            return ['status' => 400, 'msg' => mianyu_buy_gift_lang('recover_order_invalid')];
        }
        if (($order['status'] ?? '') !== 'Paid' || intval($order['is_refund'] ?? 0) === 1) {
            return ['status' => 400, 'msg' => mianyu_buy_gift_lang('recover_order_not_paid')];
        }
        if (mianyu_buy_gift_order_has_marker($orderId)) {
            return ['status' => 400, 'msg' => mianyu_buy_gift_lang('recover_order_is_gift')];
        }
        if (OrderLogic::findRelationByMainOrder($orderId) !== null) {
            return ['status' => 400, 'msg' => mianyu_buy_gift_lang('recover_order_has_relation')];
        }
        $activity = ActivityLogic::findRaw($activityId);
        if ($activity === null || empty($activity['main']) || empty($activity['gift'])) {
            return ['status' => 400, 'msg' => mianyu_buy_gift_lang('recover_no_activity')];
        }
        $hostIds = OrderLogic::orderHostIds($orderId);
        $hostId = intval($hostIds[0] ?? 0);
        $host = $hostId > 0 ? Db::name('host')->where('id', $hostId)->find() : null;
        if (empty($host) || intval($host['product_id']) !== intval($activity['main']['product_id'])) {
            return ['status' => 400, 'msg' => mianyu_buy_gift_lang('recover_product_mismatch')];
        }
        if (!self::activityWindowOk($activity, intval($order['create_time'] ?? 0))) {
            return ['status' => 400, 'msg' => mianyu_buy_gift_lang('recover_out_of_window')];
        }
        $clientId = intval($order['client_id']);
        $level = QualifyLogic::clientLevel($clientId);
        $levelIds = array_values(array_filter(array_map('intval', explode(',', (string) ($activity['client_level_ids'] ?? '')))));
        $levelMode = (string) ($activity['client_level_mode'] ?? 'all');
        $levelMatch = true;
        if ($levelMode === 'include') {
            $levelMatch = $level['level_id'] > 0 && in_array($level['level_id'], $levelIds, true);
        } elseif ($levelMode === 'exclude') {
            $levelMatch = !($level['level_id'] > 0 && in_array($level['level_id'], $levelIds, true));
        }
        $used = Db::table(mianyu_buy_gift_table('relation'))
            ->where('activity_id', $activityId)
            ->where('client_id', $clientId)
            ->whereIn('status', [MIANYU_BUY_GIFT_REL_PENDING, MIANYU_BUY_GIFT_REL_FULFILLING])
            ->count();
        $snapshot = [
            'certified'   => QualifyLogic::checkCert($clientId),
            'client_type' => QualifyLogic::clientType($clientId),
            'level_id'    => intval($level['level_id']),
            'level_name'  => (string) $level['name'],
            'level_match' => $levelMatch,
            'used_limit'  => $used + 1,
            'checked_at'  => time(),
            'recovered'   => true,
        ];
        $now = time();
        $relationTable = mianyu_buy_gift_table('relation');
        $relationId = 0;
        Db::startTrans();
        try {
            $relationId = (int) Db::table($relationTable)->insertGetId([
                'activity_id'            => $activityId,
                'client_id'              => $clientId,
                'main_order_id'          => $orderId,
                'main_host_id'           => $hostId,
                'main_product_id'        => intval($activity['main']['product_id']),
                'activity_snapshot'      => json_encode(ActivityLogic::snapshot($activity), JSON_UNESCAPED_UNICODE),
                'qualification_snapshot' => json_encode($snapshot, JSON_UNESCAPED_UNICODE),
                'agreement_version'      => 'recovered',
                'agreement_hash'         => '',
                'agreed_at'              => 0,
                'status'                 => MIANYU_BUY_GIFT_REL_FULFILLING,
                'stop_reason'            => '',
                'stop_time'              => 0,
                'create_time'            => $now,
                'update_time'            => $now,
            ]);
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            if (OrderLogic::findRelationByMainOrder($orderId) !== null) {
                return ['status' => 400, 'msg' => mianyu_buy_gift_lang('recover_order_has_relation')];
            }
            return ['status' => 400, 'msg' => $e->getMessage()];
        }
        $relation = Db::table($relationTable)->where('id', $relationId)->find();
        $delivery = DeliveryLogic::createFirstDelivery($relation, $hostId);
        if (!empty($delivery)) {
            DeliveryLogic::enqueue(intval($delivery['id']));
        }
        try {
            active_log(
                mianyu_buy_gift_lang('recover_log_desc', [
                    '{order}'    => 'order#' . $orderId,
                    '{activity}' => '#' . $activityId,
                    '{relation}' => '#' . $relationId,
                ]),
                'addon_mianyu_buy_gift',
                $relationId
            );
        } catch (\Throwable $e) {
            // 操作日志失败不影响找回结果
        }
        return [
            'status' => 200,
            'msg'    => mianyu_buy_gift_lang('recover_success'),
            'data'   => [
                'relation_id' => $relationId,
                'delivery_id' => intval($delivery['id'] ?? 0),
            ],
        ];
    }

    /**
     * 活动时间窗口是否覆盖指定时间
     */
    private static function activityWindowOk(array $activity, $time)
    {
        $time = intval($time);
        $start = intval($activity['start_time'] ?? 0);
        $end = intval($activity['end_time'] ?? 0);
        if ($start > 0 && $time < $start) {
            return false;
        }
        if ($end > 0 && $time > $end) {
            return false;
        }
        return true;
    }
}
