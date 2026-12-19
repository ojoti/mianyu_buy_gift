<?php

return [
    [
        'name'  => 'nav_plugin_addon_mianyu_buy_gift',
        'url'   => 'activity',
        'icon'  => 't-icon-gift',
        'child' => [
            ['name' => 'nav_plugin_addon_mianyu_buy_gift_activity', 'url' => 'activity', 'icon' => 't-icon-app'],
            ['name' => 'nav_plugin_addon_mianyu_buy_gift_record', 'url' => 'record', 'icon' => 't-icon-view-list'],
            ['name' => 'nav_plugin_addon_mianyu_buy_gift_settings', 'url' => 'settings', 'icon' => 't-icon-setting'],
        ],
    ],
];
