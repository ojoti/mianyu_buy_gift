<?php

namespace addon\mianyu_buy_gift\controller;

use addon\mianyu_buy_gift\logic\ReconcileLogic;
use think\facade\Db;

require_once dirname(__DIR__) . '/common.php';

/**
 * @title 买赠插件设置
 * @desc 设置读取与保存、手动执行对账
 * @use addon\mianyu_buy_gift\controller\AdminSettingController
 */
class AdminSettingController extends AdminBaseController
{
    /**
     * @title 获取设置
     * @desc 返回当前设置值与字段定义
     * @author 免域云
     * @version v1.0.0
     * @url /admin/v1/mianyu_buy_gift/setting
     * @method GET
     * @namespace admin/v1
     * @return array settings - 当前设置值
     * @return array fields - 字段定义
     */
    public function index()
    {
        try {
            $settings = mianyu_buy_gift_settings();
            $fields = [];
            $configFile = dirname(__DIR__) . '/config.php';
            if (is_file($configFile)) {
                $config = include $configFile;
                if (is_array($config)) {
                    foreach ($config as $key => $item) {
                        if (!is_array($item)) {
                            continue;
                        }
                        $options = [];
                        if (is_array($item['options'] ?? null)) {
                            foreach ($item['options'] as $optValue => $optLabel) {
                                $options[] = [
                                    'value' => (string) $optValue,
                                    'label' => (string) $optLabel,
                                ];
                            }
                        }
                        $fields[] = [
                            'name'    => $key,
                            'title'   => (string) ($item['title'] ?? $key),
                            'type'    => (string) ($item['type'] ?? 'text'),
                            'value'   => (string) ($settings[$key] ?? ($item['value'] ?? '')),
                            'options' => $options,
                            'tip'     => (string) ($item['tip'] ?? ''),
                        ];
                    }
                }
            }
            return $this->ok([
                'settings' => $settings,
                'fields'   => $fields,
            ]);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    /**
     * @title 保存设置
     * @desc 校验各设置项取值后写入插件配置
     * @author 免域云
     * @version v1.0.0
     * @url /admin/v1/mianyu_buy_gift/setting
     * @method POST
     * @namespace admin/v1
     * @param int enable_new_order - 买赠活动新单开关 0/1 validate:optional
     * @param string default_theme - 默认活动主题 classic/showcase validate:optional
     * @param int max_retry - 失败交付重试上限 1-10 validate:optional
     * @param int reconcile_days - 续费补扫天数 1-90 validate:optional
     * @param int auto_reconcile - 每日自动对账 0/1 validate:optional
     * @return array settings - 保存后的设置值
     */
    public function save()
    {
        try {
            $param = $this->params();
            $current = mianyu_buy_gift_settings();

            $merged = [
                'enable_new_order' => (string) ($current['enable_new_order'] ?? '1'),
                'default_theme'    => (string) ($current['default_theme'] ?? 'classic'),
                'max_retry'        => (string) ($current['max_retry'] ?? '3'),
                'reconcile_days'   => (string) ($current['reconcile_days'] ?? '7'),
                'auto_reconcile'   => (string) ($current['auto_reconcile'] ?? '1'),
            ];

            if (array_key_exists('enable_new_order', $param)) {
                $v = (string) $param['enable_new_order'];
                if (!in_array($v, ['0', '1'], true)) {
                    return $this->fail(mianyu_buy_gift_lang('setting_invalid', ['{field}' => 'enable_new_order']));
                }
                $merged['enable_new_order'] = $v;
            }
            if (array_key_exists('default_theme', $param)) {
                $v = (string) $param['default_theme'];
                if (!in_array($v, ['classic', 'showcase'], true)) {
                    return $this->fail(mianyu_buy_gift_lang('setting_invalid', ['{field}' => 'default_theme']));
                }
                $merged['default_theme'] = $v;
            }
            if (array_key_exists('max_retry', $param)) {
                $v = intval($param['max_retry']);
                if ($v < 1 || $v > 10) {
                    return $this->fail(mianyu_buy_gift_lang('setting_invalid', ['{field}' => 'max_retry']));
                }
                $merged['max_retry'] = (string) $v;
            }
            if (array_key_exists('reconcile_days', $param)) {
                $v = intval($param['reconcile_days']);
                if ($v < 1 || $v > 90) {
                    return $this->fail(mianyu_buy_gift_lang('setting_invalid', ['{field}' => 'reconcile_days']));
                }
                $merged['reconcile_days'] = (string) $v;
            }
            if (array_key_exists('auto_reconcile', $param)) {
                $v = (string) $param['auto_reconcile'];
                if (!in_array($v, ['0', '1'], true)) {
                    return $this->fail(mianyu_buy_gift_lang('setting_invalid', ['{field}' => 'auto_reconcile']));
                }
                $merged['auto_reconcile'] = $v;
            }

            $plugin = Db::name('plugin')->where('name', MIANYU_BUY_GIFT_NAME)->find();
            if (empty($plugin)) {
                return $this->fail(mianyu_buy_gift_lang('param_error'));
            }
            Db::name('plugin')->where('name', MIANYU_BUY_GIFT_NAME)->update([
                'config' => json_encode($merged, JSON_UNESCAPED_UNICODE),
            ]);
            return $this->ok(['settings' => $merged], mianyu_buy_gift_lang('setting_save_success'));
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    /**
     * @title 立即执行对账
     * @desc 核验未知结果交付、补建缺失交付、重试失败交付并扫描可找回订单
     * @author 免域云
     * @version v1.0.0
     * @url /admin/v1/mianyu_buy_gift/setting/reconcile
     * @method POST
     * @namespace admin/v1
     * @return array verified - 核验成功数
     * @return array requeued - 重新入队数
     * @return array first_deliveries - 补建首次交付数
     * @return array renew_deliveries - 补建续送交付数
     * @return array waiting_requeued - 等待中重排数
     * @return array failed_retried - 失败重试数
     * @return array recovered_candidates - 可找回订单候选数
     */
    public function reconcile()
    {
        try {
            $result = ReconcileLogic::run();
            return $this->ok($result, mianyu_buy_gift_lang('reconcile_done'));
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }
}
