<?php

if (!function_exists('mianyu_buy_gift_db_prefix')) {
    function mianyu_buy_gift_db_prefix()
    {
        $connection = (string) (config('database.default') ?: 'mysql');
        $prefix = config('database.connections.' . $connection . '.prefix');
        if ($prefix === null || $prefix === '') {
            $prefix = config('database.connections.mysql.prefix');
        }
        if ($prefix === null || $prefix === '') {
            $prefix = config('database.prefix');
        }
        return (string) ($prefix ?: '');
    }
}

if (!function_exists('mianyu_buy_gift_table')) {
    function mianyu_buy_gift_table($name)
    {
        return mianyu_buy_gift_db_prefix() . 'addon_mianyu_buy_gift_' . $name;
    }
}

if (!defined('MIANYU_BUY_GIFT_NAME')) {
    define('MIANYU_BUY_GIFT_NAME', 'MianyuBuyGift');
}

if (!defined('MIANYU_BUY_GIFT_ITEM_TYPE')) {
    define('MIANYU_BUY_GIFT_ITEM_TYPE', 'addon_mianyu_buy_gift');
}

if (!defined('MIANYU_BUY_GIFT_REL_PENDING')) {
    define('MIANYU_BUY_GIFT_REL_PENDING', 'pending');
    define('MIANYU_BUY_GIFT_REL_FULFILLING', 'fulfilling');
    define('MIANYU_BUY_GIFT_REL_STOPPED', 'stopped');
    define('MIANYU_BUY_GIFT_REL_CANCELLED', 'cancelled');
}

if (!defined('MIANYU_BUY_GIFT_DLV_WAITING')) {
    define('MIANYU_BUY_GIFT_DLV_WAITING', 'waiting');
    define('MIANYU_BUY_GIFT_DLV_PROCESSING', 'processing');
    define('MIANYU_BUY_GIFT_DLV_SUCCESS', 'success');
    define('MIANYU_BUY_GIFT_DLV_FAILED', 'failed');
    define('MIANYU_BUY_GIFT_DLV_PENDING_VERIFY', 'pending_verify');
    define('MIANYU_BUY_GIFT_DLV_CANCELLED', 'cancelled');
}

if (!function_exists('mianyu_buy_gift_default_settings')) {
    function mianyu_buy_gift_default_settings()
    {
        static $defaults = null;
        if ($defaults !== null) {
            return $defaults;
        }
        $defaults = [];
        $configFile = __DIR__ . '/config.php';
        if (is_file($configFile)) {
            $config = include $configFile;
            if (is_array($config)) {
                foreach ($config as $field => $item) {
                    if (is_array($item)) {
                        $defaults[$field] = $item['value'] ?? '';
                    }
                }
            }
        }
        return $defaults;
    }
}

if (!function_exists('mianyu_buy_gift_settings')) {
    function mianyu_buy_gift_settings($key = null)
    {
        $settings = mianyu_buy_gift_default_settings();
        try {
            $raw = \think\facade\Db::name('plugin')
                ->where('name', MIANYU_BUY_GIFT_NAME)
                ->value('config');
            if (!empty($raw) && $raw !== 'null') {
                $saved = json_decode($raw, true);
                if (is_array($saved)) {
                    foreach ($saved as $field => $value) {
                        if (is_scalar($value)) {
                            $settings[$field] = $value;
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            // 安装前或数据库异常时仅使用文件默认值
        }
        if ($key === null) {
            return $settings;
        }
        return $settings[$key] ?? '';
    }
}

if (!function_exists('mianyu_buy_gift_asset_ver')) {
    function mianyu_buy_gift_asset_ver($file = '')
    {
        $ver = '1.0.0';
        $file = ltrim((string) $file, '/');
        if ($file !== '') {
            $full = __DIR__ . '/' . $file;
            if (is_file($full)) {
                $ver .= '.' . filemtime($full);
            }
        }
        return $ver;
    }
}

if (!function_exists('mianyu_buy_gift_lang')) {
    function mianyu_buy_gift_lang($key, $replace = [])
    {
        if (function_exists('lang_plugins')) {
            return lang_plugins($key, $replace);
        }
        return $key;
    }
}

if (!function_exists('mianyu_buy_gift_log')) {
    function mianyu_buy_gift_log($message, $level = 'info')
    {
        try {
            \think\facade\Log::record('[mianyu_buy_gift] ' . $message, $level);
        } catch (\Throwable $e) {
            // 日志失败不影响主流程
        }
    }
}

if (!function_exists('mianyu_buy_gift_agreement_hash')) {
    function mianyu_buy_gift_agreement_hash($content)
    {
        return hash('sha256', (string) $content);
    }
}

if (!function_exists('mianyu_buy_gift_agreement_version')) {
    function mianyu_buy_gift_agreement_version($content)
    {
        return 'v' . substr(hash('sha256', (string) $content), 0, 8);
    }
}

if (!function_exists('mianyu_buy_gift_json_decode')) {
    function mianyu_buy_gift_json_decode($raw)
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }
}

if (!function_exists('mianyu_buy_gift_order_marker_item')) {
    function mianyu_buy_gift_order_marker_item($orderId)
    {
        $orderId = intval($orderId);
        if ($orderId <= 0) {
            return null;
        }
        try {
            $row = \think\facade\Db::name('order_item')
                ->where('order_id', $orderId)
                ->where('type', MIANYU_BUY_GIFT_ITEM_TYPE)
                ->find();
            return is_array($row) ? $row : null;
        } catch (\Throwable $e) {
            return null;
        }
    }
}

if (!function_exists('mianyu_buy_gift_order_has_marker')) {
    function mianyu_buy_gift_order_has_marker($orderId)
    {
        return mianyu_buy_gift_order_marker_item($orderId) !== null;
    }
}

if (!function_exists('mianyu_buy_gift_delivery_marker_item')) {
    function mianyu_buy_gift_delivery_marker_item($deliveryId)
    {
        $deliveryId = intval($deliveryId);
        if ($deliveryId <= 0) {
            return null;
        }
        try {
            $row = \think\facade\Db::name('order_item')
                ->where('type', MIANYU_BUY_GIFT_ITEM_TYPE)
                ->where('rel_id', $deliveryId)
                ->find();
            return is_array($row) ? $row : null;
        } catch (\Throwable $e) {
            return null;
        }
    }
}

if (!function_exists('mianyu_buy_gift_sign_secret')) {
    function mianyu_buy_gift_sign_secret()
    {
        $secret = (string) config('idcsmart.jwt_key_client');
        if (defined('AUTHCODE')) {
            $secret .= AUTHCODE;
        }
        return $secret !== '' ? $secret : 'mianyu_buy_gift';
    }
}

if (!function_exists('mianyu_buy_gift_sign')) {
    function mianyu_buy_gift_sign($parts)
    {
        return hash_hmac('sha256', implode('|', array_map('strval', $parts)), mianyu_buy_gift_sign_secret());
    }
}
