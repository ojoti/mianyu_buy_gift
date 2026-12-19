<?php

namespace addon\mianyu_buy_gift\logic;

use think\facade\Db;

require_once dirname(__DIR__) . '/common.php';

/**
 * 买赠订单逻辑（原生订单复用、优惠明细冲抵、状态查询）
 */
class OrderLogic
{
    /**
     * 主单 customfield 标记（附服务端签名，防止客户端经原生下单接口伪造）
     */
    public static function buildMainCustomfield($activityId, $agreeHash, $clientId = 0)
    {
        $activityId = intval($activityId);
        $agreeHash = (string) $agreeHash;
        $clientId = intval($clientId);
        return [
            'mianyu_buy_gift' => [
                'role'       => 'main',
                'aid'        => $activityId,
                'agree_hash' => $agreeHash,
                'sig'        => mianyu_buy_gift_sign(['main', $activityId, $agreeHash, $clientId]),
            ],
        ];
    }

    /**
     * 通过原生订单创建买赠主单
     */
    public static function createMainOrder(array $activity, $clientId, array $qualify, array $agreement, array $param = [])
    {
        $main = $activity['main'] ?? [];
        $productId = intval($main['product_id'] ?? 0);
        $configOptions = $main['config_options'] ?? [];
        if ($productId <= 0 || empty($configOptions)) {
            return ['status' => 400, 'msg' => mianyu_buy_gift_lang('activity_config_invalid')];
        }
        $payload = [
            'type'        => 'new',
            'client_id'   => intval($clientId),
            'products'    => [
                [
                    'product_id'     => $productId,
                    'config_options' => $configOptions,
                    'qty'            => 1,
                ],
            ],
            'customfield' => self::buildMainCustomfield($activity['id'], $agreement['hash'] ?? '', $clientId),
        ];
        try {
            $OrderModel = new \app\common\model\OrderModel();
            $res = $OrderModel->createOrder($payload);
        } catch (\Throwable $e) {
            return ['status' => 400, 'msg' => $e->getMessage()];
        }
        if (!is_array($res) || intval($res['status'] ?? 0) !== 200) {
            return [
                'status' => 400,
                'msg'    => (string) ($res['msg'] ?? mianyu_buy_gift_lang('order_create_failed')),
            ];
        }
        $orderId = intval($res['data']['id'] ?? 0);
        if ($orderId <= 0) {
            return ['status' => 400, 'msg' => mianyu_buy_gift_lang('order_create_failed')];
        }
        $relation = self::findRelationByMainOrder($orderId);
        $order = Db::name('order')->where('id', $orderId)->find();
        $unpaidTimeout = intval($order['unpaid_timeout'] ?? 0);
        return [
            'status' => 200,
            'msg'    => mianyu_buy_gift_lang('order_create_success'),
            'data'   => [
                'order_id'        => $orderId,
                'relation_id'     => intval($relation['id'] ?? 0),
                'amount'          => floatval($order['amount'] ?? 0),
                'order_status'    => (string) ($order['status'] ?? ''),
                'unpaid_timeout'  => $unpaidTimeout,
                'remain_pay_time' => $unpaidTimeout > 0 ? max(0, $unpaidTimeout - time()) : 0,
            ],
        ];
    }

    /**
     * 赠品单 / 续送单 customfield 标记（附服务端签名）
     */
    public static function giftOrderCustomfield($deliveryId, $clientId = 0)
    {
        $deliveryId = intval($deliveryId);
        $clientId = intval($clientId);
        return [
            'mianyu_buy_gift' => [
                'role'        => 'gift',
                'delivery_id' => $deliveryId,
                'sig'         => mianyu_buy_gift_sign(['gift', $deliveryId, $clientId]),
            ],
        ];
    }

    public static function renewCustomfield($deliveryId, $clientId = 0)
    {
        $deliveryId = intval($deliveryId);
        $clientId = intval($clientId);
        return [
            'mianyu_buy_gift' => [
                'role'        => 'renew',
                'delivery_id' => $deliveryId,
                'sig'         => mianyu_buy_gift_sign(['renew', $deliveryId, $clientId]),
            ],
        ];
    }

    public static function findRelationByMainOrder($orderId)
    {
        $row = Db::table(mianyu_buy_gift_table('relation'))
            ->where('main_order_id', intval($orderId))
            ->find();
        return empty($row) ? null : $row;
    }

    public static function findActiveRelationByMainHost($hostId)
    {
        $row = Db::table(mianyu_buy_gift_table('relation'))
            ->where('main_host_id', intval($hostId))
            ->where('status', MIANYU_BUY_GIFT_REL_FULFILLING)
            ->find();
        return empty($row) ? null : $row;
    }

    /**
     * 写入买赠优惠明细，将订单金额冲抵为 0（在原生事务内调用）
     *
     * @return array|false ['discount' => float, 'already' => bool] | false
     */
    public static function applyOffset($orderId, $deliveryId, $clientId)
    {
        $orderId = intval($orderId);
        $deliveryId = intval($deliveryId);
        $order = Db::name('order')->where('id', $orderId)->find();
        if (empty($order)) {
            return false;
        }
        if (mianyu_buy_gift_order_marker_item($orderId) !== null) {
            return ['discount' => 0.0, 'already' => true];
        }
        $amount = floatval($order['amount'] ?? 0);
        $now = time();
        Db::name('order_item')->insert([
            'order_id'     => $orderId,
            'client_id'    => intval($order['client_id'] ?? $clientId),
            'host_id'      => 0,
            'product_id'   => 0,
            'type'         => MIANYU_BUY_GIFT_ITEM_TYPE,
            'rel_id'       => $deliveryId,
            'description'  => mianyu_buy_gift_lang('offset_item_desc'),
            'amount'       => -1 * $amount,
            'gateway'      => '',
            'gateway_name' => '',
            'notes'        => '',
            'create_time'  => $now,
            'update_time'  => $now,
        ]);
        Db::name('order')->where('id', $orderId)->update([
            'amount'        => 0,
            'amount_unpaid' => 0,
            'update_time'   => $now,
        ]);
        return ['discount' => -1 * $amount, 'already' => false];
    }

    /**
     * 订单内的主机ID列表
     */
    public static function orderHostIds($orderId)
    {
        $ids = Db::name('order_item')
            ->where('order_id', intval($orderId))
            ->where('type', 'host')
            ->column('rel_id');
        $result = [];
        foreach ($ids as $id) {
            $id = intval($id);
            if ($id > 0) {
                $result[] = $id;
            }
        }
        return array_values(array_unique($result));
    }

    /**
     * 取消待支付的买赠主订单（走原生 cancelOrder）
     */
    public static function cancelPending($clientId, $orderId)
    {
        $clientId = intval($clientId);
        $orderId = intval($orderId);
        $relation = self::findRelationByMainOrder($orderId);
        if ($relation === null || intval($relation['client_id']) !== $clientId) {
            return ['status' => 400, 'msg' => mianyu_buy_gift_lang('order_not_exist')];
        }
        if ($relation['status'] !== MIANYU_BUY_GIFT_REL_PENDING) {
            return ['status' => 400, 'msg' => mianyu_buy_gift_lang('order_cannot_cancel')];
        }
        try {
            $OrderModel = new \app\common\model\OrderModel();
            $res = $OrderModel->cancelOrder($orderId);
        } catch (\Throwable $e) {
            return ['status' => 400, 'msg' => $e->getMessage()];
        }
        return is_array($res) ? $res : ['status' => 400, 'msg' => mianyu_buy_gift_lang('order_cannot_cancel')];
    }

    /**
     * 客户端订单状态（用于支付后轮询）
     */
    public static function clientOrderStatus($clientId, $orderId)
    {
        $clientId = intval($clientId);
        $orderId = intval($orderId);
        $relation = self::findRelationByMainOrder($orderId);
        if ($relation === null || intval($relation['client_id']) !== $clientId) {
            return ['status' => 400, 'msg' => mianyu_buy_gift_lang('order_not_exist')];
        }
        $order = Db::name('order')->where('id', $orderId)->find();
        if (empty($order)) {
            return ['status' => 400, 'msg' => mianyu_buy_gift_lang('order_not_exist')];
        }
        return [
            'status' => 200,
            'msg'    => mianyu_buy_gift_lang('success_message'),
            'data'   => [
                'order_id'        => $orderId,
                'order_status'    => (string) $order['status'],
                'amount'          => floatval($order['amount'] ?? 0),
                'relation_status' => (string) $relation['status'],
                'stop_reason'     => (string) ($relation['stop_reason'] ?? ''),
                'pending'         => $relation['status'] === MIANYU_BUY_GIFT_REL_PENDING,
                'fulfilling'      => $relation['status'] === MIANYU_BUY_GIFT_REL_FULFILLING,
            ],
        ];
    }

    /**
     * after_order_create 钩子处理入口
     */
    public static function afterOrderCreate($orderId, array $marker)
    {
        $orderId = intval($orderId);
        $order = Db::name('order')->where('id', $orderId)->find();
        if (empty($order)) {
            mianyu_buy_gift_log('afterOrderCreate order not found #' . $orderId, 'warning');
            return;
        }
        $role = (string) ($marker['role'] ?? '');
        if (!self::verifyMarkerSig($marker, intval($order['client_id'] ?? 0))) {
            mianyu_buy_gift_log('afterOrderCreate order #' . $orderId . ' marker signature invalid, role=' . $role, 'warning');
            return;
        }
        if ($role === 'main') {
            self::handleMainCreated($order, $marker);
        } elseif ($role === 'gift') {
            self::handleGiftCreated($order, $marker);
        } elseif ($role === 'renew') {
            self::handleRenewCreated($order, $marker);
        }
    }

    private static function verifyMarkerSig(array $marker, $clientId)
    {
        $role = (string) ($marker['role'] ?? '');
        $sig = (string) ($marker['sig'] ?? '');
        if ($sig === '') {
            return false;
        }
        if ($role === 'main') {
            $expected = mianyu_buy_gift_sign([
                'main',
                intval($marker['aid'] ?? 0),
                (string) ($marker['agree_hash'] ?? ''),
                intval($clientId),
            ]);
        } elseif ($role === 'gift' || $role === 'renew') {
            $expected = mianyu_buy_gift_sign([$role, intval($marker['delivery_id'] ?? 0), intval($clientId)]);
        } else {
            return false;
        }
        return hash_equals($expected, $sig);
    }

    private static function handleMainCreated(array $order, array $marker)
    {
        $orderId = intval($order['id']);
        $activityId = intval($marker['aid'] ?? 0);
        if ($activityId <= 0 || ($order['type'] ?? '') !== 'new') {
            return;
        }
        if (self::findRelationByMainOrder($orderId) !== null) {
            return;
        }
        $activity = ActivityLogic::findRaw($activityId);
        if ($activity === null) {
            mianyu_buy_gift_log('main order #' . $orderId . ' activity not found #' . $activityId, 'warning');
            return;
        }
        $mainProductId = intval($activity['main']['product_id'] ?? 0);
        $hostProductIds = Db::name('order_item')
            ->where('order_id', $orderId)
            ->where('type', 'host')
            ->column('product_id');
        $hostProductIds = array_map('intval', $hostProductIds);
        if ($mainProductId <= 0 || !in_array($mainProductId, $hostProductIds, true)) {
            mianyu_buy_gift_log('main order #' . $orderId . ' product mismatch with activity #' . $activityId, 'warning');
            return;
        }
        $agreement = ActivityLogic::agreement($activity);
        $submittedHash = (string) ($marker['agree_hash'] ?? '');
        if ($agreement['required'] && ($submittedHash === '' || !hash_equals($agreement['hash'], $submittedHash))) {
            mianyu_buy_gift_log('main order #' . $orderId . ' agreement hash mismatch, skip relation', 'warning');
            return;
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
        ];
        $now = time();
        $activitySnapshot = ActivityLogic::snapshot($activity);
        Db::table(mianyu_buy_gift_table('relation'))->insert([
            'activity_id'            => $activityId,
            'client_id'              => $clientId,
            'main_order_id'          => $orderId,
            'main_host_id'           => 0,
            'main_product_id'        => intval($activitySnapshot['main']['product_id']),
            'activity_snapshot'      => json_encode($activitySnapshot, JSON_UNESCAPED_UNICODE),
            'qualification_snapshot' => json_encode($snapshot, JSON_UNESCAPED_UNICODE),
            'agreement_version'      => $agreement['required'] ? $agreement['version'] : '',
            'agreement_hash'         => $agreement['required'] ? $agreement['hash'] : '',
            'agreed_at'              => $agreement['required'] ? $now : 0,
            'status'                 => MIANYU_BUY_GIFT_REL_PENDING,
            'stop_reason'            => '',
            'stop_time'              => 0,
            'create_time'            => $now,
            'update_time'            => $now,
        ]);
        if ($agreement['required']) {
            QualifyLogic::agreeLog($clientId, $activityId, $orderId, $agreement);
        }
    }

    private static function handleGiftCreated(array $order, array $marker)
    {
        $orderId = intval($order['id']);
        $deliveryId = intval($marker['delivery_id'] ?? 0);
        if ($deliveryId <= 0 || ($order['type'] ?? '') !== 'new') {
            return;
        }
        $delivery = Db::table(mianyu_buy_gift_table('delivery'))->where('id', $deliveryId)->find();
        if (empty($delivery) || $delivery['type'] !== 'first' || $delivery['status'] !== MIANYU_BUY_GIFT_DLV_PROCESSING) {
            mianyu_buy_gift_log('gift order #' . $orderId . ' delivery not in processing #' . $deliveryId, 'warning');
            return;
        }
        if (intval($delivery['gift_order_id']) > 0 || intval($delivery['client_id']) !== intval($order['client_id'])) {
            mianyu_buy_gift_log('gift order #' . $orderId . ' delivery already bound or client mismatch #' . $deliveryId, 'warning');
            return;
        }
        $offset = self::applyOffset($orderId, $deliveryId, $order['client_id']);
        if ($offset === false) {
            mianyu_buy_gift_log('gift order #' . $orderId . ' offset failed', 'warning');
            return;
        }
        Db::table(mianyu_buy_gift_table('delivery'))->where('id', $deliveryId)->update([
            'gift_order_id' => $orderId,
            'update_time'   => time(),
        ]);
    }

    private static function handleRenewCreated(array $order, array $marker)
    {
        $orderId = intval($order['id']);
        $deliveryId = intval($marker['delivery_id'] ?? 0);
        if ($deliveryId <= 0 || ($order['type'] ?? '') !== 'renew') {
            return;
        }
        $delivery = Db::table(mianyu_buy_gift_table('delivery'))->where('id', $deliveryId)->find();
        if (empty($delivery) || $delivery['type'] !== 'renew' || $delivery['status'] !== MIANYU_BUY_GIFT_DLV_PROCESSING) {
            mianyu_buy_gift_log('renew order #' . $orderId . ' delivery not in processing #' . $deliveryId, 'warning');
            return;
        }
        if (intval($delivery['gift_order_id']) > 0 || intval($delivery['client_id']) !== intval($order['client_id'])) {
            mianyu_buy_gift_log('renew order #' . $orderId . ' delivery already bound or client mismatch #' . $deliveryId, 'warning');
            return;
        }
        $offset = self::applyOffset($orderId, $deliveryId, $order['client_id']);
        if ($offset === false) {
            mianyu_buy_gift_log('renew order #' . $orderId . ' offset failed', 'warning');
            return;
        }
        $renewId = 0;
        try {
            $renewId = intval(Db::table(mianyu_buy_gift_db_prefix() . 'addon_idcsmart_renew')
                ->where('order_id', $orderId)
                ->value('id'));
        } catch (\Throwable $e) {
            $renewId = 0;
        }
        Db::table(mianyu_buy_gift_table('delivery'))->where('id', $deliveryId)->update([
            'gift_order_id' => $orderId,
            'renew_id'      => $renewId,
            'update_time'   => time(),
        ]);
    }
}
