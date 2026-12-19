<?php

namespace addon\mianyu_buy_gift\controller\clientarea;

use addon\mianyu_buy_gift\logic\QualifyLogic;
use think\facade\Db;

require_once dirname(dirname(__DIR__)) . '/common.php';

/**
 * @title 前台我的赠品
 * @desc 当前客户的待支付主单、买赠关系与赠品交付记录（含主机与 IP）
 * @use addon\mianyu_buy_gift\controller\clientarea\GiftController
 */
class GiftController extends ClientBaseController
{
    /**
     * @title 我的赠品
     * @desc 返回唯一待支付主单、买赠关系列表及赠品主机与 IP 明细
     * @author 免域云
     * @version v1.0.0
     * @url /console/v1/mianyu_buy_gift/gifts
     * @method GET
     * @namespace console/v1
     * @return \think\response\Json
     */
    public function index()
    {
        try {
            $clientId = $this->clientId();
            if ($clientId <= 0) {
                return $this->notLogin();
            }
            $pending = QualifyLogic::pendingMainOrder($clientId);
            if ($pending !== null) {
                $pending['status_text'] = mianyu_buy_gift_lang('rel_status_pending');
            }
            $relations = Db::table(mianyu_buy_gift_table('relation'))
                ->where('client_id', $clientId)
                ->order('id desc')
                ->select()->toArray();
            if (empty($relations)) {
                return $this->ok(['pending_order' => $pending, 'relations' => []]);
            }
            $relationIds = array_values(array_unique(array_map('intval', array_column($relations, 'id'))));
            $deliveryRows = Db::table(mianyu_buy_gift_table('delivery'))
                ->whereIn('relation_id', $relationIds)
                ->order('id desc')
                ->select()->toArray();
            $deliveriesByRelation = [];
            $hostIds = [];
            foreach ($deliveryRows as $delivery) {
                $deliveriesByRelation[intval($delivery['relation_id'])][] = $delivery;
                foreach (mianyu_buy_gift_json_decode($delivery['gift_host_ids'] ?? '') as $hid) {
                    $hid = intval($hid);
                    if ($hid > 0) {
                        $hostIds[] = $hid;
                    }
                }
                if (intval($delivery['gift_host_id'] ?? 0) > 0) {
                    $hostIds[] = intval($delivery['gift_host_id']);
                }
            }
            $hostMap = $this->hostInfoMap($hostIds);

            $list = [];
            foreach ($relations as $relation) {
                $relId = intval($relation['id']);
                $snapshot = mianyu_buy_gift_json_decode($relation['activity_snapshot'] ?? '');
                $relStatus = (string) $relation['status'];
                $deliveryItems = [];
                foreach (($deliveriesByRelation[$relId] ?? []) as $delivery) {
                    $dType = (string) $delivery['type'];
                    $dStatus = (string) $delivery['status'];
                    $deliveryHostIds = [];
                    foreach (mianyu_buy_gift_json_decode($delivery['gift_host_ids'] ?? '') as $hid) {
                        $hid = intval($hid);
                        if ($hid > 0) {
                            $deliveryHostIds[] = $hid;
                        }
                    }
                    if (empty($deliveryHostIds) && intval($delivery['gift_host_id'] ?? 0) > 0) {
                        $deliveryHostIds[] = intval($delivery['gift_host_id']);
                    }
                    $giftHosts = [];
                    foreach (array_values(array_unique($deliveryHostIds)) as $hid) {
                        if (isset($hostMap[$hid])) {
                            $giftHosts[] = $hostMap[$hid];
                        }
                    }
                    $deliveryItems[] = [
                        'id'          => intval($delivery['id']),
                        'relation_id' => $relId,
                        'type'        => $dType,
                        'type_text'   => $dType === 'renew'
                            ? mianyu_buy_gift_lang('delivery_type_renew')
                            : mianyu_buy_gift_lang('delivery_type_first'),
                        'status'      => $dStatus,
                        'status_text' => mianyu_buy_gift_lang('status_' . $dStatus),
                        'copies'      => intval($delivery['copies'] ?? 1),
                        'billing_cycle' => (string) ($delivery['billing_cycle'] ?? ''),
                        'last_error'  => (string) ($delivery['last_error'] ?? ''),
                        'create_time' => intval($delivery['create_time'] ?? 0),
                        'finish_time' => intval($delivery['finish_time'] ?? 0),
                        'gift_hosts'  => $giftHosts,
                    ];
                }
                $list[] = [
                    'id'                => $relId,
                    'activity_id'       => intval($relation['activity_id']),
                    'activity_name'     => (string) ($snapshot['name'] ?? ''),
                    'status'            => $relStatus,
                    'status_text'       => mianyu_buy_gift_lang('rel_status_' . $relStatus),
                    'stop_reason'       => (string) ($relation['stop_reason'] ?? ''),
                    'stop_time'         => intval($relation['stop_time'] ?? 0),
                    'main_order_id'     => intval($relation['main_order_id']),
                    'main_host_id'      => intval($relation['main_host_id']),
                    'copies'            => max(1, intval($snapshot['copies'] ?? 1)),
                    'main_product_name' => (string) ($snapshot['main']['product_name'] ?? ''),
                    'gift_product_name' => (string) ($snapshot['gift']['product_name'] ?? ''),
                    'create_time'       => intval($relation['create_time'] ?? 0),
                    'deliveries'        => $deliveryItems,
                ];
            }
            return $this->ok(['pending_order' => $pending, 'relations' => $list]);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    /**
     * 赠品主机信息（含产品名与 IP 列表）
     */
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
            $hostStatus = (string) ($host['status'] ?? '');
            $statusText = mianyu_buy_gift_lang('host_status_' . $hostStatus);
            if ($statusText === 'host_status_' . $hostStatus) {
                $statusText = $hostStatus;
            }
            $map[$hid] = [
                'id'                 => $hid,
                'name'               => (string) ($host['name'] ?? ''),
                'status'             => $hostStatus,
                'status_text'        => $statusText,
                'product_name'       => (string) ($productNames[$productId] ?? ''),
                'due_time'           => intval($host['due_time'] ?? 0),
                'billing_cycle_name' => (string) ($host['billing_cycle_name'] ?? ''),
                'is_delete'          => intval($host['is_delete'] ?? 0),
                'ip_list'            => $ipMap[$hid] ?? [],
            ];
        }
        return $map;
    }
}
