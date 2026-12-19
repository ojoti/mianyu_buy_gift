<?php

return [
    'enable_new_order' => [
        'title'   => '买赠活动新单开关',
        'type'    => 'radio',
        'value'   => '1',
        'options' => ['1' => '开启', '0' => '关闭'],
        'tip'     => '关闭后前台不再接受新的买赠活动下单；已支付关系的续费续送承诺继续履约',
    ],
    'default_theme' => [
        'title'   => '默认活动主题',
        'type'    => 'radio',
        'value'   => 'classic',
        'options' => ['classic' => '经典横排', 'showcase' => '套餐橱窗'],
        'tip'     => '活动未单独指定主题时前台使用的展示主题',
    ],
    'max_retry' => [
        'title'   => '失败交付重试上限',
        'type'    => 'text',
        'value'   => '3',
        'tip'     => '赠品交付失败后自动重试的最大次数（1-10），超出后需在赠送记录中手动重试',
    ],
    'reconcile_days' => [
        'title'   => '续费补扫天数',
        'type'    => 'text',
        'value'   => '7',
        'tip'     => '每日对账补建续送交付时向前扫描已支付续费订单的天数（1-90）',
    ],
    'auto_reconcile' => [
        'title'   => '每日自动对账',
        'type'    => 'radio',
        'value'   => '1',
        'options' => ['1' => '开启', '0' => '关闭'],
        'tip'     => '每日定时任务自动核验未知结果、补建缺失交付并重试失败交付',
    ],
];
