<?php

namespace addon\mianyu_buy_gift\controller;

use addon\mianyu_buy_gift\logic\DeliveryLogic;
use addon\mianyu_buy_gift\logic\GuardLogic;
use addon\mianyu_buy_gift\logic\QualifyLogic;
use addon\mianyu_buy_gift\logic\ReconcileLogic;
use think\facade\Db;

require_once dirname(__DIR__) . '/common.php';

/**
 * @title 买赠赠送记录
 * @desc 关系与交付明细查询、重试、核验、停止续送、来源找回与客户悬浮卡片
 * @use addon\mianyu_buy_gift\controller\AdminRecordController
 */
class AdminRecordController extends AdminBaseController
{
    /**
     * @title 赠送记录列表
     * @desc 按关系分页返回，附客户、活动、主主机、交付明细及赠品主机 IP 列表
     * @author 免域云
     * @version v1.0.0
     * @url /admin/v1/mianyu_buy_gift/record
     * @method GET
     * @namespace admin/v1
     * @param string keywords - 客户/关系/订单/主机关键词 validate:optional
     * @param int activity_id - 活动ID validate:optional
     * @param string relation_status - 关系状态 validate:optional
     * @param string delivery_status - 交付状态 validate:optional
     * @param string type - 交付类型 first/renew validate:optional
     * @param int client_id - 客户ID validate:optional
     * @param int page - 页码 validate:optional
     * @param int limit - 每页数量 validate:optional
     * @return array list - 关系列表
     * @return int count - 总数
     */
    public function list()
    {
        try {
            $param = $this->params();
            $relationTable = mianyu_buy_gift_table('relation');
            $deliveryTable = mianyu_buy_gift_table('delivery');
            $activityTable = mianyu_buy_gift_table('activity');

            $query = Db::table($relationTable)->alias('r');

            $keywords = trim((string) ($param['keywords'] ?? ''));
            if ($keywords !== '') {
                $matchedClientIds = [];
                if (mb_strlen($keywords) <= 100) {
                    try {
                        $matchedClientIds = Db::name('client')
                            ->where('username|email|phone', 'like', '%' . $keywords . '%')
                            ->limit(200)
                            ->column('id');
                    } catch (\Throwable $e) {
                        $matchedClientIds = [];
                    }
                }
                $isNumeric = ctype_digit($keywords) && intval($keywords) > 0;
                if (!$isNumeric && empty($matchedClientIds)) {
                    $query->where('r.id', 0);
                } else {
                    $query->where(function ($q) use ($keywords, $isNumeric, $matchedClientIds) {
                        if ($isNumeric) {
                            $num = intval($keywords);
                            $q->whereOr('r.id', $num)
                                ->whereOr('r.main_order_id', $num)
                                ->whereOr('r.main_host_id', $num)
                                ->whereOr('r.client_id', $num);
                        }
                        if (!empty($matchedClientIds)) {
                            $q->whereOr('r.client_id', 'in', array_map('intval', $matchedClientIds));
                        }
                    });
                }
            }

            $activityId = intval($param['activity_id'] ?? 0);
            if ($activityId > 0) {
                $query->where('r.activity_id', $activityId);
            }
            $clientId = intval($param['client_id'] ?? 0);
            if ($clientId > 0) {
                $query->where('r.client_id', $clientId);
            }
            $relationStatus = trim((string) ($param['relation_status'] ?? ''));
            if (in_array($relationStatus, [
                MIANYU_BUY_GIFT_REL_PENDING,
                MIANYU_BUY_GIFT_REL_FULFILLING,
                MIANYU_BUY_GIFT_REL_STOPPED,
                MIANYU_BUY_GIFT_REL_CANCELLED,
            ], true)) {
                $query->where('r.status', $relationStatus);
            }
            $deliveryStatus = trim((string) ($param['delivery_status'] ?? ''));
            $validDeliveryStatuses = [
                MIANYU_BUY_GIFT_DLV_WAITING,
                MIANYU_BUY_GIFT_DLV_PROCESSING,
                MIANYU_BUY_GIFT_DLV_SUCCESS,
                MIANYU_BUY_GIFT_DLV_FAILED,
                MIANYU_BUY_GIFT_DLV_PENDING_VERIFY,
                MIANYU_BUY_GIFT_DLV_CANCELLED,
            ];
            if (in_array($deliveryStatus, $validDeliveryStatuses, true)) {
                $query->whereRaw(
                    'r.id IN (SELECT relation_id FROM `' . $deliveryTable . '` WHERE status = ?)',
                    [$deliveryStatus]
                );
            }
            $type = trim((string) ($param['type'] ?? ''));
            if (in_array($type, ['first', 'renew'], true)) {
                $query->whereRaw(
                    'r.id IN (SELECT relation_id FROM `' . $deliveryTable . '` WHERE type = ?)',
                    [$type]
                );
            }

            $count = (clone $query)->count();
            $page = max(1, intval($param['page'] ?? 1));
            $limit = intval($param['limit'] ?? 20);
            if ($limit <= 0 || $limit > 200) {
                $limit = 20;
            }
            $rows = $query->order('r.id desc')->page($page, $limit)->select()->toArray();
            if (empty($rows)) {
                return $this->ok(['list' => [], 'count' => $count]);
            }

            $relationIds = array_values(array_unique(array_map('intval', array_column($rows, 'id'))));
            $clientIds = array_values(array_unique(array_map('intval', array_column($rows, 'client_id'))));
            $activityIds = array_values(array_unique(array_map('intval', array_column($rows, 'activity_id'))));

            $clients = [];
            if (!empty($clientIds)) {
                $clientRows = Db::name('client')
                    ->field('id,username,email,phone')
                    ->whereIn('id', $clientIds)
                    ->select()->toArray();
                foreach ($clientRows as $clientRow) {
                    $clients[intval($clientRow['id'])] = $clientRow;
                }
            }
            $activityNames = [];
            if (!empty($activityIds)) {
                $activityNames = Db::table($activityTable)->whereIn('id', $activityIds)->column('name', 'id');
            }

            $deliveries = Db::table($deliveryTable)
                ->whereIn('relation_id', $relationIds)
                ->order('id desc')
                ->select()->toArray();
            $deliveriesByRelation = [];
            $hostIds = array_map('intval', array_column($rows, 'main_host_id'));
            foreach ($deliveries as $delivery) {
                $relId = intval($delivery['relation_id']);
                $deliveriesByRelation[$relId][] = $delivery;
                if (intval($delivery['gift_host_id']) > 0) {
                    $hostIds[] = intval($delivery['gift_host_id']);
                }
                $giftHostIds = mianyu_buy_gift_json_decode($delivery['gift_host_ids'] ?? '');
                foreach ($giftHostIds as $hid) {
                    $hostIds[] = intval($hid);
                }
            }
            $hostMap = $this->hostInfoMap($hostIds);

            $list = [];
            foreach ($rows as $row) {
                $relId = intval($row['id']);
                $clientId = intval($row['client_id']);
                $activityId = intval($row['activity_id']);
                $snapshot = mianyu_buy_gift_json_decode($row['activity_snapshot'] ?? '');
                $qualification = mianyu_buy_gift_json_decode($row['qualification_snapshot'] ?? '');
                $mainHostId = intval($row['main_host_id']);
                $deliveryItems = [];
                foreach (($deliveriesByRelation[$relId] ?? []) as $delivery) {
                    $giftHostIds = [];
                    foreach (mianyu_buy_gift_json_decode($delivery['gift_host_ids'] ?? '') as $hid) {
                        $hid = intval($hid);
                        if ($hid > 0) {
                            $giftHostIds[] = $hid;
                        }
                    }
                    if (empty($giftHostIds) && intval($delivery['gift_host_id']) > 0) {
                        $giftHostIds[] = intval($delivery['gift_host_id']);
                    }
                    $giftHosts = [];
                    foreach (array_values(array_unique($giftHostIds)) as $hid) {
                        if (isset($hostMap[$hid])) {
                            $giftHosts[] = $hostMap[$hid];
                        }
                    }
                    $dStatus = (string) $delivery['status'];
                    $dType = (string) $delivery['type'];
                    $deliveryItems[] = [
                        'id'              => intval($delivery['id']),
                        'relation_id'     => $relId,
                        'type'            => $dType,
                        'type_text'       => $dType === 'renew'
                            ? mianyu_buy_gift_lang('delivery_type_renew')
                            : mianyu_buy_gift_lang('delivery_type_first'),
                        'status'          => $dStatus,
                        'status_text'     => mianyu_buy_gift_lang('status_' . $dStatus),
                        'attempts'        => intval($delivery['attempts'] ?? 0),
                        'last_error'      => (string) ($delivery['last_error'] ?? ''),
                        'trigger_order_id' => intval($delivery['trigger_order_id'] ?? 0),
                        'gift_order_id'   => intval($delivery['gift_order_id'] ?? 0),
                        'renew_id'        => intval($delivery['renew_id'] ?? 0),
                        'gift_host_id'    => intval($delivery['gift_host_id'] ?? 0),
                        'copies'          => intval($delivery['copies'] ?? 1),
                        'billing_cycle'   => (string) ($delivery['billing_cycle'] ?? ''),
                        'create_time'     => intval($delivery['create_time'] ?? 0),
                        'update_time'     => intval($delivery['update_time'] ?? 0),
                        'finish_time'     => intval($delivery['finish_time'] ?? 0),
                        'gift_hosts'      => $giftHosts,
                    ];
                }
                $relStatus = (string) $row['status'];
                $list[] = [
                    'id'                     => $relId,
                    'activity_id'            => $activityId,
                    'activity_name'          => (string) ($activityNames[$activityId] ?? ($snapshot['name'] ?? '')),
                    'client_id'              => $clientId,
                    'client'                 => $clients[$clientId] ?? null,
                    'main_order_id'          => intval($row['main_order_id']),
                    'main_host_id'           => $mainHostId,
                    'main_host'              => $hostMap[$mainHostId] ?? null,
                    'main_product_id'        => intval($row['main_product_id']),
                    'copies'                 => intval($snapshot['copies'] ?? 1),
                    'main_product_name'      => (string) ($snapshot['main']['product_name'] ?? ''),
                    'gift_product_name'      => (string) ($snapshot['gift']['product_name'] ?? ''),
                    'status'                 => $relStatus,
                    'status_text'            => mianyu_buy_gift_lang('rel_status_' . $relStatus),
                    'stop_reason'            => (string) ($row['stop_reason'] ?? ''),
                    'stop_time'              => intval($row['stop_time'] ?? 0),
                    'agreement_version'      => (string) ($row['agreement_version'] ?? ''),
                    'agreed_at'              => intval($row['agreed_at'] ?? 0),
                    'qualification_snapshot' => $qualification,
                    'deliveries'             => $deliveryItems,
                    'create_time'            => intval($row['create_time'] ?? 0),
                    'update_time'            => intval($row['update_time'] ?? 0),
                ];
            }
            return $this->ok(['list' => $list, 'count' => $count]);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    /**
     * @title 重试交付
     * @desc 仅失败/待核验/等待中的交付允许重试
     * @author 免域云
     * @version v1.0.0
     * @url /admin/v1/mianyu_buy_gift/record/retry
     * @method POST
     * @namespace admin/v1
     * @param int id - 交付ID validate:required
     */
    public function retry()
    {
        try {
            $param = $this->params();
            $id = intval($param['id'] ?? 0);
            if ($id <= 0) {
                return $this->fail(mianyu_buy_gift_lang('id_error'));
            }
            return $this->respond(DeliveryLogic::retry($id));
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    /**
     * @title 核验交付
     * @desc 按优惠明细标记回查原生订单，未知结果交付可人工核验
     * @author 免域云
     * @version v1.0.0
     * @url /admin/v1/mianyu_buy_gift/record/verify
     * @method POST
     * @namespace admin/v1
     * @param int id - 交付ID validate:required
     */
    public function verify()
    {
        try {
            $param = $this->params();
            $id = intval($param['id'] ?? 0);
            if ($id <= 0) {
                return $this->fail(mianyu_buy_gift_lang('id_error'));
            }
            $delivery = DeliveryLogic::get($id);
            if (empty($delivery)) {
                return $this->fail(mianyu_buy_gift_lang('delivery_not_exist'));
            }
            $verify = DeliveryLogic::verify($id, true);
            $fresh = DeliveryLogic::get($id);
            return $this->ok([
                'verify'   => $verify,
                'delivery' => $fresh ?: $delivery,
            ], mianyu_buy_gift_lang('verify_done'));
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    /**
     * @title 停止续送
     * @desc 停止生效中的买赠关系并取消未开始的交付，已发放赠品不回收
     * @author 免域云
     * @version v1.0.0
     * @url /admin/v1/mianyu_buy_gift/record/stop
     * @method POST
     * @namespace admin/v1
     * @param int relation_id - 关系ID validate:required
     */
    public function stop()
    {
        try {
            $param = $this->params();
            $relationId = intval($param['relation_id'] ?? 0);
            if ($relationId <= 0) {
                return $this->fail(mianyu_buy_gift_lang('id_error'));
            }
            $relation = Db::table(mianyu_buy_gift_table('relation'))->where('id', $relationId)->find();
            if (empty($relation)) {
                return $this->fail(mianyu_buy_gift_lang('relation_not_exist'));
            }
            if (!GuardLogic::stopRelation($relationId, 'admin')) {
                return $this->fail(mianyu_buy_gift_lang('relation_not_stoppable'));
            }
            return $this->ok(['relation_id' => $relationId], mianyu_buy_gift_lang('stop_success'));
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    /**
     * @title 来源找回预览
     * @desc 按订单号查询客户、主机与匹配活动，展示资格差异，不做任何写入
     * @author 免域云
     * @version v1.0.0
     * @url /admin/v1/mianyu_buy_gift/record/recover_preview
     * @method POST
     * @namespace admin/v1
     * @param int order_id - 主订单ID validate:required
     */
    public function recoverPreview()
    {
        try {
            $param = $this->params();
            $orderId = intval($param['order_id'] ?? 0);
            if ($orderId <= 0) {
                return $this->fail(mianyu_buy_gift_lang('id_error'));
            }
            return $this->respond(ReconcileLogic::recoverPreview($orderId));
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    /**
     * @title 来源找回执行
     * @desc 二次校验后补建买赠关系并发起首次赠品交付
     * @author 免域云
     * @version v1.0.0
     * @url /admin/v1/mianyu_buy_gift/record/recover
     * @method POST
     * @namespace admin/v1
     * @param int order_id - 主订单ID validate:required
     * @param int activity_id - 活动ID validate:required
     */
    public function recover()
    {
        try {
            $param = $this->params();
            $orderId = intval($param['order_id'] ?? 0);
            $activityId = intval($param['activity_id'] ?? 0);
            if ($orderId <= 0 || $activityId <= 0) {
                return $this->fail(mianyu_buy_gift_lang('id_error'));
            }
            return $this->respond(ReconcileLogic::recover($orderId, $activityId));
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    /**
     * @title 客户悬浮卡片
     * @desc 只读查询客户基础信息、认证状态、会员等级与买赠统计
     * @author 免域云
     * @version v1.0.0
     * @url /admin/v1/mianyu_buy_gift/record/client_card
     * @method GET
     * @namespace admin/v1
     * @param int client_id - 客户ID validate:required
     */
    public function clientCard()
    {
        try {
            $param = $this->params();
            $clientId = intval($param['client_id'] ?? 0);
            if ($clientId <= 0) {
                return $this->fail(mianyu_buy_gift_lang('id_error'));
            }
            $client = Db::name('client')
                ->field('id,username,email,phone,credit,status,create_time')
                ->where('id', $clientId)
                ->find();
            if (empty($client)) {
                return $this->fail(mianyu_buy_gift_lang('client_not_exist'));
            }
            $level = QualifyLogic::clientLevel($clientId);
            $relationTable = mianyu_buy_gift_table('relation');
            $totalRelations = 0;
            $fulfillingRelations = 0;
            try {
                $totalRelations = Db::table($relationTable)->where('client_id', $clientId)->count();
                $fulfillingRelations = Db::table($relationTable)
                    ->where('client_id', $clientId)
                    ->where('status', MIANYU_BUY_GIFT_REL_FULFILLING)
                    ->count();
            } catch (\Throwable $e) {
                $totalRelations = 0;
                $fulfillingRelations = 0;
            }
            return $this->ok([
                'id'            => intval($client['id']),
                'username'      => (string) ($client['username'] ?? ''),
                'email'         => (string) ($client['email'] ?? ''),
                'phone'         => (string) ($client['phone'] ?? ''),
                'credit'        => floatval($client['credit'] ?? 0),
                'status'        => intval($client['status'] ?? 0),
                'create_time'   => intval($client['create_time'] ?? 0),
                'certified'     => QualifyLogic::checkCert($clientId),
                'level_id'      => intval($level['level_id'] ?? 0),
                'level_name'    => (string) ($level['name'] ?? ''),
                'client_type'   => QualifyLogic::clientType($clientId),
                'total_relations' => $totalRelations,
                'fulfilling_relations' => $fulfillingRelations,
            ]);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    private function hostInfoMap(array $hostIds)
    {
        $hostIds = array_values(array_unique(array_filter(array_map('intval', $hostIds))));
        if (empty($hostIds)) {
            return [];
        }
        $hosts = Db::name('host')
            ->field('id,name,status,due_time,billing_cycle_name,product_id,is_delete')
            ->whereIn('id', $hostIds)
            ->select()->toArray();
        $productIds = array_values(array_unique(array_map('intval', array_column($hosts, 'product_id'))));
        $productNames = [];
        if (!empty($productIds)) {
            try {
                $productNames = Db::name('product')->whereIn('id', $productIds)->column('name', 'id');
            } catch (\Throwable $e) {
                $productNames = [];
            }
        }
        $ipMap = [];
        try {
            $ipRows = Db::name('host_ip')
                ->field('host_id,dedicate_ip,assign_ip')
                ->whereIn('host_id', array_column($hosts, 'id'))
                ->select()->toArray();
            foreach ($ipRows as $ipRow) {
                $hid = intval($ipRow['host_id']);
                if (!isset($ipMap[$hid])) {
                    $ipMap[$hid] = [];
                }
                $ips = [];
                $dedicate = trim((string) ($ipRow['dedicate_ip'] ?? ''));
                if ($dedicate !== '') {
                    $ips[] = $dedicate;
                }
                $assign = (string) ($ipRow['assign_ip'] ?? '');
                if ($assign !== '') {
                    foreach (explode(',', $assign) as $item) {
                        $item = trim($item);
                        if ($item !== '') {
                            $ips[] = $item;
                        }
                    }
                }
                foreach ($ips as $ip) {
                    if (!in_array($ip, $ipMap[$hid], true)) {
                        $ipMap[$hid][] = $ip;
                    }
                }
            }
        } catch (\Throwable $e) {
            $ipMap = [];
        }
        $map = [];
        foreach ($hosts as $host) {
            $hid = intval($host['id']);
            $productId = intval($host['product_id'] ?? 0);
            $map[$hid] = [
                'id'                 => $hid,
                'name'               => (string) ($host['name'] ?? ''),
                'status'             => (string) ($host['status'] ?? ''),
                'due_time'           => intval($host['due_time'] ?? 0),
                'billing_cycle_name' => (string) ($host['billing_cycle_name'] ?? ''),
                'is_delete'          => intval($host['is_delete'] ?? 0),
                'product_id'         => $productId,
                'product_name'       => (string) ($productNames[$productId] ?? ''),
                'ip_list'            => $ipMap[$hid] ?? [],
            ];
        }
        return $map;
    }
}
