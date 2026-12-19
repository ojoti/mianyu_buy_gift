<?php

namespace addon\mianyu_buy_gift\controller\clientarea;

use addon\mianyu_buy_gift\logic\ActivityLogic;
use addon\mianyu_buy_gift\logic\QualifyLogic;

require_once dirname(dirname(__DIR__)) . '/common.php';

/**
 * @title 前台买赠活动
 * @desc 买赠活动列表、详情、协议与资格预检
 * @use addon\mianyu_buy_gift\controller\clientarea\ActivityController
 */
class ActivityController extends ClientBaseController
{
    /**
     * @title 买赠活动列表
     * @desc 返回当前生效活动及当前客户的预检结果
     * @author 免域云
     * @version v1.0.0
     * @url /console/v1/mianyu_buy_gift/activity
     * @method GET
     * @namespace console/v1
     * @return \think\response\Json
     */
    public function list()
    {
        try {
            $clientId = $this->clientId();
            $activities = ActivityLogic::getAvailableActivities($clientId);
            $list = [];
            foreach ($activities as $activity) {
                $item = ActivityLogic::formatClientItem($activity);
                $item = array_merge($item, $this->qualifyFields($activity, $clientId));
                $list[] = $item;
            }
            $themeDefault = (string) mianyu_buy_gift_settings('default_theme');
            if (!in_array($themeDefault, ['classic', 'showcase'], true)) {
                $themeDefault = 'classic';
            }
            return $this->ok([
                'list'             => $list,
                'theme_default'    => $themeDefault,
                'enable_new_order' => intval(mianyu_buy_gift_settings('enable_new_order')),
            ]);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    /**
     * @title 买赠活动详情
     * @desc 返回活动详情、服务协议与当前客户资格预检结果
     * @author 免域云
     * @version v1.0.0
     * @url /console/v1/mianyu_buy_gift/activity/:id
     * @method GET
     * @namespace console/v1
     * @param int id - 活动ID
     * @return \think\response\Json
     */
    public function detail($id = 0)
    {
        try {
            $clientId = $this->clientId();
            $activity = ActivityLogic::findAvailable(intval($id));
            if ($activity === null) {
                return $this->fail(mianyu_buy_gift_lang('activity_unavailable'));
            }
            $item = ActivityLogic::formatClientItem($activity);
            $agreement = ActivityLogic::agreement($activity);
            $item['agreement'] = [
                'required' => (bool) $agreement['required'],
                'title'    => (string) $agreement['title'],
                'content'  => (string) $agreement['content'],
                'hash'     => (string) $agreement['hash'],
                'version'  => (string) $agreement['version'],
            ];
            $item = array_merge($item, $this->qualifyFields($activity, $clientId));
            $item['qualify'] = [
                'pass' => $item['can_buy'],
                'code' => $item['reason_code'],
                'msg'  => $item['reason'],
            ];
            return $this->ok($item);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    /**
     * 活动项的准入预检字段
     */
    private function qualifyFields(array $activity, $clientId)
    {
        $preview = QualifyLogic::preview($activity, $clientId);
        return [
            'can_buy'       => (bool) $preview['can_buy'],
            'reason'        => (string) $preview['reason'],
            'reason_code'   => (string) $preview['code'],
            'used_limit'    => intval($preview['used_limit']),
            'remain_limit'  => $preview['remain'] === null ? null : intval($preview['remain']),
            'joined'        => (bool) $preview['joined'],
            'pending_order' => $preview['pending'] ?? null,
        ];
    }
}
