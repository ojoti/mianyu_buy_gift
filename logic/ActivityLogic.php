<?php

namespace addon\mianyu_buy_gift\logic;

use think\facade\Db;

require_once dirname(__DIR__) . '/common.php';

/**
 * 买赠活动配置逻辑
 */
class ActivityLogic
{
    const THEMES = ['classic', 'showcase'];
    const CLIENT_TYPES = ['all', 'new', 'old'];
    const LEVEL_MODES = ['all', 'include', 'exclude'];

    /**
     * 后台活动列表
     */
    public static function listForAdmin(array $param = [])
    {
        $query = Db::table(mianyu_buy_gift_table('activity'));
        $keywords = trim((string) ($param['keywords'] ?? ''));
        if ($keywords !== '') {
            $query->where('name', 'like', '%' . $keywords . '%');
        }
        if (isset($param['status']) && $param['status'] !== '' && $param['status'] !== null) {
            $query->where('status', intval($param['status']));
        }
        $count = (clone $query)->count();
        $page = max(1, intval($param['page'] ?? 1));
        $limit = intval($param['limit'] ?? 20);
        if ($limit <= 0 || $limit > 200) {
            $limit = 20;
        }
        $rows = $query->order('sort_order desc, id desc')
            ->page($page, $limit)
            ->select()->toArray();
        $products = self::productsMap($rows);
        $list = [];
        foreach ($rows as $row) {
            $item = self::decodeRow($row);
            if ($item === null) {
                continue;
            }
            $list[] = self::formatAdminRow($item, $products);
        }
        return ['list' => $list, 'count' => $count];
    }

    /**
     * 后台活动详情
     */
    public static function detailForAdmin($id)
    {
        $row = Db::table(mianyu_buy_gift_table('activity'))->where('id', intval($id))->find();
        if (empty($row)) {
            return null;
        }
        return self::decodeRow($row);
    }

    /**
     * 保存活动（新建/编辑）
     */
    public static function save(array $param, $id = 0)
    {
        $id = intval($id);
        $name = trim((string) ($param['name'] ?? ''));
        if ($name === '') {
            return ['status' => 400, 'msg' => mianyu_buy_gift_lang('activity_name_required')];
        }
        if (mb_strlen($name) > 100) {
            return ['status' => 400, 'msg' => mianyu_buy_gift_lang('activity_name_too_long')];
        }
        $copies = intval($param['copies'] ?? 1);
        if ($copies < 1 || $copies > 100) {
            return ['status' => 400, 'msg' => mianyu_buy_gift_lang('copies_invalid')];
        }
        $theme = (string) ($param['theme_default'] ?? 'classic');
        if (!in_array($theme, self::THEMES, true)) {
            $theme = 'classic';
        }
        $clientType = (string) ($param['client_type'] ?? 'all');
        if (!in_array($clientType, self::CLIENT_TYPES, true)) {
            $clientType = 'all';
        }
        $levelMode = (string) ($param['client_level_mode'] ?? 'all');
        if (!in_array($levelMode, self::LEVEL_MODES, true)) {
            $levelMode = 'all';
        }
        $levelIds = self::normalizeIdList($param['client_level_ids'] ?? '');
        $limit = max(0, intval($param['limit_per_client'] ?? 0));
        $startTime = self::toTimestamp($param['start_time'] ?? 0);
        $endTime = self::toTimestamp($param['end_time'] ?? 0);
        if ($startTime > 0 && $endTime > 0 && $endTime <= $startTime) {
            return ['status' => 400, 'msg' => mianyu_buy_gift_lang('time_range_invalid')];
        }

        $main = self::normalizeProductInput($param['main'] ?? [], 'main');
        $gift = self::normalizeProductInput($param['gift'] ?? [], 'gift');
        if ($main === null) {
            return ['status' => 400, 'msg' => mianyu_buy_gift_lang('main_product_invalid')];
        }
        if ($gift === null) {
            return ['status' => 400, 'msg' => mianyu_buy_gift_lang('gift_product_invalid')];
        }
        if (intval($main['product_id']) === intval($gift['product_id'])) {
            return ['status' => 400, 'msg' => mianyu_buy_gift_lang('product_cannot_same')];
        }

        $now = time();
        $data = [
            'name'                  => $name,
            'description'           => (string) ($param['description'] ?? ''),
            'status'                => intval($param['status'] ?? 1) === 1 ? 1 : 0,
            'theme_default'         => $theme,
            'start_time'            => $startTime,
            'end_time'              => $endTime,
            'copies'                => $copies,
            'require_certification' => intval($param['require_certification'] ?? 0) === 1 ? 1 : 0,
            'client_type'           => $clientType,
            'client_level_mode'     => $levelMode,
            'client_level_ids'      => $levelIds,
            'limit_per_client'      => $limit,
            'agreement_required'    => intval($param['agreement_required'] ?? 0) === 1 ? 1 : 0,
            'agreement_title'       => mb_substr(trim((string) ($param['agreement_title'] ?? '')), 0, 100),
            'agreement_content'     => (string) ($param['agreement_content'] ?? ''),
            'sort_order'            => intval($param['sort_order'] ?? 0),
            'update_time'           => $now,
        ];

        $prefix = mianyu_buy_gift_db_prefix();
        $table = mianyu_buy_gift_table('activity');
        $productTable = mianyu_buy_gift_table('activity_product');
        Db::startTrans();
        try {
            if ($id > 0) {
                $exists = Db::table($table)->where('id', $id)->find();
                if (empty($exists)) {
                    Db::rollback();
                    return ['status' => 400, 'msg' => mianyu_buy_gift_lang('activity_not_exist')];
                }
                Db::table($table)->where('id', $id)->update($data);
            } else {
                $data['create_time'] = $now;
                $id = (int) Db::table($table)->insertGetId($data);
            }
            Db::table($productTable)->where('activity_id', $id)->delete();
            foreach (['main' => $main, 'gift' => $gift] as $role => $item) {
                $productName = trim((string) ($item['product_name'] ?? ''));
                if ($productName === '') {
                    $productName = (string) Db::name('product')->where('id', intval($item['product_id']))->value('name');
                }
                if ($productName === '') {
                    $productName = '#' . intval($item['product_id']);
                }
                $configOptions = $item['config_options'];
                $billingCycle = (string) ($configOptions['cycle'] ?? $item['billing_cycle'] ?? '');
                $cycleName = trim((string) ($item['cycle_name'] ?? ''));
                if ($cycleName === '') {
                    $cycleName = (string) ($configOptions['cycle_name'] ?? $billingCycle);
                }
                Db::table($productTable)->insert([
                    'activity_id'    => $id,
                    'role'           => $role,
                    'product_id'     => intval($item['product_id']),
                    'product_name'   => mb_substr($productName, 0, 200),
                    'billing_cycle'  => mb_substr($billingCycle, 0, 64),
                    'cycle_name'     => mb_substr($cycleName, 0, 100),
                    'config_options' => json_encode($configOptions, JSON_UNESCAPED_UNICODE),
                    'config_summary' => mb_substr(self::configSummary($configOptions), 0, 500),
                    'price_snapshot' => round(floatval($item['price_snapshot'] ?? 0), 2),
                    'create_time'    => $now,
                    'update_time'    => $now,
                ]);
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            return ['status' => 400, 'msg' => $e->getMessage()];
        }
        return ['status' => 200, 'msg' => mianyu_buy_gift_lang('save_success'), 'data' => ['id' => $id]];
    }

    public static function setStatus($id, $status)
    {
        $id = intval($id);
        $status = intval($status) === 1 ? 1 : 0;
        $row = Db::table(mianyu_buy_gift_table('activity'))->where('id', $id)->find();
        if (empty($row)) {
            return ['status' => 400, 'msg' => mianyu_buy_gift_lang('activity_not_exist')];
        }
        Db::table(mianyu_buy_gift_table('activity'))->where('id', $id)->update([
            'status'      => $status,
            'update_time' => time(),
        ]);
        return ['status' => 200, 'msg' => mianyu_buy_gift_lang('save_success'), 'data' => ['id' => $id, 'status' => $status]];
    }

    public static function copy($id)
    {
        $id = intval($id);
        $row = self::detailForAdmin($id);
        if ($row === null) {
            return ['status' => 400, 'msg' => mianyu_buy_gift_lang('activity_not_exist')];
        }
        $now = time();
        $activityTable = mianyu_buy_gift_table('activity');
        $productTable = mianyu_buy_gift_table('activity_product');
        Db::startTrans();
        try {
            $newId = (int) Db::table($activityTable)->insertGetId([
                'name'                  => mb_substr($row['name'] . mianyu_buy_gift_lang('copy_suffix'), 0, 100),
                'description'           => (string) ($row['description'] ?? ''),
                'status'                => 0,
                'theme_default'         => $row['theme_default'],
                'start_time'            => intval($row['start_time']),
                'end_time'              => intval($row['end_time']),
                'copies'                => intval($row['copies']),
                'require_certification' => intval($row['require_certification']),
                'client_type'           => $row['client_type'],
                'client_level_mode'     => $row['client_level_mode'],
                'client_level_ids'      => $row['client_level_ids'],
                'limit_per_client'      => intval($row['limit_per_client']),
                'agreement_required'    => intval($row['agreement_required']),
                'agreement_title'       => (string) $row['agreement_title'],
                'agreement_content'     => (string) $row['agreement_content'],
                'sort_order'            => intval($row['sort_order']),
                'create_time'           => $now,
                'update_time'           => $now,
            ]);
            foreach (['main', 'gift'] as $role) {
                $p = $row[$role] ?? null;
                if (empty($p)) {
                    continue;
                }
                Db::table($productTable)->insert([
                    'activity_id'    => $newId,
                    'role'           => $role,
                    'product_id'     => intval($p['product_id']),
                    'product_name'   => $p['product_name'],
                    'billing_cycle'  => $p['billing_cycle'],
                    'cycle_name'     => $p['cycle_name'],
                    'config_options' => json_encode($p['config_options'], JSON_UNESCAPED_UNICODE),
                    'config_summary' => (string) $p['config_summary'],
                    'price_snapshot' => $p['price_snapshot'],
                    'create_time'    => $now,
                    'update_time'    => $now,
                ]);
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            return ['status' => 400, 'msg' => $e->getMessage()];
        }
        return ['status' => 200, 'msg' => mianyu_buy_gift_lang('copy_success'), 'data' => ['id' => $newId]];
    }

    public static function delete($id)
    {
        $id = intval($id);
        $row = Db::table(mianyu_buy_gift_table('activity'))->where('id', $id)->find();
        if (empty($row)) {
            return ['status' => 400, 'msg' => mianyu_buy_gift_lang('activity_not_exist')];
        }
        $used = Db::table(mianyu_buy_gift_table('relation'))->where('activity_id', $id)->count();
        if ($used > 0) {
            return ['status' => 400, 'msg' => mianyu_buy_gift_lang('activity_has_relations')];
        }
        Db::table(mianyu_buy_gift_table('activity_product'))->where('activity_id', $id)->delete();
        Db::table(mianyu_buy_gift_table('activity'))->where('id', $id)->delete();
        return ['status' => 200, 'msg' => mianyu_buy_gift_lang('delete_success')];
    }

    public static function sort(array $ids)
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        $total = count($ids);
        foreach ($ids as $index => $id) {
            Db::table(mianyu_buy_gift_table('activity'))->where('id', $id)->update([
                'sort_order'  => $total - $index,
                'update_time' => time(),
            ]);
        }
        return ['status' => 200, 'msg' => mianyu_buy_gift_lang('save_success')];
    }

    /**
     * 前台/下单可用活动（启用且在时间窗口内）
     */
    public static function getAvailableActivities($clientId = 0)
    {
        $now = time();
        $rows = Db::table(mianyu_buy_gift_table('activity'))
            ->where('status', 1)
            ->where(function ($query) use ($now) {
                $query->where('start_time', 0)->whereOr('start_time', '<=', $now);
            })
            ->where(function ($query) use ($now) {
                $query->where('end_time', 0)->whereOr('end_time', '>', $now);
            })
            ->order('sort_order desc, id desc')
            ->select()->toArray();
        $result = [];
        foreach ($rows as $row) {
            $item = self::decodeRow($row);
            if ($item !== null && !empty($item['main']) && !empty($item['gift'])) {
                $result[] = $item;
            }
        }
        return $result;
    }

    /**
     * 查找某个可用活动
     */
    public static function findAvailable($id)
    {
        $id = intval($id);
        if ($id <= 0) {
            return null;
        }
        $now = time();
        $row = Db::table(mianyu_buy_gift_table('activity'))
            ->where('id', $id)
            ->where('status', 1)
            ->where(function ($query) use ($now) {
                $query->where('start_time', 0)->whereOr('start_time', '<=', $now);
            })
            ->where(function ($query) use ($now) {
                $query->where('end_time', 0)->whereOr('end_time', '>', $now);
            })
            ->find();
        if (empty($row)) {
            return null;
        }
        $item = self::decodeRow($row);
        if ($item === null || empty($item['main']) || empty($item['gift'])) {
            return null;
        }
        return $item;
    }

    /**
     * 查找活动原始行（含停用，后台找回用）
     */
    public static function findRaw($id)
    {
        $row = Db::table(mianyu_buy_gift_table('activity'))->where('id', intval($id))->find();
        if (empty($row)) {
            return null;
        }
        return self::decodeRow($row);
    }

    /**
     * 组装活动与商品配置
     */
    public static function decodeRow(array $row)
    {
        $products = Db::table(mianyu_buy_gift_table('activity_product'))
            ->where('activity_id', intval($row['id']))
            ->select()->toArray();
        $main = null;
        $gift = null;
        foreach ($products as $product) {
            $product['config_options'] = mianyu_buy_gift_json_decode($product['config_options'] ?? '');
            $product['price_snapshot'] = floatval($product['price_snapshot'] ?? 0);
            if (($product['role'] ?? '') === 'main') {
                $main = $product;
            } elseif (($product['role'] ?? '') === 'gift') {
                $gift = $product;
            }
        }
        if ($main === null || $gift === null) {
            return null;
        }
        $row['main'] = $main;
        $row['gift'] = $gift;
        $row['copies'] = max(1, intval($row['copies'] ?? 1));
        return $row;
    }

    /**
     * 当前协议信息
     */
    public static function agreement(array $activity)
    {
        $required = intval($activity['agreement_required'] ?? 0) === 1;
        $title = trim((string) ($activity['agreement_title'] ?? ''));
        if ($title === '') {
            $title = mianyu_buy_gift_lang('default_agreement_title');
        }
        $content = (string) ($activity['agreement_content'] ?? '');
        $hash = mianyu_buy_gift_agreement_hash($content);
        return [
            'required' => $required,
            'title'    => $title,
            'content'  => $content,
            'hash'     => $hash,
            'version'  => mianyu_buy_gift_agreement_version($content),
        ];
    }

    /**
     * 关系活动快照
     */
    public static function snapshot(array $activity)
    {
        $main = $activity['main'] ?? [];
        $gift = $activity['gift'] ?? [];
        return [
            'id'          => intval($activity['id']),
            'name'        => (string) ($activity['name'] ?? ''),
            'theme'       => (string) ($activity['theme_default'] ?? 'classic'),
            'copies'      => max(1, intval($activity['copies'] ?? 1)),
            'main'        => [
                'product_id'     => intval($main['product_id'] ?? 0),
                'product_name'   => (string) ($main['product_name'] ?? ''),
                'billing_cycle'  => (string) ($main['billing_cycle'] ?? ''),
                'cycle_name'     => (string) ($main['cycle_name'] ?? ''),
                'config_options' => is_array($main['config_options'] ?? null) ? $main['config_options'] : [],
                'config_summary' => (string) ($main['config_summary'] ?? ''),
                'price_snapshot' => floatval($main['price_snapshot'] ?? 0),
            ],
            'gift'        => [
                'product_id'     => intval($gift['product_id'] ?? 0),
                'product_name'   => (string) ($gift['product_name'] ?? ''),
                'billing_cycle'  => (string) ($gift['billing_cycle'] ?? ''),
                'cycle_name'     => (string) ($gift['cycle_name'] ?? ''),
                'config_options' => is_array($gift['config_options'] ?? null) ? $gift['config_options'] : [],
                'config_summary' => (string) ($gift['config_summary'] ?? ''),
                'price_snapshot' => floatval($gift['price_snapshot'] ?? 0),
            ],
            'agreement'   => [
                'title'   => (string) ($activity['agreement_title'] ?? ''),
                'version' => mianyu_buy_gift_agreement_version($activity['agreement_content'] ?? ''),
                'hash'    => mianyu_buy_gift_agreement_hash($activity['agreement_content'] ?? ''),
            ],
        ];
    }

    /**
     * 配置项摘要
     */
    public static function configSummary(array $configOptions)
    {
        $parts = [];
        $walk = function ($value, $key = '', $depth = 0) use (&$walk, &$parts) {
            if ($depth > 4 || count($parts) >= 40) {
                return;
            }
            if (is_array($value)) {
                foreach ($value as $k => $v) {
                    $nextKey = is_int($k) ? $key : (string) $k;
                    $walk($v, $nextKey, $depth + 1);
                }
                return;
            }
            if (is_bool($value)) {
                $value = $value ? '1' : '0';
            }
            if ($value === null || $value === '' || is_object($value)) {
                return;
            }
            $parts[] = ($key !== '' ? $key : 'value') . ':' . (string) $value;
        };
        $walk($configOptions);
        return implode(', ', $parts);
    }

    /**
     * 前台展示用活动结构
     */
    public static function formatClientItem(array $activity)
    {
        $main = $activity['main'];
        $gift = $activity['gift'];
        return [
            'id'            => intval($activity['id']),
            'name'          => (string) $activity['name'],
            'description'   => (string) ($activity['description'] ?? ''),
            'theme_default' => in_array($activity['theme_default'] ?? '', self::THEMES, true) ? $activity['theme_default'] : 'classic',
            'start_time'    => intval($activity['start_time'] ?? 0),
            'end_time'      => intval($activity['end_time'] ?? 0),
            'copies'        => max(1, intval($activity['copies'] ?? 1)),
            'main'          => [
                'product_id'     => intval($main['product_id']),
                'product_name'   => (string) $main['product_name'],
                'billing_cycle'  => (string) $main['billing_cycle'],
                'cycle_name'     => (string) $main['cycle_name'],
                'config_summary' => (string) $main['config_summary'],
                'price_snapshot' => floatval($main['price_snapshot']),
            ],
            'gift'          => [
                'product_id'     => intval($gift['product_id']),
                'product_name'   => (string) $gift['product_name'],
                'billing_cycle'  => (string) $gift['billing_cycle'],
                'cycle_name'     => (string) $gift['cycle_name'],
                'config_summary' => (string) $gift['config_summary'],
                'price_snapshot' => floatval($gift['price_snapshot']),
            ],
            'qualification' => [
                'require_certification' => intval($activity['require_certification'] ?? 0),
                'client_type'           => (string) ($activity['client_type'] ?? 'all'),
                'client_level_mode'     => (string) ($activity['client_level_mode'] ?? 'all'),
                'client_level_ids'      => (string) ($activity['client_level_ids'] ?? ''),
                'limit_per_client'      => intval($activity['limit_per_client'] ?? 0),
                'agreement_required'    => intval($activity['agreement_required'] ?? 0),
                'agreement_title'       => (string) ($activity['agreement_title'] ?? ''),
            ],
        ];
    }

    private static function formatAdminRow(array $item, array $products = [])
    {
        $main = $item['main'];
        $gift = $item['gift'];
        $item['main_product_name'] = $products[intval($main['product_id'])] ?? $main['product_name'];
        $item['gift_product_name'] = $products[intval($gift['product_id'])] ?? $gift['product_name'];
        $item['gift_copies'] = intval($item['copies']);
        $levelMode = $item['client_level_mode'] ?? 'all';
        $levelNames = [];
        $levelIds = self::splitIdList($item['client_level_ids'] ?? '');
        if (!empty($levelIds)) {
            try {
                $levelMap = Db::name('addon_idcsmart_client_level')->whereIn('id', $levelIds)->column('name', 'id');
                foreach ($levelIds as $lid) {
                    $levelNames[] = $levelMap[$lid] ?? ('#' . $lid);
                }
            } catch (\Throwable $e) {
                $levelNames = $levelIds;
            }
        }
        $item['qualification_summary'] = [
            'require_certification' => intval($item['require_certification'] ?? 0) === 1,
            'client_type'           => (string) ($item['client_type'] ?? 'all'),
            'client_level_mode'     => (string) $levelMode,
            'client_level_names'    => $levelNames,
            'limit_per_client'      => intval($item['limit_per_client'] ?? 0),
            'agreement_required'    => intval($item['agreement_required'] ?? 0) === 1,
        ];
        $item['config_error'] = false;
        foreach ([$main, $gift] as $conf) {
            if (intval($conf['product_id']) <= 0 || empty($conf['config_options'])) {
                $item['config_error'] = true;
            }
        }
        unset($item['main']['config_options'], $item['gift']['config_options']);
        return $item;
    }

    private static function productsMap(array $rows)
    {
        $ids = [];
        foreach ($rows as $row) {
            $ids[] = intval($row['id']);
        }
        if (empty($ids)) {
            return [];
        }
        $productRows = Db::table(mianyu_buy_gift_table('activity_product'))
            ->whereIn('activity_id', $ids)
            ->select()->toArray();
        $productIds = array_values(array_unique(array_map(function ($v) {
            return intval($v['product_id']);
        }, $productRows)));
        if (empty($productIds)) {
            return [];
        }
        try {
            return Db::name('product')->whereIn('id', $productIds)->column('name', 'id');
        } catch (\Throwable $e) {
            return [];
        }
    }

    private static function normalizeIdList($value)
    {
        return implode(',', self::splitIdList($value));
    }

    private static function splitIdList($value)
    {
        if (is_array($value)) {
            $parts = $value;
        } else {
            $parts = explode(',', (string) $value);
        }
        $ids = [];
        foreach ($parts as $part) {
            $id = intval(trim((string) $part));
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        return array_values(array_unique($ids));
    }

    private static function toTimestamp($value)
    {
        if (is_numeric($value)) {
            $num = intval($value);
            if ($num > 100000000000) {
                $num = intval($num / 1000);
            }
            return max(0, $num);
        }
        if (is_string($value) && $value !== '') {
            $ts = strtotime($value);
            return $ts !== false ? max(0, $ts) : 0;
        }
        return 0;
    }

    private static function normalizeProductInput($input, $role)
    {
        if (!is_array($input)) {
            return null;
        }
        $productId = intval($input['product_id'] ?? 0);
        if ($productId <= 0) {
            return null;
        }
        $configOptions = $input['config_options'] ?? [];
        if (is_string($configOptions)) {
            $configOptions = mianyu_buy_gift_json_decode($configOptions);
        }
        if (!is_array($configOptions) || empty($configOptions)) {
            return null;
        }
        return [
            'product_id'     => $productId,
            'product_name'   => (string) ($input['product_name'] ?? ''),
            'billing_cycle'  => (string) ($input['billing_cycle'] ?? ''),
            'cycle_name'     => (string) ($input['cycle_name'] ?? ''),
            'config_options' => $configOptions,
            'price_snapshot' => round(floatval($input['price_snapshot'] ?? 0), 2),
        ];
    }
}
