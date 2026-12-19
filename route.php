<?php

use think\facade\Route;

require_once __DIR__ . '/common.php';

// 后台只读接口
Route::group(DIR_ADMIN . '/v1/mianyu_buy_gift', function () {
    Route::get('activity', "\\addon\\mianyu_buy_gift\\controller\\AdminActivityController@list")
        ->append(['_plugin' => 'mianyu_buy_gift', '_controller' => 'admin_activity', '_action' => 'list']);
    Route::get('activity/meta', "\\addon\\mianyu_buy_gift\\controller\\AdminActivityController@meta")
        ->append(['_plugin' => 'mianyu_buy_gift', '_controller' => 'admin_activity', '_action' => 'meta']);
    Route::post('activity/iframe_token', "\\addon\\mianyu_buy_gift\\controller\\AdminActivityController@iframeToken")
        ->append(['_plugin' => 'mianyu_buy_gift', '_controller' => 'admin_activity', '_action' => 'iframe_token']);
    Route::get('activity/:id', "\\addon\\mianyu_buy_gift\\controller\\AdminActivityController@detail")
        ->append(['_plugin' => 'mianyu_buy_gift', '_controller' => 'admin_activity', '_action' => 'detail']);
    Route::get('record', "\\addon\\mianyu_buy_gift\\controller\\AdminRecordController@list")
        ->append(['_plugin' => 'mianyu_buy_gift', '_controller' => 'admin_record', '_action' => 'list']);
    Route::get('record/client_card', "\\addon\\mianyu_buy_gift\\controller\\AdminRecordController@clientCard")
        ->append(['_plugin' => 'mianyu_buy_gift', '_controller' => 'admin_record', '_action' => 'client_card']);
    Route::post('record/recover_preview', "\\addon\\mianyu_buy_gift\\controller\\AdminRecordController@recoverPreview")
        ->append(['_plugin' => 'mianyu_buy_gift', '_controller' => 'admin_record', '_action' => 'recover_preview']);
    Route::get('setting', "\\addon\\mianyu_buy_gift\\controller\\AdminSettingController@index")
        ->append(['_plugin' => 'mianyu_buy_gift', '_controller' => 'admin_setting', '_action' => 'index']);
})->middleware(\app\http\middleware\CheckAdmin::class)
  ->middleware(\app\http\middleware\ParamFilter::class);

// 后台写接口
Route::group(DIR_ADMIN . '/v1/mianyu_buy_gift', function () {
    Route::post('activity', "\\addon\\mianyu_buy_gift\\controller\\AdminActivityController@create")
        ->append(['_plugin' => 'mianyu_buy_gift', '_controller' => 'admin_activity', '_action' => 'create']);
    Route::put('activity/:id', "\\addon\\mianyu_buy_gift\\controller\\AdminActivityController@update")
        ->append(['_plugin' => 'mianyu_buy_gift', '_controller' => 'admin_activity', '_action' => 'update']);
    Route::post('activity/:id/status', "\\addon\\mianyu_buy_gift\\controller\\AdminActivityController@setStatus")
        ->append(['_plugin' => 'mianyu_buy_gift', '_controller' => 'admin_activity', '_action' => 'set_status']);
    Route::post('activity/:id/copy', "\\addon\\mianyu_buy_gift\\controller\\AdminActivityController@copy")
        ->append(['_plugin' => 'mianyu_buy_gift', '_controller' => 'admin_activity', '_action' => 'copy']);
    Route::delete('activity/:id', "\\addon\\mianyu_buy_gift\\controller\\AdminActivityController@delete")
        ->append(['_plugin' => 'mianyu_buy_gift', '_controller' => 'admin_activity', '_action' => 'delete']);
    Route::post('activity/sort', "\\addon\\mianyu_buy_gift\\controller\\AdminActivityController@sort")
        ->append(['_plugin' => 'mianyu_buy_gift', '_controller' => 'admin_activity', '_action' => 'sort']);
    Route::post('record/retry', "\\addon\\mianyu_buy_gift\\controller\\AdminRecordController@retry")
        ->append(['_plugin' => 'mianyu_buy_gift', '_controller' => 'admin_record', '_action' => 'retry']);
    Route::post('record/verify', "\\addon\\mianyu_buy_gift\\controller\\AdminRecordController@verify")
        ->append(['_plugin' => 'mianyu_buy_gift', '_controller' => 'admin_record', '_action' => 'verify']);
    Route::post('record/stop', "\\addon\\mianyu_buy_gift\\controller\\AdminRecordController@stop")
        ->append(['_plugin' => 'mianyu_buy_gift', '_controller' => 'admin_record', '_action' => 'stop']);
    Route::post('record/recover', "\\addon\\mianyu_buy_gift\\controller\\AdminRecordController@recover")
        ->append(['_plugin' => 'mianyu_buy_gift', '_controller' => 'admin_record', '_action' => 'recover']);
    Route::post('setting', "\\addon\\mianyu_buy_gift\\controller\\AdminSettingController@save")
        ->append(['_plugin' => 'mianyu_buy_gift', '_controller' => 'admin_setting', '_action' => 'save']);
    Route::post('setting/reconcile', "\\addon\\mianyu_buy_gift\\controller\\AdminSettingController@reconcile")
        ->append(['_plugin' => 'mianyu_buy_gift', '_controller' => 'admin_setting', '_action' => 'reconcile']);
})->middleware(\app\http\middleware\CheckAdmin::class)
  ->middleware(\app\http\middleware\ParamFilter::class)
  ->middleware(\app\http\middleware\RejectRepeatRequest::class);

// 前台会员中心接口
Route::group('console/v1/mianyu_buy_gift', function () {
    Route::get('activity', "\\addon\\mianyu_buy_gift\\controller\\clientarea\\ActivityController@list")
        ->append(['_plugin' => 'mianyu_buy_gift', '_controller' => 'activity', '_action' => 'list']);
    Route::get('activity/:id', "\\addon\\mianyu_buy_gift\\controller\\clientarea\\ActivityController@detail")
        ->append(['_plugin' => 'mianyu_buy_gift', '_controller' => 'activity', '_action' => 'detail']);
    Route::post('order/create', "\\addon\\mianyu_buy_gift\\controller\\clientarea\\OrderController@create")
        ->append(['_plugin' => 'mianyu_buy_gift', '_controller' => 'order', '_action' => 'create']);
    Route::post('order/cancel', "\\addon\\mianyu_buy_gift\\controller\\clientarea\\OrderController@cancel")
        ->append(['_plugin' => 'mianyu_buy_gift', '_controller' => 'order', '_action' => 'cancel']);
    Route::get('order/:id/status', "\\addon\\mianyu_buy_gift\\controller\\clientarea\\OrderController@status")
        ->append(['_plugin' => 'mianyu_buy_gift', '_controller' => 'order', '_action' => 'status']);
    Route::get('gifts', "\\addon\\mianyu_buy_gift\\controller\\clientarea\\GiftController@index")
        ->append(['_plugin' => 'mianyu_buy_gift', '_controller' => 'gift', '_action' => 'index']);
})->middleware(\app\http\middleware\ParamFilter::class)
  ->middleware(\app\http\middleware\CheckHome::class);
