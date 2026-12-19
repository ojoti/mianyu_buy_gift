<?php

namespace addon\mianyu_buy_gift\logic;

use think\facade\Db;

require_once dirname(__DIR__) . '/common.php';

/**
 * 买赠准入资格校验逻辑
 */
class QualifyLogic
{
    /**
     * 准入校验（下单前调用，同时产出资格快照）
     */
    public static function check(array $activity, $clientId, array $extra = [])
    {
        $clientId = intval($clientId);
        $agreement = ActivityLogic::agreement($activity);
        $result = [
            'pass'      => false,
            'code'      => '',
            'msg'       => '',
            'snapshot'  => [],
            'agreement' => $agreement,
            'pending'   => null,
        ];

        if ($clientId <= 0) {
            $result['code'] = 'not_login';
            $result['msg'] = mianyu_buy_gift_lang('please_login');
            return $result;
        }

        if (intval(mianyu_buy_gift_settings('enable_new_order')) !== 1) {
            $result['code'] = 'plugin_off';
            $result['msg'] = mianyu_buy_gift_lang('new_order_disabled');
            return $result;
        }

        $now = time();
        $startTime = intval($activity['start_time'] ?? 0);
        $endTime = intval($activity['end_time'] ?? 0);
        $available = intval($activity['status'] ?? 0) === 1
            && ($startTime === 0 || $startTime <= $now)
            && ($endTime === 0 || $endTime > $now);
        if (!$available) {
            $result['code'] = 'activity_unavailable';
            $result['msg'] = mianyu_buy_gift_lang('activity_unavailable');
            return $result;
        }

        $pending = self::pendingMainOrder($clientId);
        if ($pending !== null) {
            $result['code'] = 'exist_pending';
            $result['msg'] = mianyu_buy_gift_lang('exist_pending_order');
            $result['pending'] = $pending;
            return $result;
        }

        if ($agreement['required']) {
            $accept = $extra['agreement_accept'] ?? 0;
            $accepted = ($accept === true || $accept === 1 || $accept === '1' || $accept === 'true');
            if (!$accepted) {
                $result['code'] = 'agreement_required';
                $result['msg'] = mianyu_buy_gift_lang('agreement_required');
                return $result;
            }
            $hash = (string) ($extra['agreement_hash'] ?? '');
            if ($hash === '' || !hash_equals($agreement['hash'], $hash)) {
                $result['code'] = 'agreement_changed';
                $result['msg'] = mianyu_buy_gift_lang('agreement_changed');
                return $result;
            }
        }

        $certified = self::checkCert($clientId);
        if (intval($activity['require_certification'] ?? 0) === 1 && !$certified) {
            $result['code'] = 'cert_required';
            $result['msg'] = mianyu_buy_gift_lang('cert_required');
            return $result;
        }

        $clientType = self::clientType($clientId);
        $needType = (string) ($activity['client_type'] ?? 'all');
        if (in_array($needType, ['new', 'old'], true) && $needType !== $clientType) {
            $result['code'] = 'client_type';
            $result['msg'] = $needType === 'new'
                ? mianyu_buy_gift_lang('only_new_client')
                : mianyu_buy_gift_lang('only_old_client');
            return $result;
        }

        $level = self::clientLevel($clientId);
        $levelMode = (string) ($activity['client_level_mode'] ?? 'all');
        $levelIds = self::parseIds($activity['client_level_ids'] ?? '');
        $levelMatch = true;
        if ($levelMode === 'include') {
            $levelMatch = $level['level_id'] > 0 && in_array($level['level_id'], $levelIds, true);
            if (!$levelMatch) {
                $result['code'] = 'client_level';
                $result['msg'] = mianyu_buy_gift_lang('client_level_not_included');
                return $result;
            }
        } elseif ($levelMode === 'exclude') {
            $levelMatch = !($level['level_id'] > 0 && in_array($level['level_id'], $levelIds, true));
            if (!$levelMatch) {
                $result['code'] = 'client_level';
                $result['msg'] = mianyu_buy_gift_lang('client_level_excluded');
                return $result;
            }
        }

        if (!self::configValid($activity)) {
            $result['code'] = 'invalid_config';
            $result['msg'] = mianyu_buy_gift_lang('activity_config_invalid');
            return $result;
        }

        $used = Db::table(mianyu_buy_gift_table('relation'))
            ->where('activity_id', intval($activity['id']))
            ->where('client_id', $clientId)
            ->whereIn('status', [MIANYU_BUY_GIFT_REL_PENDING, MIANYU_BUY_GIFT_REL_FULFILLING])
            ->count();
        $limit = intval($activity['limit_per_client'] ?? 0);
        if ($limit > 0 && $used >= $limit) {
            $result['code'] = 'limit_reached';
            $result['msg'] = mianyu_buy_gift_lang('limit_reached');
            return $result;
        }

        $result['pass'] = true;
        $result['code'] = 'ok';
        $result['msg'] = '';
        $result['snapshot'] = [
            'certified'   => $certified,
            'client_type' => $clientType,
            'level_id'    => intval($level['level_id']),
            'level_name'  => (string) $level['name'],
            'level_match' => $levelMatch,
            'used_limit'  => $used + 1,
            'checked_at'  => $now,
        ];
        return $result;
    }

    /**
     * 前台活动页预检（不要求已勾选协议，仅做展示）
     */
    public static function preview(array $activity, $clientId)
    {
        $clientId = intval($clientId);
        $agreement = ActivityLogic::agreement($activity);
        if ($clientId <= 0) {
            return [
                'can_buy'     => false,
                'code'        => 'not_login',
                'reason'      => mianyu_buy_gift_lang('please_login'),
                'used_limit'  => 0,
                'limit'       => intval($activity['limit_per_client'] ?? 0),
                'remain'      => null,
                'joined'      => false,
                'pending'     => null,
            ];
        }
        $res = self::check($activity, $clientId, [
            'agreement_accept' => 1,
            'agreement_hash'   => $agreement['hash'],
        ]);
        $used = Db::table(mianyu_buy_gift_table('relation'))
            ->where('activity_id', intval($activity['id']))
            ->where('client_id', $clientId)
            ->whereIn('status', [MIANYU_BUY_GIFT_REL_PENDING, MIANYU_BUY_GIFT_REL_FULFILLING])
            ->count();
        $limit = intval($activity['limit_per_client'] ?? 0);
        $joined = Db::table(mianyu_buy_gift_table('relation'))
            ->where('activity_id', intval($activity['id']))
            ->where('client_id', $clientId)
            ->where('status', MIANYU_BUY_GIFT_REL_FULFILLING)
            ->count() > 0;
        return [
            'can_buy'    => $res['pass'],
            'code'       => $res['code'],
            'reason'     => $res['pass'] ? '' : $res['msg'],
            'used_limit' => $used,
            'limit'      => $limit,
            'remain'     => $limit > 0 ? max(0, $limit - $used) : null,
            'joined'     => $joined,
            'pending'    => $res['pending'] ?? null,
        ];
    }

    /**
     * 客户当前待支付的买赠主订单（全局唯一待支付约束）
     */
    public static function pendingMainOrder($clientId)
    {
        $clientId = intval($clientId);
        if ($clientId <= 0) {
            return null;
        }
        $relations = Db::table(mianyu_buy_gift_table('relation'))
            ->where('client_id', $clientId)
            ->where('status', MIANYU_BUY_GIFT_REL_PENDING)
            ->order('id desc')
            ->select()->toArray();
        if (empty($relations)) {
            return null;
        }
        foreach ($relations as $relation) {
            $order = Db::name('order')->where('id', intval($relation['main_order_id']))->find();
            if (empty($order)) {
                continue;
            }
            if (!in_array($order['status'], ['Unpaid', 'WaitUpload', 'WaitReview', 'ReviewFail'], true)) {
                continue;
            }
            $snapshot = mianyu_buy_gift_json_decode($relation['activity_snapshot'] ?? '');
            $unpaidTimeout = intval($order['unpaid_timeout'] ?? 0);
            $remain = $unpaidTimeout > 0 ? max(0, $unpaidTimeout - time()) : 0;
            return [
                'relation_id'     => intval($relation['id']),
                'order_id'        => intval($order['id']),
                'activity_id'     => intval($relation['activity_id']),
                'activity_name'   => (string) ($snapshot['name'] ?? ''),
                'main_product'    => (string) ($snapshot['main']['product_name'] ?? ''),
                'gift_product'    => (string) ($snapshot['gift']['product_name'] ?? ''),
                'copies'          => intval($snapshot['copies'] ?? 1),
                'amount'          => floatval($order['amount'] ?? 0),
                'order_status'    => (string) $order['status'],
                'unpaid_timeout'  => $unpaidTimeout,
                'remain_pay_time' => $remain,
                'create_time'     => intval($order['create_time'] ?? 0),
            ];
        }
        return null;
    }

    /**
     * 实名认证状态（通过原生认证插件钩子）
     */
    public static function checkCert($clientId)
    {
        $clientId = intval($clientId);
        if ($clientId <= 0 || !function_exists('check_certification')) {
            return false;
        }
        try {
            return (bool) check_certification($clientId);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 新老用户判定（原生规则）
     */
    public static function clientType($clientId)
    {
        $clientId = intval($clientId);
        if ($clientId <= 0 || !function_exists('new_client')) {
            return 'old';
        }
        try {
            return new_client($clientId) ? 'new' : 'old';
        } catch (\Throwable $e) {
            return 'old';
        }
    }

    /**
     * 客户会员等级（只读查询会员等级插件表，缺失时返回 0）
     */
    public static function clientLevel($clientId)
    {
        $clientId = intval($clientId);
        $result = ['level_id' => 0, 'name' => ''];
        if ($clientId <= 0) {
            return $result;
        }
        try {
            $levelId = intval(Db::name('addon_idcsmart_client_level_client_link')
                ->where('client_id', $clientId)
                ->value('addon_idcsmart_client_level_id'));
            if ($levelId > 0) {
                $result['level_id'] = $levelId;
                $result['name'] = (string) Db::name('addon_idcsmart_client_level')
                    ->where('id', $levelId)
                    ->value('name');
            }
        } catch (\Throwable $e) {
            // 未安装会员等级插件时视为无等级
        }
        return $result;
    }

    /**
     * 协议确认日志
     */
    public static function agreeLog($clientId, $activityId, $orderId, array $agreement)
    {
        try {
            $ip = '';
            $ua = '';
            if (function_exists('request')) {
                $request = request();
                try {
                    $ip = (string) $request->ip();
                } catch (\Throwable $e) {
                    $ip = '';
                }
                try {
                    $ua = (string) $request->header('user-agent', '');
                } catch (\Throwable $e) {
                    $ua = '';
                }
            }
            Db::table(mianyu_buy_gift_table('agreement_log'))->insert([
                'client_id'         => intval($clientId),
                'activity_id'       => intval($activityId),
                'order_id'          => intval($orderId),
                'agreement_version' => (string) ($agreement['version'] ?? ''),
                'agreement_hash'    => (string) ($agreement['hash'] ?? ''),
                'agreement_title'   => mb_substr((string) ($agreement['title'] ?? ''), 0, 100),
                'ip'                => mb_substr($ip, 0, 45),
                'user_agent'        => mb_substr($ua, 0, 255),
                'agreed_time'       => time(),
            ]);
        } catch (\Throwable $e) {
            mianyu_buy_gift_log('agreement log failed: ' . $e->getMessage(), 'warning');
        }
    }

    private static function configValid(array $activity)
    {
        $main = $activity['main'] ?? [];
        $gift = $activity['gift'] ?? [];
        if (empty($main['config_options']) || !is_array($main['config_options'])) {
            return false;
        }
        if (empty($gift['config_options']) || !is_array($gift['config_options'])) {
            return false;
        }
        foreach ([$main, $gift] as $conf) {
            $productId = intval($conf['product_id'] ?? 0);
            if ($productId <= 0) {
                return false;
            }
            $product = Db::name('product')->where('id', $productId)->find();
            if (empty($product)) {
                return false;
            }
        }
        return true;
    }

    private static function parseIds($value)
    {
        $parts = is_array($value) ? $value : explode(',', (string) $value);
        $ids = [];
        foreach ($parts as $part) {
            $id = intval(trim((string) $part));
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        return array_values(array_unique($ids));
    }
}
