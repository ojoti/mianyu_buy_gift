# 买一送一（买赠）插件 实现计划

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** 在 `public/plugins/addon/mianyu_buy_gift/` 内实现 IDCSMART V10 买一送一（买赠）插件：后台固定配置活动、前台会员下单/支付、赠品原生订单零元冲抵自动发放、续费续送、安全防护与对账、两套可切换主题的前台页面。

**Architecture:** 方案 A「原生订单 + 插件编排」：主单/赠品单/续送单全部走原生 `OrderModel::createOrder` / `IdcsmartRenewModel::renew`，插件在 `after_order_create` 写入负向 `order_item`（`type=addon_mianyu_buy_gift`，`rel_id=delivery.id`）将金额冲抵为 0，借原生 `amount<=0 → processPaidOrder / renewHandle` 路径完成发放；`order_paid` 只创建交付单并入原生任务队列，`taskRun` 异步幂等交付；不修改任何系统文件，新建 5 张插件自有表。

**Tech Stack:** PHP 8.1+ / ThinkPHP（`think\facade\Db`）/ IDCSMART V10 插件机制（`app\common\lib\Plugin`、`hook()`、`add_task()`）/ 后台 Vue2 + TDesign / 前台 Vue2 + Element UI。

**Spec:** `public/plugins/addon/mianyu_buy_gift/docs/买赠插件设计文档.md`（下称「设计文档」，章节号如 §5.3）。

## Global Constraints

- 零侵入：不得修改 `app/`、`config/`、`route/`、`public/clientarea/`、`public/admin/` 或其他插件任何文件；只新增 `public/plugins/addon/mianyu_buy_gift/` 下文件；不新建/修改原生表结构，只新建 5 张 `addon_mianyu_buy_gift_*` 表。
- 主类 `addon\mianyu_buy_gift\MianyuBuyGift` 的 `public` 非 final 方法只能是生命周期（`install/uninstall/upgrade`）与钩子方法（系统反射自动注册为钩子）；辅助逻辑放 `logic/` 类或 `private` 方法。
- 所有 PHP 文件以 `<?php` 开头（模板 html 除外）；命名空间 `addon\mianyu_buy_gift\...`；每个 controller/logic 文件 `require_once` 对应层级的 `common.php`。
- 插件标识：目录 `mianyu_buy_gift`，主类 `MianyuBuyGift`，`$info['name']='MianyuBuyGift'`、`title='买一送一（买赠）'`、`author='免域云'`、`version='1.0.0'`，`public $noNav = true;`。
- 订单项标记类型常量：`addon_mianyu_buy_gift`（负向优惠明细，`amount = -订单金额`，`description = '买赠优惠'`）。
- 交付幂等键：`first:{relation_id}`、`renew:{relation_id}:{trigger_order_id}:{gift_host_id}`；`delivery.idempotency_key` 唯一索引。
- 状态枚举：relation `pending/fulfilling/stopped/cancelled`；delivery `waiting/processing/success/failed/pending_verify/cancelled`。
- 禁止：`OrderTmpModel::pay`、`update_credit` 用于赠品单；不得调用 `renew()` 前不检查客户未支付续费单（会触发 `deleteUnpaidRenewOrder` 删除客户订单）。
- 验证命令（Windows Git Bash）：`php -l <file>` 输出含 `No syntax errors detected` 即通过（CLI 有 pdo_mysql 噪音，只看 syntax 行）；`bsdtar` 打包。
- GitHub 推送 / Release 必须在全部任务完成后再次向用户确认，不得自行推送。
- 不派发子代理（用户此前拒绝过），全部本会话内联顺序执行。

---

### Task 1: 插件骨架与基础层（common/config/DDL/lang/sidebar/auth/主类生命周期）

**Files:**
- Create: `public/plugins/addon/mianyu_buy_gift/common.php`
- Create: `public/plugins/addon/mianyu_buy_gift/config.php`
- Create: `public/plugins/addon/mianyu_buy_gift/install.sql.php`
- Create: `public/plugins/addon/mianyu_buy_gift/MianyuBuyGift.php`
- Create: `public/plugins/addon/mianyu_buy_gift/sidebar.php`
- Create: `public/plugins/addon/mianyu_buy_gift/sidebar_clientarea.php`
- Create: `public/plugins/addon/mianyu_buy_gift/auth.php`
- Create: `public/plugins/addon/mianyu_buy_gift/lang/zh-cn.php`, `lang/en-us.php`, `lang/zh-hk.php`（任务结束时先放通用词条，后续任务增量追加）

**Interfaces (Produces):**
- 常量：`MIANYU_BUY_GIFT_NAME='MianyuBuyGift'`、`MIANYU_BUY_GIFT_ITEM_TYPE='addon_mianyu_buy_gift'`、状态常量 `MIANYU_BUY_GIFT_REL_PENDING/FULFILLING/STOPPED/CANCELLED`、`MIANYU_BUY_GIFT_DLV_WAITING/PROCESSING/SUCCESS/FAILED/PENDING_VERIFY/CANCELLED`。
- 函数：`mianyu_buy_gift_db_prefix()`、`mianyu_buy_gift_table($name)`、`mianyu_buy_gift_default_settings()`、`mianyu_buy_gift_settings($key=null)`、`mianyu_buy_gift_asset_ver($file='')`、`mianyu_buy_gift_lang($key,$replace=[])`、`mianyu_buy_gift_log($message,$level='info')`、`mianyu_buy_gift_agreement_hash($content)`、`mianyu_buy_gift_agreement_version($content)`、`mianyu_buy_gift_order_marker_item($orderId)`、`mianyu_buy_gift_order_has_marker($orderId)`、`mianyu_buy_gift_json_decode($raw)`。
- 配置键（config.php）：`enable_new_order`（默认 '1'）、`default_theme`（classic/showcase，默认 classic）、`max_retry`（默认 '3'）、`reconcile_days`（默认 '7'）、`auto_reconcile`（默认 '1'）。
- 主类：`install()`（执行 install.sql.php 所有语句，重复安全）、`uninstall()`（卸载保护抛异常 + 不 DROP 业务表，见 §5.5.4）、`upgrade()`（同 install）。

- [ ] **Step 1:** 写 `common.php`，全部函数用 `if (!function_exists(...))` 包裹；`mianyu_buy_gift_order_marker_item($orderId)` 查 `Db::name('order_item')->where('order_id',$orderId)->where('type', MIANYU_BUY_GIFT_ITEM_TYPE)->find()`，异常返回 null；`mianyu_buy_gift_settings()` 读 `Db::name('plugin')->where('name', MIANYU_BUY_GIFT_NAME)->value('config')` 并 JSON 合并，逻辑照搬 `mianyu_ai_assistant/common.php:45-80`。
- [ ] **Step 2:** 写 `install.sql.php`（返回语句数组，先 `$prefix = mianyu_buy_gift_db_prefix();`，每张表 `CREATE TABLE IF NOT EXISTS`，`ENGINE=InnoDB DEFAULT CHARSET=utf8mb4`，字段严格按设计文档 §4）：
  - `activity`：`id, name, description, status, theme_default, start_time, end_time, copies, require_certification, client_type, client_level_mode, client_level_ids, limit_per_client, agreement_required, agreement_title, agreement_content, sort_order, create_time, update_time`；KEY `idx_status(status)`。
  - `activity_product`：`id, activity_id, role, product_id, product_name, billing_cycle, cycle_name, config_options, config_summary, price_snapshot, create_time, update_time`；KEY `idx_activity(activity_id, role)`。
  - `relation`：`id, activity_id, client_id, main_order_id, main_host_id, main_product_id, activity_snapshot, qualification_snapshot, agreement_version, agreement_hash, agreed_at, status, stop_reason, stop_time, create_time, update_time`；`UNIQUE KEY uk_main_order(main_order_id)`，KEY `idx_client(client_id)`、`idx_main_host(main_host_id)`、`idx_activity_client(activity_id, client_id)`。
  - `delivery`：`id, relation_id, activity_id, client_id, type, idempotency_key, trigger_order_id, main_host_id, gift_host_id, gift_order_id, renew_id, gift_host_ids, copies, billing_cycle, billing_cycle_time, status, attempts, last_error, create_time, update_time, finish_time`；`UNIQUE KEY uk_idem(idempotency_key)`，KEY `idx_relation(relation_id)`、`idx_trigger(trigger_order_id)`、`idx_gift_host(gift_host_id)`、`idx_status(status)`。
  - `agreement_log`：`id, client_id, activity_id, order_id, agreement_version, agreement_hash, agreement_title, ip, user_agent, agreed_time`；KEY `idx_client(client_id)`、`idx_order(order_id)`。
- [ ] **Step 3:** 写 `MianyuBuyGift.php`（此时只含 install/uninstall/upgrade + `ensureTables()` private）：`uninstall()` 先查未完成交付 `delivery where status NOT IN ('success','cancelled')` 与有效关系 `relation where status IN ('pending','fulfilling')`，任一 >0 则 `throw new \Exception(mianyu_buy_gift_lang('uninstall_blocked'));`（文案「存在未完成的买赠交付或生效中的买赠续送关系，暂不能卸载；请先处理完成或停止相关关系」），否则 `return true;`（不删表）。
- [ ] **Step 4:** 写 `sidebar.php`（后台 3 项：`activity` / `record` / `settings`，名称键 `nav_plugin_addon_mianyu_buy_gift`、`nav_plugin_addon_mianyu_buy_gift_activity`、`nav_plugin_addon_mianyu_buy_gift_record`、`nav_plugin_addon_mianyu_buy_gift_settings`）、`sidebar_clientarea.php`（`activity` / `gifts`，键 `nav_plugin_addon_mianyu_buy_gift`、`nav_plugin_addon_mianyu_buy_gift_activity_page`、`nav_plugin_addon_mianyu_buy_gift_gifts`）、`auth.php`（`auth_plugin_mianyu_buy_gift` 及子权限：活动管理 `AdminActivityController::*`、记录管理 `AdminRecordController::*`、设置 `AdminSettingController::*`）。
- [ ] **Step 5:** `php -l` 全部新 PHP 文件，期望全部 `No syntax errors detected`。

---

### Task 2: ActivityLogic 与 QualifyLogic

**Files:**
- Create: `public/plugins/addon/mianyu_buy_gift/logic/ActivityLogic.php`
- Create: `public/plugins/addon/mianyu_buy_gift/logic/QualifyLogic.php`

**Interfaces (Produces):**
- `ActivityLogic::listForAdmin(array $param): array` → `['list'=>[], 'count'=>0]`（每项含 `main`, `gift` 配置行、`main_product_name`, `gift_product_name`, `gift_copies`, `status_text`, `config_error`）
- `ActivityLogic::detailForAdmin(int $id): ?array`（含 `main` / `gift` 解码后 `config_options`）
- `ActivityLogic::save(array $param, int $id = 0): array` → `['status'=>200|400,'msg'=>...,'data'=>['id'=>int]]`
  - 校验：name 必填≤100、copies≥1 整数、theme_default∈(classic,showcase)、client_type∈(all,new,old)、client_level_mode∈(all,include,exclude)、limit_per_client≥0、simulate
  - 写 `activity` + 删除旧 `activity_product` 再写入 main/gift 两行（`role=main|gift`，`product_id>0`，`config_options` 经 `json_decode` 校验为数组后 `json_encode(JSON_UNESCAPED_UNICODE)`，`billing_cycle = config_options['cycle'] ?? ''`）；main 与 gift 的 `product_id` 必须不同，否则 400「购买商品与赠品商品不能相同」
  - `activity_product` 的 `product_name` 优先取入参 `main_product_name`/`gift_product_name`，无则查 `Db::name('product')->where('id',productId)->value('name')`；`cycle_name` 优先入参，否则取 `config_options['cycle_name'] ?? billing_cycle`
- `ActivityLogic::setStatus(int $id, int $status): array`、`copy(int $id): array`（名称加「-副本」、status=0）、`delete(int $id): array`（存在 relation 时 400「已有购买记录的活动不能删除，请改为停用」）、`sort(array $ids): array`（按传入顺序写入 `sort_order` 倒序：`count($ids)-$i`）
- `ActivityLogic::getAvailableActivities(int $clientId = 0): array`（`status=1` 且 `(start_time=0||start_time<=now)` 且 `(end_time=0||end_time>now)`，按 `sort_order desc, id desc`）
- `ActivityLogic::findAvailable(int $id): ?array`（同上条件单条）
- `ActivityLogic::decodeRow(array $row): array`（把 `main`/`gift` 行拼上，`config_options` 解码为数组；无 main/gift 返回 null）
- `ActivityLogic::agreement(array $activity): array{required:bool,title:string,content:string,hash:string,version:string}`
- `ActivityLogic::configSummary(array $configOptions): string`（递归展开 `configoption`/`cascade_configoption`，把 `cycle` 等标量拼为 `键:值` 逗号串，长度截断 500）
- `QualifyLogic::check(array $activity, int $clientId, array $extra = []): array` → `['pass'=>bool,'code'=>string,'msg'=>string,'snapshot'=>array,'agreement'=>array]`
  - `$extra` 可含 `agreement_accept`(bool/int)、`agreement_hash`(string)；`check()` 内部顺序见设计文档 §5.2 第 3 条，code 依次：`plugin_off`、`activity_unavailable`、`agreement_required`、`agreement_changed`、`cert_required`、`client_type`、`client_level`、`limit_reached`、`exist_pending`、`invalid_config`
  - `snapshot` 结构：`['certified'=>bool,'client_type'=>'new'|'old','level_id'=>int,'level_name'=>string,'level_match'=>bool,'used_limit'=>int,'checked_at'=>time()]`
- `QualifyLogic::pendingMainOrder(int $clientId): ?array`（`relation.status=pending` + 原生订单 `status IN ('Unpaid','WaitUpload','WaitReview','ReviewFail')`，返回 `['relation_id','order_id','activity_id','activity_name','amount','unpaid_timeout','remain_pay_time','create_time']`）
- `QualifyLogic::checkCert(int $clientId): bool`（包装 `check_certification($clientId)`，函数不存在返回 false）
- `QualifyLogic::clientType(int $clientId): string`（`new_client($clientId)` → 'new' 否则 'old'）
- `QualifyLogic::clientLevel(int $clientId): array`（`try { Db::name('addon_idcsmart_client_level_client_link')->where('client_id',$clientId)->value('addon_idcsmart_client_level_id') } catch (\Throwable) { 0 }`，再查 `addon_idcsmart_client_level` 取 name；查不到返回 `['level_id'=>0,'name'=>'']`）
- `QualifyLogic::agreeLog(int $clientId, int $activityId, int $orderId, array $agreement): void`（写 `agreement_log`，IP 用 `request()->ip()`，UA 截断 255）

**Steps:**
- [ ] **Step 1:** 实现 ActivityLogic（所有 DB 用 `Db::name('...')`，表名用 `mianyu_buy_gift_table('activity')` 的全名传 `Db::table(...)`——注意 `Db::name()` 会自动加前缀，因此统一用 `Db::table(mianyu_buy_gift_table('activity'))`）。
- [ ] **Step 2:** 实现 QualifyLogic（限购统计：`relation where activity_id, client_id, status IN ('pending','fulfilling')` 计数 `>= limit_per_client` 拒绝；`exist_pending` 存在时返回 `msg` 与 `snapshot['pending']`）。
- [ ] **Step 3:** `php -l logic/ActivityLogic.php logic/QualifyLogic.php`，期望 No syntax errors。

---

### Task 3: OrderLogic 与 DeliveryLogic（首次赠品交付核心）

**Files:**
- Create: `public/plugins/addon/mianyu_buy_gift/logic/OrderLogic.php`
- Create: `public/plugins/addon/mianyu_buy_gift/logic/DeliveryLogic.php`

**Interfaces (Produces):**
- `OrderLogic::buildMainCustomfield(int $activityId, string $agreeHash): array` → `['mianyu_buy_gift'=>['role'=>'main','aid'=>$activityId,'agree_hash'=>$agreeHash]]`
- `OrderLogic::createMainOrder(array $activity, int $clientId, array $qualify, array $agreement, array $param): array`
  - 重组产物 `products = [['product_id'=>main.product_id,'config_options'=>main.config_options,'qty'=>1]]`（`config_options` 为解码数组，原样传给原生 `createOrder`）
  - 调 `(new \app\common\model\OrderModel())->createOrder(['type'=>'new','client_id'=>$clientId,'products'=>...,'customfield'=>['mianyu_buy_gift'=>['role'=>'main','aid'=>$activity['id'],'agree_hash'=>$agreement['hash']]]])`
  - 原生返回 `status=200` 时查 `relation.main_order_id=orderId`（`afterOrderCreate` 已建），返回 `['status'=>200,'msg'=>...,'data'=>['order_id','relation_id','amount','unpaid_timeout','remain_pay_time']]`；失败透传原生 `msg`
- `OrderLogic::giftOrderCustomfield(int $deliveryId): array`（`role=gift` + `delivery_id`）；`OrderLogic::renewCustomfield(int $deliveryId): array`（`role=renew` + `delivery_id`）
- `OrderLogic::findRelationByMainOrder(int $orderId): ?array`、`findRelationByMainHost(int $hostId): ?array`（`status IN ('fulfilling')` 及任意状态两条方法：`findActiveRelationByMainHost`）
- `OrderLogic::applyOffset(int $orderId, int $deliveryId, int $clientId): array|false`
  - 读取 `order.amount`（`Db::name('order')->where('id',$orderId)->value('amount')`），若 `amount <= 0` 返回 false（已冲抵过，幂等：先查 `mianyu_buy_gift_order_marker_item($orderId)` 存在则直接返回 true）
  - 插入 markers：`$now = time(); Db::name('order_item')->insert(['order_id'=>$orderId,'client_id'=>$clientId,'host_id'=>0,'product_id'=>0,'type'=>MIANYU_BUY_GIFT_ITEM_TYPE,'rel_id'=>$deliveryId,'description'=>'买赠优惠','amount'=>-floatval($amount),'gateway'=>'','gateway_name'=>'','notes'=>'','create_time'=>$now,'update_time'=>$now]); Db::name('order')->where('id',$orderId)->update(['amount'=>0,'amount_unpaid'=>0,'update_time'=>$now]); return ['discount'=>-floatval($amount)];`
  - 注意：若插入后发生异常，调用方/原生事务会回滚（原生 `createNewOrder` 在事务内调用 `after_order_create`）
- `OrderLogic::orderHostIds(int $orderId): array`（`order_item where order_id and type='host'` 的 `rel_id` 列表）
- `OrderLogic::cancelPending(int $clientId, int $orderId): array`（校验 relation 属于该 client 且 `status=pending`，调 `(new \app\common\model\OrderModel())->cancelOrder($orderId)`，返回原生结果）
- `OrderLogic::clientOrderStatus(int $clientId, int $orderId): array` → `['status'=>200,'data'=>['order_status','amount','relation_status','pending'=>bool,'stop_reason']]`（非本人订单 400）
- `DeliveryLogic::createFirstDelivery(array $relation, int $mainHostId): ?array`（幂等：先按 `idempotency_key=first:{relation.id}` 查，存在返回该行；否则 insert `type='first'`, `trigger_order_id=relation.main_order_id`, `main_host_id=$mainHostId`, `copies=活动快照 copies`, `billing_cycle=活动快照 gift.billing_cycle`, `billing_cycle_time=活动快照 gift.billing_cycle_time ?? 0`, `status=waiting`, `client_id`, `activity_id`）
- `DeliveryLogic::enqueue(int $deliveryId): bool`（调 `add_task(['type'=>'addon_mianyu_buy_gift_deliver','rel_id'=>$deliveryId,'description'=>'买赠交付#'.$deliveryId,'task_data'=>json_encode(['delivery_id'=>$deliveryId])])`，捕获 `\Throwable` 返回 false；不抛出）
- `DeliveryLogic::claim(int $deliveryId): ?array`（CAS：`Db::table(delivery)->where('id',$deliveryId)->whereIn('status',['waiting','failed'])->update(['status'=>'processing','attempts'=>Db::raw('attempts+1'),'update_time'=>time()])`，影响行数 1 才返回更新后的行，否则 null）
- `DeliveryLogic::run(int $deliveryId): array{result:string,status:string}`（`result` ∈ `Finish|Failed|PendingVerify`，`status` 为最新 delivery 状态；详见下方步骤）
- `DeliveryLogic::verify(int $deliveryId, bool $requeue = false): array`（按标记项核验：找到 marker → 读 marker 订单的 `type`/状态与 host 列表 → 成功回填 `gift_order_id/gift_host_ids` 并置 `success`；找不到 marker → 若 `$requeue` 且 attempts < max_retry 则回到 `waiting` + enqueue；否则保持/置 `pending_verify`）
- `DeliveryLogic::retry(int $deliveryId): array`（后台手动重试：仅 `failed/pending_verify` 允许，置 `waiting` + enqueue，返回 `['status'=>200|400,'msg'=>...]`）
- `DeliveryLogic::stopUnstarted(int $relationId, string $reason, ?int $triggerOrderId = null): int`（把 `waiting/failed/pending_verify` 置 `cancelled`，返回影响行数；`processing` 不打断）
- `DeliveryLogic::getFirstHostIds(array $relation): array`（取该关系 `type='first' AND status='success'` 的 `gift_host_ids` JSON 解码合并去重）
- `DeliveryLogic::deliverFirst(array $delivery): string` / `deliverRenew(array $delivery): string`（由 `run()` 按 `type` 分派；见步骤）

**Steps:**
- [ ] **Step 1:** 写 `OrderLogic.php`（见接口；`createMainOrder` 捕获 `\Throwable` 返回 400）。`php -l` 检查。
- [ ] **Step 2:** 写 `DeliveryLogic::createFirstDelivery/enqueue/claim/getFirstHostIds`。`php -l`。
- [ ] **Step 3:** 写 `DeliveryLogic::run()`：`claim` 失败时若行已是 `success` 返回 `['result'=>'Finish','status'=>'success']`，否则返回 `['result'=>'Finish','status'=>$currentStatus]`；`claim` 成功 → 先调用 `verify($id, false)`（幂等）；若 marker 存在则直接返回结果；否则按 `type` 分派。
- [ ] **Step 4:** 写 `DeliveryLogic::deliverFirst($delivery)`：
  1. 取 relation 与活动快照（`relation.activity_snapshot` JSON：含 `id,name,theme,copies,gift:{product_id,product_name,billing_cycle,cycle_name,config_options,price_snapshot},main:{...}`）；若 `relation.status != fulfilling` 或主订单不满足（`order where id=main_order_id` 的 `status=='Paid'`）→ 置 `cancelled`、`last_error='precondition_failed'`，返回 `'Finish'`；主主机 `host where id=main_host_id and is_delete=0` 状态不在 `('Terminated','Cancelled','Deleted')` 才继续，否则同上取消。
  2. 若 `gift_host_ids` 已有值且 marker 存在 → `verify` 返回 `'Finish'`。
  3. 调 `(new \app\common\model\OrderModel())->createOrder(['type'=>'new','client_id'=>$clientId,'products'=>array_fill(0,$copies,['product_id'=>$gift['product_id'],'config_options'=>$gift['config_options'],'qty'=>1]),'customfield'=>['mianyu_buy_gift'=>['role'=>'gift','delivery_id'=>$delivery['id']]]])`（`try/catch \Throwable`）。
  4. 成功（`status==200` 且 `data.id`）：回查 marker 与订单主机（`OrderLogic::orderHostIds($orderId)`）；若 marker 存在且 hosts 非空 → `update delivery status=success, gift_order_id, gift_host_ids=json_encode($hostIds), finish_time, last_error=''`；若 marker 缺失或 hosts 空 → `pending_verify` + `last_error='marker_missing'`，返回 `'Finish'`。
  5. 原生返回 400：判为业务失败（配置失效/库存/商品下架等）：`status=failed`, `last_error=mb_substr($msg,0,480)`；若错误文案/文本含「库存」等可重试迹象则返回 `'Failed'`，否则返回 `'Finish'`（终态失败，等后台重试）。实现上统一：`failed` 时 `attempts < settings('max_retry')` 返回 `'Failed'`，否则 `'Finish'`。
  6. 抛异常/超时：先 `verify($id, false)` 查 marker（可能实际已建单）；若找到走成功/核验；找不到 → `status=pending_verify`，`last_error=mb_substr($e->getMessage(),0,480)`，返回 `'Finish'`。
- [ ] **Step 5:** 写 `DeliveryLogic::verify()` 与 `retry()`/`stopUnstarted()`。`verify` 逻辑：
  - marker = `Db::name('order_item')->where('type',MIANYU_BUY_GIFT_ITEM_TYPE)->where('rel_id',$deliveryId)->find()`；找到则订单 `$orderId = marker['order_id']`；
  - `type=first`：hosts = `OrderLogic::orderHostIds($orderId)`；若 hosts 非空且订单存在 → update `gift_order_id=$orderId, gift_host_ids, status='success', finish_time=time(), last_error=''`；否则 `failed`（`missing_host`）。
  - `type=renew`：读 `addon_idcsmart_renew` 表续费记录：`Db::table(mianyu_buy_gift_db_prefix().'addon_idcsmart_renew')->where('order_id',$orderId)->value('id')`（异常/无表时 0）→ 回填 `renew_id`；状态 `success, finish_time=time()`（续费单已实际完成续期，订单存在=成功）。
- [ ] **Step 6:** `php -l logic/OrderLogic.php logic/DeliveryLogic.php`，期望 No syntax errors。

---

### Task 4: RenewLogic、GuardLogic 与 ReconcileLogic

**Files:**
- Create: `public/plugins/addon/mianyu_buy_gift/logic/RenewLogic.php`
- Create: `public/plugins/addon/mianyu_buy_gift/logic/GuardLogic.php`
- Create: `public/plugins/addon/mianyu_buy_gift/logic/ReconcileLogic.php`

**Interfaces (Produces):**
- `RenewLogic::onOrderPaid(int $orderId): void`：若订单含 marker 项则 return；查订单项 `type='renew'`（`order_id=$orderId AND type='renew' AND host_id>0`）；对每个 `host_id` 查 `relation where main_host_id=host_id and status='fulfilling'`；对每个 relation：取首次交付成功主机 `DeliveryLogic::getFirstHostIds($relation)`；对每个 `gift_host_id` 调 `createRenewDelivery($relation, $orderId, $gift_host_id)`；每个新交付 `DeliveryLogic::enqueue($dlvId)`
- `RenewLogic::createRenewDelivery(array $relation, int $triggerOrderId, int $giftHostId): ?array`：幂等键 `renew:{relation_id}:{triggerOrderId}:{giftHostId}`；insert `type='renew'`, `trigger_order_id`, `main_host_id=relation.main_host_id`, `gift_host_id`, `copies=1`, `billing_cycle=gift cycle`（活动快照）, `status=waiting`；唯一键冲突捕获返回已有行；成功 `enqueue`
- `RenewLogic::deliverRenew(array $delivery): string`（worker 调用）：
  1. 前置核验：relation 仍 `fulfilling`；触发订单 `order where id=trigger_order_id` 存在且 `status='Paid'` 且非退款（`$order['is_refund']??0` 为 0 / `refund_amount` 与 `amount` 比较——实现取 `status=='Paid'` 且 `(float)($order['refund_amount']??0) < (float)$order['amount']` 且非全额退款；若订单 `status!='Paid'` 或是否退款的判断明确为已退款 → 置 `cancelled`、`last_error='trigger_refunded'`，返回 `'Finish'`）；赠品主机 `host where id=gift_host_id` 存在、`is_delete=0`、`client_id=relation.client_id`、`status IN ('Active','Suspended')`；否则终态失败 `cancelled`/`failed` 返回 `'Finish'`。
  2. 冲突检测：`Db::name('order')->alias('o')->join('order_item oi','oi.order_id=o.id')->where('oi.type','renew')->where('oi.host_id',$giftHostId)->whereIn('o.status',['Unpaid','WaitUpload','WaitReview','ReviewFail'])->value('o.id')` 非空 → update delivery `status='waiting', last_error='exists_unpaid_renew_order'`，返回 `'Failed'`（队列稍后重试；对账也会重排）。
  3. 调续费：`$renew = new \addon\idcsmart_renew\model\IdcsmartRenewModel(); $renew->isAdmin = true; $res = $renew->renew(['id'=>$giftHostId,'billing_cycle'=>$delivery['billing_cycle'],'customfield'=>['mianyu_buy_gift'=>['role'=>'renew','delivery_id'=>$delivery['id']]]]);`
     - 成功：`$res['status']==200 && (($res['code']??'')==='Paid')` → 回填（`afterOrderCreate` 已回填 `gift_order_id`、`renew_id`；若为空则查 marker 重新 `verify`）→ 置 `success`、`finish_time`；返回 `'Finish'`。
     - 明确 400 → `failed` + `last_error`；attempts < max_retry 返回 `'Failed'` 否则 `'Finish'`。
     - 异常 → 查 marker：存在则 `verify` 成功；否则 `pending_verify`，返回 `'Finish'`。
- `GuardLogic::stopRelation(int $relationId, string $reason): bool`（`fulfilling|pending → stopped`（pending 也可直接 stopped？实现：若当前 `pending` 保持 pending 还是 stopped——设计：退款/终止/过户/手动停止针对已是 fulfilling；`stopRelation` 对 `pending` 也置 `stopped` 但 stop_reason 记录）更新 `stop_reason, stop_time`；再 `DeliveryLogic::stopUnstarted($relationId, $reason)`；幂等返回是否变更）
- `GuardLogic::onMainOrderRefund(int $orderId): void`（relation by main_order_id：`pending→cancelled('refund')`、`fulfilling→stopRelation('refund')`）
- `GuardLogic::onRenewOrderRefund(int $orderId): void`（取消该 `trigger_order_id` 的 `waiting/failed` 续送交付为 `cancelled`；`success/processing/pending_verify` 仅记录日志）
- `GuardLogic::onHostTerminate(int $hostId): void`、`onHostDelete(int $hostId): void`、`onHostTransfer(int $hostId): void`（查 `findActiveRelationByMainHost` → `stopRelation('terminated'|'host_delete'|'transfer')`）
- `GuardLogic::onOrderCancel(int $orderId): void`（relation `pending` by main_order_id → `cancelled('cancel')` + stopUnstarted）
- `GuardLogic::onOrderDelete(int $orderId): void`（relation by main_order_id：`pending→cancelled('deleted')`；`fulfilling→stopRelation('deleted')`）
- `GuardLogic::beforePayCheck(array $param): ?array`（返回 400 数组或 null）：
  - `orderId = intval($param['order_id']??0)`，`order = $param['order']??null`（object/array 兼容取 `type`、`client_id`、`status`）
  - 有 marker 项 → `['status'=>400,'msg'=>'买赠赠品订单无需支付']`
  - 订单为 `type='combine'`：查子订单 `order_item where order_id=$orderId and type='combine'` 的 `rel_id` 列表；若任一子订单有 marker 项、或任一子订单是 `relation.main_order_id` 且 relation 非 `pending/filling` 待支付（即 `stopped/cancelled`）→ 阻断；更严格：任一子订单为买赠主单（`relation.main_order_id IN 子订单` 且 `status IN ('stopped','cancelled')`）→ 阻断
  - relation by main_order_id 且 `status IN ('stopped','cancelled')` → `['status'=>400,'msg'=>'买赠活动订单已失效，无法支付']`
- `ReconcileLogic::run(): array`（返回计数 `['verified'=>0,'requeued'=>0,'first_deliveries'=>0,'renew_deliveries'=>0,'failed_retried'=>0,'recovered_candidates'=>0]`）：
  1. `verifyStuck()`：`delivery where status IN ('processing','pending_verify')` → `verify($id, $requeue=true)`
  2. `reissueFirst()`：`relation where status='fulfilling'` 且 `notExists delivery type='first'` → 取 `main_host_id`，`createFirstDelivery` + `enqueue`
  3. `reissueRenew($days)`：`order_item oi join order o`：`oi.type='renew' AND o.type='renew' AND o.status='Paid' AND o.pay_time >= time()-days*86400` → 对每个 `oi.host_id`（作为主主机）查 `fulfilling` relation → 对每个已发放赠品主机，若幂等键 `renew:{rel}:{orderId}:{giftHostId}` 不存在且 `delivery where trigger_order_id=orderId and gift_host_id=giftHostId and status NOT IN ('cancelled','success')` 不存在 → `createRenewDelivery` + `enqueue`
  4. `retryFailed()`：`delivery where status='failed' AND attempts < max_retry AND last_error NOT IN (...终态错误列表)` → 置 `waiting` + `enqueue`；`last_error='exists_unpaid_renew_order'` 的 `waiting` 已挂起，等客户支付后对账不会自动重发——补充：每日对账对 `delivery where status='waiting'` 且 `attempts>0` 且存在对应任务不在队列中时重新 enqueue（通过 `enqueue()` 幂等捕获）
  5. `recoverCandidates()`：`relation` 缺失扫描：近 `reconcile_days` 天 `order type='new' status='Paid'` 且存在 `order_item type='host'` 且 host 的 `product_id` 属于任一活动 `activity_product role='main'`、`order.create_time >= activity.start_time`（activity.start_time=0 则只取近 days 天）、且不在 `relation.main_order_id` 且订单无 marker → 只返回候选列表（`ReconcileLogic::recoverPreview($orderId)` 与 `run()` 中计数用 `RecoverLogic` 共用 `findRecoverCandidates($limit=50)`）
- `ReconcileLogic::recoverPreview(int $orderId): array`（返回 `['status'=>200,'data'=>['order'=>..., 'client'=>..., 'host'=>..., 'candidates'=>[[activity_id, activity_name, gift_name, copies, qualification_diff]]]]`；不通过时 400 原因）
- `ReconcileLogic::recover(int $orderId, int $activityId): array`（二次校验后：写 `relation`（`status='fulfilling'`、`main_host_id`=host id、快照按当前活动配置与当前客户状态构造、`agreement_version='recovered'`、`agreement_hash=''`）、`createFirstDelivery` + `enqueue`；写 `active_log`；返回 200）

**Steps:**
- [ ] **Step 1:** 实现 `RenewLogic.php`（含 `deliverRenew`，接口见上）。`php -l`。
- [ ] **Step 2:** 实现 `GuardLogic.php` 与 `ReconcileLogic.php`。`php -l`。
- [ ] **Step 3:** 核对 `addon_idcsmart_renew` 表名/字段（`Db::table(prefix.'addon_idcsmart_renew')`）确认字段 `id`,`order_id`，用 `grep -n "protected \$name\|'order_id'" public/plugins/addon/idcsmart_renew/model/IdcsmartRenewModel.php | head` 验证；若字段名不同按实际调整 `verify()`。

---

### Task 5: 主类钩子接线（MianyuBuyGift.php）

**Files:**
- Modify: `public/plugins/addon/mianyu_buy_gift/MianyuBuyGift.php`（新增 public 钩子方法，全部逻辑一行委托到 logic 类）

**Interfaces (Produces):** public 方法最终清单（除 install/uninstall/upgrade 外全部为钩子）：
- `afterOrderCreate($param = [])`：
  ```php
  $orderId = intval($param['id'] ?? 0);
  $marker = $param['customfield']['mianyu_buy_gift'] ?? null;
  if ($orderId <= 0 || !is_array($marker)) return;
  \addon\mianyu_buy_gift\logic\OrderLogic::afterOrderCreate($orderId, $marker);
  ```
  并把该静态方法补到 `OrderLogic`（Task 3 中一并实现）：
  - `role=main`：校验 `aid>0`、订单 `type='new'`、`relation` 不存在同 `main_order_id`；读取活动 + 解码配置；`agreement_hash` 与当前协议哈希一致（不一致返回不建 relation，使订单不享受买赠——但资格已在控制器校验，正常一致；不一致则按普通订单处理并记录日志）；`QualifyLogic` 快照可从 `$marker['snapshot']` 不可信 → 改为重新计算 `['certified'=>checkCert,'client_type'=>clientType,'level_id'=>...,'used_limit'=>已用次数+1]` 存入 `qualification_snapshot`；写入 `relation`（status=pending, activity_snapshot=json_encode(活动摘要含 main/gift 配置解码后的 config_options 与 copies/theme/name， `agreement_version/hash/agreed_at`），写 `agreement_log`（order_id=$orderId）
  - `role=gift`：校验订单 `type='new'`、`delivery_id>0`、`delivery` 处于 `processing` 且 `gift_order_id=0` 且无 marker 项 → `OrderLogic::applyOffset($orderId, $deliveryId, $clientId)`；回填 `delivery.gift_order_id=$orderId`
  - `role=renew`：校验订单 `type='renew'`、`delivery_id>0`、`delivery.type='renew'` 且处于 `processing` 且 `gift_order_id=0` 且无 marker 项 → `applyOffset`；回填 `delivery.gift_order_id=$orderId` 与 `renew_id`（`Db::table(prefix.'addon_idcsmart_renew')->where('order_id',$orderId)->value('id')`）
  - 任何校验不通过：仅 `mianyu_buy_gift_log` 记录，不修改金额（避免误冲抵普通订单）
- `orderPaid($param = [])`：`$orderId = intval($param['id'] ?? 0); DeliveryLogic::onOrderPaid($orderId); RenewLogic::onOrderPaid($orderId);`
  - 新静态方法 `DeliveryLogic::onOrderPaid(int $orderId)`：有 marker 项 return；`relation where main_order_id=$orderId and status='pending'` 存在 → 取主单 `order` 校验 `status=='Paid'`；主主机 `OrderLogic::orderHostIds($orderId)[0] ?? 0`；事务外顺序：update relation `status='fulfilling', main_host_id=$hostId, update_time`（where status='pending' 条件更新，防并发重复）；`createFirstDelivery($relation, $hostId)`；`enqueue($dlv['id'])`
- `beforeOrderPay($param = [])`：`return GuardLogic::beforePayCheck($param);`
- `afterOrderCancel($param = [])`：`GuardLogic::onOrderCancel(intval($param['id'] ?? 0));`
- `afterOrderDelete($param = [])`：`GuardLogic::onOrderDelete(intval($param['id'] ?? 0));`
- `afterOrderRefund($param = [])`：`$id = intval($param['id'] ?? 0); GuardLogic::onMainOrderRefund($id); GuardLogic::onRenewOrderRefund($id);`
- `afterHostTerminateSuccess($param = [])`：`GuardLogic::onHostTerminate(intval($param['id'] ?? 0));`
- `afterHostDelete($param = [])`：`GuardLogic::onHostDelete(intval($param['id'] ?? 0));`
- `afterHostSoftDelete($param = [])`：`GuardLogic::onHostDelete(intval($param['id'] ?? 0));`
- `afterHostTransfer($param = [])`：`GuardLogic::onHostTransfer(intval($param['host_id'] ?? 0));`
- `taskRun($param = [])`：`if (($param['type'] ?? '') !== 'addon_mianyu_buy_gift_deliver') return null; $res = DeliveryLogic::run(intval($param['rel_id'] ?? 0)); return $res['result'];`（返回 `'Finish'`/`'Failed'`/`'PendingVerify'`——注意原生任务命令只认 `'Finish'`/`'Failed'`；`PendingVerify` 视为非完成？统一返回 `'Finish'` 或 `'Failed'`，故 `run()` 的 `result` 只允许 `Finish|Failed`，`pending_verify` 一律 `'Finish'`）
- `dailyCron($param = [])`：`if (intval(mianyu_buy_gift_settings('auto_reconcile') ?? 1) === 1) ReconcileLogic::run();`
- 校验：`grep -n "public function" MianyuBuyGift.php` 仅出现 install/uninstall/upgrade + 上述 12 个钩子方法。

**Steps:**
- [ ] **Step 1:** 在 `OrderLogic` 补 `afterOrderCreate(int $orderId, array $marker): void` 与在 `DeliveryLogic` 补 `onOrderPaid(int $orderId): void`（若 Task 3 未写全）。`php -l`。
- [ ] **Step 2:** 在 `MianyuBuyGift.php` 写入全部钩子方法。`php -l MianyuBuyGift.php`。
- [ ] **Step 3:** 核对钩子名与原生触发名一一对应：`after_order_create`、`order_paid`、`before_order_pay`、`after_order_cancel`、`after_order_delete`、`after_order_refund`、`after_host_terminate_success`、`after_host_delete`、`after_host_soft_delete`、`after_host_transfer`、`task_run`、`daily_cron`；用 `grep -n "hook('after_order_create'\|hook('order_paid'\|hook('before_order_pay'\|hook('after_order_cancel'\|hook('after_order_delete'\|hook('after_order_refund'\|hook('after_host_terminate_success'\|hook('after_host_delete'\|hook('after_host_soft_delete'\|hook('after_host_transfer'\|hook('task_run'\|hook('daily_cron'" app/ public/plugins/addon/idcsmart_renew | head -30` 复核。

---

### Task 6: 后台控制器与路由

**Files:**
- Create: `public/plugins/addon/mianyu_buy_gift/controller/admin/AdminBaseController.php`（照搬参考 `controller/AdminBaseController.php` 的 params/ok/fail，改用 `mianyu_buy_gift_*` 助手）
- Create: `public/plugins/addon/mianyu_buy_gift/controller/admin/ActivityController.php`
- Create: `public/plugins/addon/mianyu_buy_gift/controller/admin/RecordController.php`
- Create: `public/plugins/addon/mianyu_buy_gift/controller/admin/SettingController.php`
- Create: `public/plugins/addon/mianyu_buy_gift/route.php`

**Interfaces (Produces):**
- `ActivityController`：`list()`（ActivityLogic::listForAdmin）、`detail()`（param id）、`create()`、`update()`（param id）、`setStatus()`（param id/status）、`copy()`（param id）、`delete()`（param id）、`sort()`（param ids 数组）、`meta()`（返回 `['themes'=>[...], 'levels'=>客户端等级列表(try/catch 空数组), 'products'=>前 100 个商品 id/name（Db::name('product')->field('id,name')->where('status',1)->limit(200)）]`）、`iframeToken()`（param `client_id` 可选：取 `Db::name('client')->where('status',1)->order('id asc')->value('id')`，无则取任意 `Db::name('client')->order('id asc')->value('id')`；`$jwt = create_jwt(['id'=>$clientId,'name'=>$username,'remember_password'=>0], 1800);` 返回 `['jwt'=>$jwt,'client_id'=>$clientId,'website_url'=>rtrim((string)configuration('website_url'),'/')]`）
  - 路由映射：`GET activity`→list、`GET activity/meta`→meta、`GET activity/:id`→detail、`POST activity`→create、`PUT activity/:id`→update、`PUT activity/:id/status`→setStatus、`POST activity/:id/copy`→copy、`DELETE activity/:id`→delete、`PUT activity/sort`→sort、`POST activity/iframe_token`→iframeToken（注意路由顺序：`activity/meta`、`activity/iframe_token` 必须在 `activity/:id` 之前注册）
- `RecordController`：`list()`（合并关系+交付：入参 `page/limit/keywords/activity_id/relation_status/delivery_status/type/client_id`；返回 `['list'=>[],'count'=>0]`，每项：relation 字段 + `client`（username/email）+ `activity_name` + `deliveries`（数组，每条含 `gift_hosts` 主机信息：`id,name,status,due_time,product_name,ip_list`——IP 从 `host_ip` 表 `dedicate_ip` 主 IP + `assign_ip` 逗号拆分，每项独立）、`main_host`（id/name/status/ip_list））、`retry()`（param id=delivery id → DeliveryLogic::retry）、`verify()`（param id → DeliveryLogic::verify($id, true) 返回结果）、`stop()`（param relation_id → GuardLogic::stopRelation($id,'admin')）、`recoverPreview()`（param order_id → ReconcileLogic::recoverPreview）、`recover()`（param order_id/activity_id → ReconcileLogic::recover）、`clientCard()`（param client_id → 只读查询 `client` 表 `id,username,email,phone,credit,status,create_time` + 认证状态 `QualifyLogic::checkCert` + 等级 `QualifyLogic::clientLevel` + 关系数统计）
- `SettingController`：`index()`（返回 `mianyu_buy_gift_settings()` + config.php 字段定义精简）、`save()`（遍历 config.php 键校验取值，写入 `Db::name('plugin')->where('name',MIANYU_BUY_GIFT_NAME)->update(['config'=>json_encode(array_merge(当前, 提交))])`；`enable_new_order` 0/1、`default_theme` classic/showcase、`max_retry` 1-10、`reconcile_days` 1-90、`auto_reconcile` 0/1）、`reconcile()`（`ReconcileLogic::run()` 返回计数）
- `route.php`：照抄参考插件结构：admin 只读组 + 写组（`RejectRepeatRequest` 中间件）路径前缀 `DIR_ADMIN . '/v1/mianyu_buy_gift'`，每路由 `append(['_plugin'=>'mianyu_buy_gift','_controller'=>'...','_action'=>'...'])`；console 组见 Task 8。检查参考插件写组中间件写法（route.php 第 96-130 行附近）并保持一致。

**Steps:**
- [ ] **Step 1:** 写 `AdminBaseController.php`、`ActivityController.php`。`php -l`。
- [ ] **Step 2:** 写 `RecordController.php`、`SettingController.php`。`php -l`。
- [ ] **Step 3:** 写 `route.php` 后台部分（先含全部路由，console 路由一并写入但指向 Task 8 控制器，最后统一 `php -l route.php`）。参考中间件：`->middleware(\app\http\middleware\CheckAdmin::class)->middleware(\app\http\middleware\ParamFilter::class)`；写组再加 `->middleware(\app\http\middleware\RejectRepeatRequest::class)`（按参考插件实际写法）。

---

### Task 7: 后台页面模板（活动列表 / 赠送记录 / 插件设置）

**Files:**
- Create: `public/plugins/addon/mianyu_buy_gift/template/admin/activity.html`
- Create: `public/plugins/addon/mianyu_buy_gift/template/admin/record.html`
- Create: `public/plugins/addon/mianyu_buy_gift/template/admin/settings.html`
- Create: `public/plugins/addon/mianyu_buy_gift/template/admin/assets/common.css`
- Create: `public/plugins/addon/mianyu_buy_gift/template/admin/assets/activity.js`
- Create: `public/plugins/addon/mianyu_buy_gift/template/admin/assets/record.js`
- Create: `public/plugins/addon/mianyu_buy_gift/template/admin/assets/settings.js`
- Create: `public/plugins/addon/mianyu_buy_gift/template/admin/js/lang.js`
- Create: `public/plugins/addon/mianyu_buy_gift/template/admin/lang/zh-cn.js`, `zh-hk.js`, `en-us.js`

**Interfaces (Produces):**
- 模板结构照搬参考 `provider.html`：`<link rel="stylesheet" href="/plugins/addon/mianyu_buy_gift/template/admin/assets/common.css" />` + `<div id="content" class="mbg-activity" v-cloak>...` + 页面内联 `<script src="/plugins/addon/mianyu_buy_gift/template/admin/js/lang.js"></script>`? —— 写操作触发 `window.onload` 中初始化 Vue（照搬 `provider.js` 的 `(function(window){var old_onload=window.onload; window.onload=function(){...}})(window);` 模式，`Vue.prototype.lang = Object.assign({}, window.lang||{}, window.plugin_lang||{})`）。`lang.js` 照抄参考 `js/lang.js` 仅改路径 `/plugins/addon/mianyu_buy_gift/template/admin/lang/`。每个模板底部 `<script src="/plugins/addon/mianyu_buy_gift/template/admin/assets/<page>.js?v=1.0.0"></script>`（具体加载方式对照参考 `provider.html` 末尾写法保持一致）。
- 所有 AJAX 用后台全局 `Axios`（`Axios.get('/mianyu_buy_gift/...')` 等，baseURL `/admin/v1`）；错误取 `err.data.msg || err.response.data.msg || err.message`。
- 二次确认：写操作（新建/编辑保存/启停/复制/删除/排序保存/重试/核验/停止续送/来源找回/保存设置/立即对账）统一 `this.$dialog.confirm({header, body, onConfirm})` 或页面内 `<t-dialog>` 确认弹窗（参考页面若用 `this.$confirm` 兼容可用 `window.confirm`？——统一使用 TDesign `this.$dialog.confirm({ theme:'warning', header: lang.xxx, body: ..., confirmBtn: ..., onConfirm: () => {...} })`，实现时若参考模板中存在确认写法优先照搬）。
- `activity.html`：
  - 头部：标题 + 帮助提示（点击展开 `<t-alert>`/灰色 tip 块，说明：固定配置主商品与赠品、准入条件、限购、协议、历史续送承诺）；按钮「刷新」「新建活动」。
  - 表格列：ID、名称、购买商品（product_name + cycle_name）、赠品（product_name × copies + cycle_name）、准入摘要（tags：实名/新老/等级/限购/协议）、主题、时间窗口、状态（`t-switch` 带确认）、排序（数字+上下移动保存或编辑表单修改）、操作（编辑/复制/删除）。
  - 新建/编辑弹窗（`t-dialog` width 820）：t-form 字段全部带帮助提示（label 后 `t-tooltip` 或下方 `.mbg-tip` 文案）：
    - 基础：活动名称*、活动说明 textarea、开始时间/结束时间（`t-datepicker` enableTimePicker 返回时间戳；支持留空=立即/长期，附带「留空表示立即开始/长期有效」提示）、赠品份数*（input-number ≥1，提示「每买 1 份主商品赠送几份赠品」）、默认主题（radio 经典横排/套餐橱窗）、排序、状态 switch（新建建议默认停用? 需求无限制，默认开启=1，并在保存前确认）
    - 购买商品区块：商品下拉（`meta.products`，支持 `t-select` filterable）+「一键获取配置」按钮 → 打开 iframe 模态框（内嵌 `<iframe :src="iframeUrl">`，父窗口监听 `message` 事件：`e.data.type==='iframeBuy'` → 读取 `e.data.params` / `e.data.price` → 保存 `main` 配置并关闭 iframe 弹窗；提示用户「在商品配置页选择周期与配置项后点击购买/确定按钮，配置将自动回传」）；展示已固化摘要（商品名、周期、配置摘要、价格快照）
    - 赠品商品区块：同上（`gift`）
    - 准入条件区块：需实名认证 switch；客户类型 radio（全部/新用户/老用户，提示新老判定基于原生规则）；会员等级模式 radio（不限/仅包含/排除）+ 等级多选（`meta.levels` 为空时显示提示「未检测到会员等级插件/数据，等级条件可能不生效」）+ 文本兜底输入等级 ID（逗号分隔，当 levels 为空时可用）；每人限购次数 input-number（0=不限）；需同意服务协议 switch + 协议标题 + 协议内容 textarea（提示保存后自动生成版本与哈希）
  - 排序：上移/下移或拖拽简化为「上移/下移」按钮调 `PUT activity/sort`（带确认）。
- `record.html`：
  - 筛选区：关键词（客户/订单/主机 ID）、活动下拉、关系状态、交付状态、类型（首次赠送/续送）、「来源找回」按钮、「立即对账」快捷（调 setting/reconcile）。
  - 表格（用 `t-table` 列 relation + 展开行显示 deliveries 明细；或平面表每行 delivery）：行展示 关系ID、客户（hover 显示客户悬浮卡片：`<t-popup trigger="hover" @visible-change>` 调 `record/client_card?client_id=`，卡片内容头像首字母、用户名、邮箱、余额、认证 tag、等级、注册时间）、活动、主订单/主主机（名称/状态/IP）、交付明细（每个 delivery：类型标签、状态标签（颜色映射 success 绿 / failed 红 / pending_verify 黄 / processing 蓝 / waiting 灰 / cancelled 默认）、尝试次数、错误、关联订单/主机（gift_hosts 主机名+状态+到期时间+IP 列表）、时间）；操作：失败/待核验可「重试」「核验」，关系 fulfilling 可「停止续送」（确认）。
  - 来源找回弹窗：输入订单 ID → 预览（展示订单/客户/主机/匹配的候选活动与资格差异）→ 选择候选活动 → 确认找回（二次确认）。
- `settings.html`：读取 `setting` 表单字段：新单开关（switch + 提示「关闭后仅停止新单，历史已支付关系的续费续送继续履约」）、默认主题（radio）、失败重试上限（1-10，提示说明影响队列与每日对账重试）、续费补扫天数（1-90）、每日自动对账（switch）、「保存设置」按钮（确认）；「立即执行对账」按钮（确认后展示各计数）；卸载须知说明块（存在未完成交付或生效关系时禁止卸载）。
- `common.css`：布局样式（`.mbg-head/.mbg-title/.mbg-tip/.mbg-tags/.mbg-muted/.mbg-form-tip/.mbg-config-box/.mbg-iframe/.mbg-client-card/.mbg-stat` 等）+ 必要响应式。
- `lang/zh-cn.js` 等：`window.plugin_lang = { 键: 文案 }`，键前缀 `mbg_`，全部页面中文文案（三语文件：zh-cn 全量中文；en-us 英文翻译；zh-hk 繁体或与 zh-cn 近似）。
- [ ] **Step 1:** 写 lang.js + 三个 lang 文件 + common.css。
- [ ] **Step 2:** 写 `activity.html` + `activity.js`。`php -l` 无（html/js）；用 `node --check template/admin/assets/activity.js` 校验 JS 语法。
- [ ] **Step 3:** 写 `record.html` + `record.js`；`settings.html` + `settings.js`；`node --check` 三个 JS 文件。
- [ ] **Step 4:** grep 核对模板中所有 `lang.mbg_xxx` 键都存在于 `zh-cn.js`（可用简单 node 脚本检查缺失键）。

---

### Task 8: 前台控制器（活动/下单/我的赠品）

**Files:**
- Create: `public/plugins/addon/mianyu_buy_gift/controller/clientarea/ClientBaseController.php`
- Create: `public/plugins/addon/mianyu_buy_gift/controller/clientarea/ActivityController.php`
- Create: `public/plugins/addon/mianyu_buy_gift/controller/clientarea/OrderController.php`
- Create: `public/plugins/addon/mianyu_buy_gift/controller/clientarea/GiftController.php`
- Modify: `public/plugins/addon/mianyu_buy_gift/route.php`（console 组）

**Interfaces (Produces):**
- `ClientBaseController`：`params()`、`clientId()`（`get_client_id(false)`）、`ok($data=[],$msg=null)`、`fail($msg,$data=[])`、`requireClient()`（未登录返回 `['not_login'=>true]` 或直接 response；实现为返回 clientId，0 时控制器 return `json(['status'=>401,'msg'=>'请先登录'])`）。
- `ActivityController::list()`：返回 `['list'=>[], 'theme_default'=>settings('default_theme'), 'enable_new_order'=>int]`；每项：`id,name,description,theme_default,start_time,end_time,copies,main:{product_id,product_name,billing_cycle,cycle_name,config_summary,price_snapshot},gift:{...},qualification:{require_certification,client_type,client_level_mode,limit_per_client,agreement_required,agreement_title},can_buy(bool),reason(string),used_limit,int,remain_limit(?int),joined(bool),deliverable?`；登录态可选（未登录也返回列表，`can_buy=false, reason='请先登录'`）。
- `ActivityController::detail()`（param id）：活动完整详情 + `agreement:{required,title,content,hash,version}` + `qualify:{pass,code,msg}` + `pending_order`（QualifyLogic::pendingMainOrder）；活动不可用 400。
- `OrderController::create()`：param `activity_id, agreement_accept, agreement_hash`
  1. clientId 必须 >0；`ActivityLogic::findAvailable($activityId)` 不存在 → 400「活动不存在或已结束」
  2. `QualifyLogic::check($activityRow, $clientId, ['agreement_accept'=>$param['agreement_accept']??0,'agreement_hash'=>$param['agreement_hash']??''])`；不通过 → 400 + code（`exist_pending` 时 data 附 pending_order 信息）
  3. `OrderLogic::createMainOrder($activityRow, $clientId, $qualify, $qualify['agreement'], $param)` → 透传结果
- `OrderController::cancel()`：param `order_id` → `OrderLogic::cancelPending($clientId, $orderId)`
- `OrderController::status()`（param id）：`OrderLogic::clientOrderStatus($clientId, $id)`
- `GiftController::index()`：返回 `['pending_order'=>?, 'relations'=>[...]]`
  - `pending_order` = `QualifyLogic::pendingMainOrder($clientId)`（再加活动/主商品名）
  - `relations`：该客户全部 `relation`（按 id desc）附 `deliveries`（按 id desc）；每条 delivery 附 `gift_hosts`：主机 ids → 查 `host`（id,name,status,due_time,billing_cycle_name,product_id,is_delete）→ 查 `product.name` 与 `host_ip`（`dedicate_ip`, `assign_ip` 拆分为 `ip_list` 数组：`[dedicate_ip（非空）, ...assign_ip]` 去重），每项 `['id','name','status','status_text','product_name','due_time','billing_cycle_name','ip_list'=>[]]`；续送状态文本由 `type/status/last_error` 映射为 lang 键。
- `route.php` console 组：
  ```php
  Route::group('console/v1/mianyu_buy_gift', function () {
      Route::get('activity', "...\\controller\\clientarea\\ActivityController@list")->append([...]);
      Route::get('activity/:id', "...\\ActivityController@detail")->append([...]);
      Route::post('order/create', "...\\OrderController@create")->append([...]);
      Route::post('order/cancel', "...\\OrderController@cancel")->append([...]);
      Route::get('order/:id/status', "...\\OrderController@status")->append([...]);
      Route::get('gifts', "...\\GiftController@index")->append([...]);
  })->middleware(\app\http\middleware\ParamFilter::class)
    ->middleware(\app\http\middleware\CheckHome::class);
  ```
- [ ] **Step 1:** 写 4 个 clientarea 控制器 + route.php console 段。`php -l` 全部。

---

### Task 9: 前台页面模板（两套主题活动页 + 我的赠品页）

**Files:**
- Create: `public/plugins/addon/mianyu_buy_gift/template/clientarea/pc/default/activity.html`
- Create: `public/plugins/addon/mianyu_buy_gift/template/clientarea/pc/default/gifts.html`

**约束（来自 ViewClientController 拼接方式）：** 模板首部以 `</head><body>` 衔接原生 header，末尾不写 `</body></html>`（原生 footer 负责）；不写 `{include}`；根节点含 `class="template"`（现有 `mainLoading` 由原生样式控制）；Vue2 + Element UI 全局可用（`Vue`, `ElementUI`, `Axios`（baseURL `/console/v1`，自动带 JWT））；页面脚本放到模板内联 `<script>`（或放 `template/clientarea/pc/default/js/mbg_clientarea.js` 单一共享文件并由两个页面 `<script src="/plugins/addon/mianyu_buy_gift/template/clientarea/pc/default/js/mbg_clientarea.js?v=1.0.0"></script>` 引用——采用共享 JS 文件 + 页面内仅写配置挂载，减少重复）。
- Create: `public/plugins/addon/mianyu_buy_gift/template/clientarea/pc/default/js/mbg_clientarea.js`
- Create: `public/plugins/addon/mianyu_buy_gift/template/clientarea/pc/default/css/mbg_clientarea.css`

**页面结构（照搬参考 `assistant.html` 的 `div.template` + `el-container` + `aside-menu` + `top-menu` + `el-main` 外壳，先读该文件确认准确标签与 Vue 挂载方式）：**
- `activity.html`：`<el-main>` 内：
  - 活动页头部：标题「买赠活动」+ 主题切换（`el-radio-group` / 两个按钮「经典横排」「套餐橱窗」，切换后写入 `localStorage['mbg_theme_'] + activityId`，优先级：用户选择 > 活动默认主题 > 插件默认主题）
  - 活动选择（`el-tabs` 或横向 chips，多个活动可切换；无活动显示空状态）
  - 待支付提示条（若 `pending_order` 存在）：主订单号/金额/剩余时间 + 「继续支付」「取消订单」按钮（取消需确认）
  - 活动详情：根据 `theme` 根容器加 `theme-classic` 或 `theme-showcase`：
    - classic：一行横排：主商品卡 + `+` 连接符 + 赠品卡（×N），下方价格与参与按钮
    - showcase：橱窗式卡片：赠品大卡突出（份数徽标「赠 × N」、赠品商品名/周期/配置摘要），主商品小卡，下方说明与参与按钮
  - 资质条件标签（实名/新用户/老用户/等级/限购剩余次数/协议）与活动说明
  - 协议区：`agreement_required` 时显示勾选框「我已阅读并同意《协议标题》」（链接打开协议弹窗展示正文、版本、哈希）+ 后端传 `agreement_accept:1, agreement_hash:agreement.hash`
  - 「立即参与」按钮：`can_buy=false` 时禁用并显示 `reason`（若 `reason` 对应存在待支付订单则高亮待支付条）；点击 → 确认 → `POST /mianyu_buy_gift/order/create` → 成功则打开支付弹窗；失败 `$message.error`（若返回 `exist_pending` 刷新页面数据）
  - 支付弹窗（`el-dialog`）：步骤 1 网关列表（`GET /gateway` → `data.list`，每项按钮/卡片显示 `title` + base64 `url` 图标；点击网关 → `POST /pay {id: orderId, gateway: item.name}`）；如返回 `data.html` → 在弹窗内 `v-html` 渲染并启动 2 秒轮询 `GET /pay/:id/status`（直到 `data.code==='Paid'` 或 5 分钟超时）；如返回 `code==='Paid'` 或无 html 直接成功；成功后显示成功态 + 刷新活动数据/「前往我的赠品」链接（`gifts.htm`）；弹窗取消/关闭只需关闭，不取消订单（订单保留待支付，可稍后「继续支付」）；提供「取消订单」按钮（`POST /mianyu_buy_gift/order/cancel`，需确认）
- `gifts.html`：`<el-main>` 内：
  - 标题「我的赠品」+ 说明条（续费续送规则说明：主商品每次续费成功，赠品自动续期一个原周期；单独续费赠品按原价）
  - 顶部唯一待支付主单卡片（有则显示：活动名、主商品、订单号、金额、剩余支付时间倒计时、继续支付（打同上支付弹窗）/取消订单（确认））
  - 关系卡片列表：每个 relation 一张卡：活动名标签、状态标签（履约中/已停止/已取消/待支付）、停止原因提示、主商品名、创建时间；内部按 delivery 列出赠品交付记录：每条 delivery 卡片：类型（首次赠送/续费续送）+ 状态标签 + 时间；`gift_hosts` 每个主机展示：商品名、主机名/ID、状态标签、到期时间、IP 列表（每行一个 IP + 单独复制按钮，复制成功提示；支持 `navigator.clipboard.writeText` 失败回退 `document.execCommand('copy')` 隐藏 textarea）；失败/待核验交付显示 last_error 提示与「如长时间未到账请联系客服」。
  - 空状态：无赠品时显示「暂无赠品记录」+ 前往活动页按钮（`activity.htm`）
  - 移动端响应式：`@media (max-width: 768px)` 卡片纵向堆叠、按钮通栏、IP 项换行、表格/横排改流式。
- 共享 JS `mbg_clientarea.js`：提供工厂 `window.MbgPage`，封装：`payModal` mixin/方法（openPay(orderId, amount)、loadGateways、doPay、pollStatus、clearTimer、cancelOrder、onPaid 回调）、`copyText(text)`、`statusLabel`、`formatTime(ts)`（0=长期/不限 显示）、`fetchActivityList()`、`fetchActivityDetail(id)`、`fetchGifts()`、`createOrder(payload)`；两个页面脚本在其 `window.onload` 包装中用 `Vue` 实例化并挂到 `.template` 上，按页面 `data-page="activity"|"gifts"` 选择组件配置（`asideMenu` / `topMenu` 组件注册方式读取参考 `assistant.html` 内联脚本后照搬，确保导航高亮与已有前台页面一致）。
- [ ] **Step 1:** 读参考 `assistant.html` 模板结构（外壳、Vue 注册与挂载、CSS 引入方式），按其模式写 `activity.html`、`gifts.html`、`mbg_clientarea.css`。
- [ ] **Step 2:** 写 `mbg_clientarea.js` 并 `node --check`。确保无跨页面依赖未定义变量；所有 AJAX 用 `Axios.get/post('/mianyu_buy_gift/...')` 或 `Axios.get('/gateway')` 等。
- [ ] **Step 3:** 静态审查模板：不出现 `{include}`、首部含 `</head><body>`、无直接输出未转义 HTML（除 `v-html` 用于网关 `html` 返回值，属原生支付页面 HTML，注明）。`node --check` JS；对模板内联脚本抽取语法检查（如用 node 简单提取 `<script>` 内容交给 `node --check`）。

---

### Task 10: 开源文档、批量静态验收与打包

**Files:**
- Create: `public/plugins/addon/mianyu_buy_gift/README.md`（安装、配置流程、功能说明、已知限制（含：0 元赠品单会走原生订单通知、插件整体停用后不续送、等级插件缺失说明、依赖原生 goods_iframe 配置获取）、目录结构、License）
- Create: `public/plugins/addon/mianyu_buy_gift/LICENSE`（Apache License 2.0 全文）
- Create: `public/plugins/addon/mianyu_buy_gift/docs/使用说明.md`（管理员/会员操作步骤）
- Modify: `public/plugins/addon/mianyu_buy_gift/docs/买赠插件设计文档.md`（若实现中与设计有偏差，回填修订；如删除 PayController 引用）

**Steps:**
- [ ] **Step 1:** 写 README.md / LICENSE / 使用说明.md；核对无真实凭据、无本机绝对路径（对三处文档做敏感串扫描，结果为空或仅文档示例占位）。
- [ ] **Step 2:** 全量 `php -l`：`find public/plugins/addon/mianyu_buy_gift -name "*.php" -print0 | xargs -0 -n1 php -l 2>&1 | grep -v "No syntax errors"`（期望无输出除 CLI 噪音行——噪音行形如 `Warning: PHP Startup`，故用 `grep -c "No syntax errors"` 对比文件数）。
- [ ] **Step 3:** `node --check` 所有 JS 文件；核对 lang 键完整性（node 脚本比对模板/JS 中 `lang.mbg_` 引用与 `zh-cn.js` 键集合）。
- [ ] **Step 4:** 零侵入核对：`find app config route public/clientarea public/admin public/plugins/addon -newer public/plugins/addon/mianyu_buy_gift/docs/买赠插件设计文档.md -type f | grep -v "public/plugins/addon/mianyu_buy_gift/"` 应为空（仅插件目录内新增文件）。
- [ ] **Step 5:** 主类钩子清单核对：`grep -n "public function" public/plugins/addon/mianyu_buy_gift/MianyuBuyGift.php` == install/uninstall/upgrade + 12 个钩子；`grep -n "mianyu_buy_gift" public/plugins/addon/mianyu_buy_gift/route.php` 路由前缀正确。
- [ ] **Step 6:** 打包：`cd public/plugins/addon && bsdtar -a -cf ../../../mianyu_buy_gift-1.0.0.zip mianyu_buy_gift`（确认 zip 结构根为 `mianyu_buy_gift/`，且不含临时文件；打包前清理不需要的文件）。
- [ ] **Step 7:** 向用户汇报完成情况与手工验收步骤（安装插件 → 配置活动 → 前台下单支付 → 检查赠品主机与续送 → 卸载保护验证），**并单独询问是否推送 GitHub `ojoti/mianyu_buy_gift`（公开 + Apache-2.0 + v1.0.0 Release zip）**。

---

## Self-Review（写计划后自查）

1. **Spec 覆盖**：§1 需求 6 大块 → 任务 1-10 覆盖；准入→Task2/8；续费续送→Task4/5；原生订单零元冲抵→Task3/5；安全对账→Task4/5；前后台体验→Task7/9；卸载保护→Task1；开源→Task10。
2. **占位符**：无 TBD/TODO；UI 类任务给出了字段/交互/文案键规范与参考文件引用。
3. **类型一致性**：`OrderLogic::afterOrderCreate`、`DeliveryLogic::onOrderPaid` 在 Task5 中补充定义并已在 Task5 Step1 说明；`ReconcileLogic::recoverPreview/recover` 别名 `RecoverLogic` 已在接口说明中统一为 `ReconcileLogic`；`taskRun` 返回值统一为 `'Finish'|'Failed'`（`pending_verify` 一律 `'Finish'`）。
