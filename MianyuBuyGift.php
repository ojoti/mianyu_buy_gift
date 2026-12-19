<?php

namespace addon\mianyu_buy_gift;

use app\common\lib\Plugin;
use think\facade\Db;

require_once __DIR__ . '/common.php';

/**
 * 买一送一（买赠）插件
 */
class MianyuBuyGift extends Plugin
{
    public $noNav = true;

    public $info = [
        'name'        => 'MianyuBuyGift',
        'title'       => '买一送一（买赠）',
        'description' => '固定配置购买商品与赠品商品，主商品支付后自动以零元原生订单发放赠品；支持实名/新老用户/会员等级/限购/服务协议准入，主商品每次续费自动续送赠品一个周期，含安全防护、异常对账与来源找回',
        'author'      => '免域云',
        'version'     => '1.0.0',
    ];

    /**
     * @title 插件安装
     * @desc 创建插件自有数据表，重复执行安全
     * @author 免域云
     * @version v1.0.0
     * @return bool
     */
    public function install()
    {
        return $this->ensureTables();
    }

    /**
     * @title 插件卸载
     * @desc 存在未完成交付或生效中的续送关系时禁止卸载；卸载不删除既有业务表，避免误删历史数据
     * @author 免域云
     * @version v1.0.0
     * @return bool
     */
    public function uninstall()
    {
        try {
            $unfinished = Db::table(mianyu_buy_gift_table('delivery'))
                ->whereNotIn('status', [MIANYU_BUY_GIFT_DLV_SUCCESS, MIANYU_BUY_GIFT_DLV_CANCELLED])
                ->count();
            $activeRelations = Db::table(mianyu_buy_gift_table('relation'))
                ->whereIn('status', [MIANYU_BUY_GIFT_REL_PENDING, MIANYU_BUY_GIFT_REL_FULFILLING])
                ->count();
            if ($unfinished > 0 || $activeRelations > 0) {
                throw new \Exception(mianyu_buy_gift_lang('uninstall_blocked'));
            }
        } catch (\Exception $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new \Exception(mianyu_buy_gift_lang('uninstall_blocked'));
        }
        return true;
    }

    /**
     * @title 插件升级
     * @desc 幂等补齐数据表，不删除既有数据
     * @author 免域云
     * @version v1.0.0
     * @return bool
     */
    public function upgrade()
    {
        return $this->ensureTables();
    }

    /**
     * @title 订单创建后钩子
     * @desc 识别带签名标记的买赠主单/赠品单/续送单：主单建立待支付关系，赠品单与续送单写入负向优惠明细冲抵为 0 元
     * @author 免域云
     * @version v1.0.0
     * @param array $param - 钩子参数 id/customfield
     * @return void
     */
    public function afterOrderCreate($param = [])
    {
        try {
            if (!is_array($param)) {
                return;
            }
            $orderId = intval($param['id'] ?? 0);
            $marker = $param['customfield']['mianyu_buy_gift'] ?? null;
            if ($orderId <= 0 || !is_array($marker)) {
                return;
            }
            \addon\mianyu_buy_gift\logic\OrderLogic::afterOrderCreate($orderId, $marker);
        } catch (\Throwable $e) {
            mianyu_buy_gift_log('afterOrderCreate error: ' . $e->getMessage(), 'error');
        }
    }

    /**
     * @title 订单支付后钩子
     * @desc 买赠主单支付后锁定资格并创建首次赠品交付任务；主商品续费单支付后创建续送交付任务
     * @author 免域云
     * @version v1.0.0
     * @param array $param - 钩子参数 id
     * @return void
     */
    public function orderPaid($param = [])
    {
        try {
            if (!is_array($param)) {
                return;
            }
            $orderId = intval($param['id'] ?? 0);
            if ($orderId <= 0) {
                return;
            }
            \addon\mianyu_buy_gift\logic\DeliveryLogic::onOrderPaid($orderId);
            \addon\mianyu_buy_gift\logic\RenewLogic::onOrderPaid($orderId);
        } catch (\Throwable $e) {
            mianyu_buy_gift_log('orderPaid error: ' . $e->getMessage(), 'error');
        }
    }

    /**
     * @title 订单支付前钩子
     * @desc 阻止支付买赠赠品单、已失效主单及其合并订单
     * @author 免域云
     * @version v1.0.0
     * @param array $param - 钩子参数 order_id/gateway/order
     * @return array|null
     */
    public function beforeOrderPay($param = [])
    {
        try {
            if (!is_array($param)) {
                return null;
            }
            return \addon\mianyu_buy_gift\logic\GuardLogic::beforePayCheck($param);
        } catch (\Throwable $e) {
            mianyu_buy_gift_log('beforeOrderPay error: ' . $e->getMessage(), 'error');
            return null;
        }
    }

    /**
     * @title 订单取消后钩子
     * @desc 待支付的买赠主单被取消后同步终止关系
     * @author 免域云
     * @version v1.0.0
     * @param array $param - 钩子参数 id
     * @return void
     */
    public function afterOrderCancel($param = [])
    {
        try {
            if (!is_array($param)) {
                return;
            }
            \addon\mianyu_buy_gift\logic\GuardLogic::onOrderCancel(intval($param['id'] ?? 0));
        } catch (\Throwable $e) {
            mianyu_buy_gift_log('afterOrderCancel error: ' . $e->getMessage(), 'error');
        }
    }

    /**
     * @title 订单删除后钩子
     * @desc 买赠主单被删除后终止对应关系与未开始交付
     * @author 免域云
     * @version v1.0.0
     * @param array $param - 钩子参数 id/order
     * @return void
     */
    public function afterOrderDelete($param = [])
    {
        try {
            if (!is_array($param)) {
                return;
            }
            \addon\mianyu_buy_gift\logic\GuardLogic::onOrderDelete(intval($param['id'] ?? 0));
        } catch (\Throwable $e) {
            mianyu_buy_gift_log('afterOrderDelete error: ' . $e->getMessage(), 'error');
        }
    }

    /**
     * @title 订单退款后钩子
     * @desc 主单退款停止续送承诺；续费单退款取消未开始的续送交付
     * @author 免域云
     * @version v1.0.0
     * @param array $param - 钩子参数 id
     * @return void
     */
    public function afterOrderRefund($param = [])
    {
        try {
            if (!is_array($param)) {
                return;
            }
            $orderId = intval($param['id'] ?? 0);
            if ($orderId <= 0) {
                return;
            }
            \addon\mianyu_buy_gift\logic\GuardLogic::onMainOrderRefund($orderId);
            \addon\mianyu_buy_gift\logic\GuardLogic::onRenewOrderRefund($orderId);
        } catch (\Throwable $e) {
            mianyu_buy_gift_log('afterOrderRefund error: ' . $e->getMessage(), 'error');
        }
    }

    /**
     * @title 主机终止成功后钩子
     * @desc 主商品主机终止后停止续送关系；已发出的赠品不自动删除
     * @author 免域云
     * @version v1.0.0
     * @param array $param - 钩子参数 id
     * @return void
     */
    public function afterHostTerminateSuccess($param = [])
    {
        try {
            if (!is_array($param)) {
                return;
            }
            \addon\mianyu_buy_gift\logic\GuardLogic::onHostTerminate(intval($param['id'] ?? 0));
        } catch (\Throwable $e) {
            mianyu_buy_gift_log('afterHostTerminateSuccess error: ' . $e->getMessage(), 'error');
        }
    }

    /**
     * @title 主机删除钩子
     * @desc 主商品主机被删除后停止续送关系
     * @author 免域云
     * @version v1.0.0
     * @param array $param - 钩子参数 id
     * @return void
     */
    public function afterHostDelete($param = [])
    {
        try {
            if (!is_array($param)) {
                return;
            }
            \addon\mianyu_buy_gift\logic\GuardLogic::onHostDelete(intval($param['id'] ?? 0));
        } catch (\Throwable $e) {
            mianyu_buy_gift_log('afterHostDelete error: ' . $e->getMessage(), 'error');
        }
    }

    /**
     * @title 主机软删除钩子
     * @desc 主商品主机被软删除后停止续送关系
     * @author 免域云
     * @version v1.0.0
     * @param array $param - 钩子参数 id
     * @return void
     */
    public function afterHostSoftDelete($param = [])
    {
        try {
            if (!is_array($param)) {
                return;
            }
            \addon\mianyu_buy_gift\logic\GuardLogic::onHostDelete(intval($param['id'] ?? 0));
        } catch (\Throwable $e) {
            mianyu_buy_gift_log('afterHostSoftDelete error: ' . $e->getMessage(), 'error');
        }
    }

    /**
     * @title 主机过户钩子
     * @desc 主商品主机所有权变更后停止续送关系
     * @author 免域云
     * @version v1.0.0
     * @param array $param - 钩子参数 host_id/old_client_id/new_client_id
     * @return void
     */
    public function afterHostTransfer($param = [])
    {
        try {
            if (!is_array($param)) {
                return;
            }
            \addon\mianyu_buy_gift\logic\GuardLogic::onHostTransfer(intval($param['host_id'] ?? 0));
        } catch (\Throwable $e) {
            mianyu_buy_gift_log('afterHostTransfer error: ' . $e->getMessage(), 'error');
        }
    }

    /**
     * @title 任务队列钩子
     * @desc 执行买赠交付任务；重试由插件自身按 attempts/max_retry 管理，任务恒返回 Finish 避免原生队列死循环
     * @author 免域云
     * @version v1.0.0
     * @param array $param - 任务行数据
     * @return string|null
     */
    public function taskRun($param = [])
    {
        try {
            if (!is_array($param) || ($param['type'] ?? '') !== 'addon_mianyu_buy_gift_deliver') {
                return null;
            }
            $res = \addon\mianyu_buy_gift\logic\DeliveryLogic::run(intval($param['rel_id'] ?? 0));
            return $res['result'] ?? 'Finish';
        } catch (\Throwable $e) {
            mianyu_buy_gift_log('taskRun error: ' . $e->getMessage(), 'error');
            return 'Finish';
        }
    }

    /**
     * @title 每日定时任务钩子
     * @desc 开启自动对账时执行补发、核验、重排与来源找回扫描
     * @author 免域云
     * @version v1.0.0
     * @param array $param - 钩子参数
     * @return void
     */
    public function dailyCron($param = [])
    {
        try {
            if (intval(mianyu_buy_gift_settings('auto_reconcile')) !== 1) {
                return;
            }
            \addon\mianyu_buy_gift\logic\ReconcileLogic::run();
        } catch (\Throwable $e) {
            mianyu_buy_gift_log('dailyCron error: ' . $e->getMessage(), 'error');
        }
    }

    private function ensureTables()
    {
        $statements = require __DIR__ . '/install.sql.php';
        foreach ($statements as $statement) {
            Db::execute($statement);
        }
        return true;
    }
}
