<?php

return [
    [
        'title'       => 'auth_plugin_mianyu_buy_gift',
        'url'         => 'index',
        'description' => '买一送一（买赠）',
        'parent'      => 'auth_plugin',
        'child'       => [
            [
                'title'       => 'auth_plugin_mianyu_buy_gift_activity_view',
                'url'         => 'activity',
                'description' => '查看买赠活动列表与详情',
                'auth_rule'   => [
                    'addon\mianyu_buy_gift\controller\AdminActivityController::list',
                    'addon\mianyu_buy_gift\controller\AdminActivityController::detail',
                    'addon\mianyu_buy_gift\controller\AdminActivityController::meta',
                    'addon\mianyu_buy_gift\controller\AdminActivityController::iframeToken',
                ],
            ],
            [
                'title'       => 'auth_plugin_mianyu_buy_gift_activity_manage',
                'url'         => '',
                'description' => '新建、编辑、启停、复制、删除与排序买赠活动',
                'auth_rule'   => [
                    'addon\mianyu_buy_gift\controller\AdminActivityController::create',
                    'addon\mianyu_buy_gift\controller\AdminActivityController::update',
                    'addon\mianyu_buy_gift\controller\AdminActivityController::setStatus',
                    'addon\mianyu_buy_gift\controller\AdminActivityController::copy',
                    'addon\mianyu_buy_gift\controller\AdminActivityController::delete',
                    'addon\mianyu_buy_gift\controller\AdminActivityController::sort',
                ],
            ],
            [
                'title'       => 'auth_plugin_mianyu_buy_gift_record_view',
                'url'         => 'record',
                'description' => '查看买赠赠送记录与客户卡片',
                'auth_rule'   => [
                    'addon\mianyu_buy_gift\controller\AdminRecordController::list',
                    'addon\mianyu_buy_gift\controller\AdminRecordController::clientCard',
                ],
            ],
            [
                'title'       => 'auth_plugin_mianyu_buy_gift_record_manage',
                'url'         => '',
                'description' => '重试、核验、停止续送与来源找回',
                'auth_rule'   => [
                    'addon\mianyu_buy_gift\controller\AdminRecordController::retry',
                    'addon\mianyu_buy_gift\controller\AdminRecordController::verify',
                    'addon\mianyu_buy_gift\controller\AdminRecordController::stop',
                    'addon\mianyu_buy_gift\controller\AdminRecordController::recoverPreview',
                    'addon\mianyu_buy_gift\controller\AdminRecordController::recover',
                ],
            ],
            [
                'title'       => 'auth_plugin_mianyu_buy_gift_setting_view',
                'url'         => 'settings',
                'description' => '查看买赠插件设置',
                'auth_rule'   => [
                    'addon\mianyu_buy_gift\controller\AdminSettingController::index',
                ],
            ],
            [
                'title'       => 'auth_plugin_mianyu_buy_gift_setting_manage',
                'url'         => '',
                'description' => '保存买赠插件设置并执行对账',
                'auth_rule'   => [
                    'addon\mianyu_buy_gift\controller\AdminSettingController::save',
                    'addon\mianyu_buy_gift\controller\AdminSettingController::reconcile',
                ],
            ],
        ],
    ],
];
