<?php

namespace addon\mianyu_buy_gift\controller;

use addon\mianyu_buy_gift\logic\ActivityLogic;
use think\facade\Db;

require_once dirname(__DIR__) . '/common.php';

/**
 * @title 买赠活动管理
 * @desc 活动列表、详情、新建、编辑、启停、复制、删除、排序与商品配置获取令牌
 * @use addon\mianyu_buy_gift\controller\AdminActivityController
 */
class AdminActivityController extends AdminBaseController
{
    /**
     * @title 活动列表
     * @desc 支持关键词、状态与分页
     * @author 免域云
     * @version v1.0.0
     * @url /admin/v1/mianyu_buy_gift/activity
     * @method GET
     * @namespace admin/v1
     * @param string keywords - 活动名称关键词 validate:optional
     * @param int status - 状态 validate:optional
     * @param int page - 页码 validate:optional
     * @param int limit - 每页数量 validate:optional
     * @return array list - 活动列表
     * @return int count - 总数
     */
    public function list()
    {
        try {
            return $this->ok(ActivityLogic::listForAdmin($this->params()));
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    /**
     * @title 活动详情
     * @desc 返回活动及购买商品/赠品商品完整配置
     * @author 免域云
     * @version v1.0.0
     * @url /admin/v1/mianyu_buy_gift/activity/:id
     * @method GET
     * @namespace admin/v1
     * @param int id - 活动ID validate:required
     * @return array activity - 活动详情
     */
    public function detail()
    {
        try {
            $param = $this->params();
            $id = intval($param['id'] ?? 0);
            if ($id <= 0) {
                return $this->fail(mianyu_buy_gift_lang('id_error'));
            }
            $detail = ActivityLogic::detailForAdmin($id);
            if ($detail === null) {
                return $this->fail(mianyu_buy_gift_lang('activity_not_exist'));
            }
            return $this->ok($detail);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    /**
     * @title 新建活动
     * @desc 保存活动基础信息、购买商品与赠品商品固定配置、准入条件与协议
     * @author 免域云
     * @version v1.0.0
     * @url /admin/v1/mianyu_buy_gift/activity
     * @method POST
     * @namespace admin/v1
     * @return array id - 活动ID
     */
    public function create()
    {
        try {
            return $this->respond(ActivityLogic::save($this->params(), 0));
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    /**
     * @title 编辑活动
     * @desc 更新活动配置；历史关系使用快照继续履约
     * @author 免域云
     * @version v1.0.0
     * @url /admin/v1/mianyu_buy_gift/activity/:id
     * @method PUT
     * @namespace admin/v1
     * @param int id - 活动ID validate:required
     * @return array id - 活动ID
     */
    public function update()
    {
        try {
            $param = $this->params();
            $id = intval($param['id'] ?? 0);
            if ($id <= 0) {
                return $this->fail(mianyu_buy_gift_lang('id_error'));
            }
            return $this->respond(ActivityLogic::save($param, $id));
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    /**
     * @title 启用/停用活动
     * @desc 停用后前台不再展示且不可新下单，已支付关系续送承诺继续履约
     * @author 免域云
     * @version v1.0.0
     * @url /admin/v1/mianyu_buy_gift/activity/:id/status
     * @method POST
     * @namespace admin/v1
     * @param int id - 活动ID validate:required
     * @param int status - 状态 0/1 validate:required
     * @return array id - 活动ID
     * @return int status - 当前状态
     */
    public function setStatus()
    {
        try {
            $param = $this->params();
            $id = intval($param['id'] ?? 0);
            if ($id <= 0) {
                return $this->fail(mianyu_buy_gift_lang('id_error'));
            }
            $status = $param['status'] ?? null;
            if (!in_array((string) $status, ['0', '1'], true)) {
                return $this->fail(mianyu_buy_gift_lang('status_invalid'));
            }
            return $this->respond(ActivityLogic::setStatus($id, intval($status)));
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    /**
     * @title 复制活动
     * @desc 复制活动及其商品配置，副本默认停用
     * @author 免域云
     * @version v1.0.0
     * @url /admin/v1/mianyu_buy_gift/activity/:id/copy
     * @method POST
     * @namespace admin/v1
     * @param int id - 活动ID validate:required
     * @return array id - 新活动ID
     */
    public function copy()
    {
        try {
            $param = $this->params();
            $id = intval($param['id'] ?? 0);
            if ($id <= 0) {
                return $this->fail(mianyu_buy_gift_lang('id_error'));
            }
            return $this->respond(ActivityLogic::copy($id));
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    /**
     * @title 删除活动
     * @desc 已有购买记录的活动不可删除
     * @author 免域云
     * @version v1.0.0
     * @url /admin/v1/mianyu_buy_gift/activity/:id
     * @method DELETE
     * @namespace admin/v1
     * @param int id - 活动ID validate:required
     */
    public function delete()
    {
        try {
            $param = $this->params();
            $id = intval($param['id'] ?? 0);
            if ($id <= 0) {
                return $this->fail(mianyu_buy_gift_lang('id_error'));
            }
            return $this->respond(ActivityLogic::delete($id));
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    /**
     * @title 活动排序
     * @desc 按传入 ID 顺序写入排序值
     * @author 免域云
     * @version v1.0.0
     * @url /admin/v1/mianyu_buy_gift/activity/sort
     * @method POST
     * @namespace admin/v1
     * @param array ids - 活动ID顺序数组 validate:required
     */
    public function sort()
    {
        try {
            $param = $this->params();
            $ids = $param['ids'] ?? [];
            if (!is_array($ids) || empty($ids)) {
                return $this->fail(mianyu_buy_gift_lang('sort_ids_required'));
            }
            return $this->respond(ActivityLogic::sort($ids));
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    /**
     * @title 页面元数据
     * @desc 返回主题选项、会员等级列表与商品下拉列表
     * @author 免域云
     * @version v1.0.0
     * @url /admin/v1/mianyu_buy_gift/activity/meta
     * @method GET
     * @namespace admin/v1
     * @return array themes - 主题选项
     * @return array levels - 会员等级
     * @return array products - 商品列表
     */
    public function meta()
    {
        try {
            $levels = [];
            try {
                $levels = Db::name('addon_idcsmart_client_level')
                    ->field('id,name')
                    ->order('id asc')
                    ->select()->toArray();
            } catch (\Throwable $e) {
                $levels = [];
            }
            $products = [];
            try {
                $products = Db::name('product')
                    ->field('id,name')
                    ->order('id desc')
                    ->limit(200)
                    ->select()->toArray();
            } catch (\Throwable $e) {
                $products = [];
            }
            return $this->ok([
                'themes' => [
                    ['value' => 'classic', 'label' => mianyu_buy_gift_lang('theme_classic')],
                    ['value' => 'showcase', 'label' => mianyu_buy_gift_lang('theme_showcase')],
                ],
                'levels'   => $levels,
                'products' => $products,
            ]);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    /**
     * @title 商品配置获取令牌
     * @desc 为后台内嵌原生商品配置页 goods_iframe 签发临时客户身份令牌
     * @author 免域云
     * @version v1.0.0
     * @url /admin/v1/mianyu_buy_gift/activity/iframe_token
     * @method POST
     * @namespace admin/v1
     * @param int client_id - 指定客户ID validate:optional
     * @return string jwt - 临时令牌
     * @return int client_id - 实际使用的客户ID
     * @return string website_url - 前台站点地址
     */
    public function iframeToken()
    {
        try {
            $param = $this->params();
            $clientId = intval($param['client_id'] ?? 0);
            $client = null;
            if ($clientId > 0) {
                $client = Db::name('client')->field('id,username')->where('id', $clientId)->find();
            }
            if (empty($client)) {
                $client = Db::name('client')->field('id,username')->where('status', 1)->order('id asc')->find();
            }
            if (empty($client)) {
                $client = Db::name('client')->field('id,username')->order('id asc')->find();
            }
            if (empty($client)) {
                return $this->fail(mianyu_buy_gift_lang('iframe_token_failed'));
            }
            $jwt = create_jwt([
                'id'                => intval($client['id']),
                'name'              => (string) ($client['username'] ?? ''),
                'remember_password' => 0,
            ], 1800);
            $websiteUrl = rtrim((string) configuration('website_url'), '/');
            if ($websiteUrl === '') {
                $websiteUrl = rtrim((string) request()->domain(), '/');
            }
            return $this->ok([
                'jwt'         => $jwt,
                'client_id'   => intval($client['id']),
                'website_url' => $websiteUrl,
            ]);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }
}
