/*!
 * 买一赠一（买赠）插件 - 会员中心脚本
 * 活动页 / 我的赠品页 / 支付弹窗 / 协议弹窗
 *
 * 说明：本脚本在会员中心 header 之后、footer 公共脚本之前加载，
 * 因此顶部只做定义，真正挂载 Vue 放到 window.onload（此时 Vue / ElementUI / Axios 均已就绪）。
 */
(function (window, document) {
  'use strict';

  var PLUGIN_NAME = 'MianyuBuyGift';
  var THEME_STORAGE_PREFIX = 'mbg_theme_';
  var PAY_COUNTDOWN_SECONDS = 300;
  var PAY_POLL_INTERVAL = 2000;

  /* ================= 基础工具 ================= */

  function pad2(n) {
    n = Number(n) || 0;
    return n < 10 ? '0' + n : String(n);
  }

  function toNumber(value, fallback) {
    var n = Number(value);
    return isFinite(n) ? n : fallback;
  }

  function formatDateTime(ts) {
    ts = toNumber(ts, 0);
    if (ts <= 0) {
      return '长期';
    }
    var d = new Date(ts * 1000);
    if (isNaN(d.getTime())) {
      return '长期';
    }
    return d.getFullYear() + '-' + pad2(d.getMonth() + 1) + '-' + pad2(d.getDate()) +
      ' ' + pad2(d.getHours()) + ':' + pad2(d.getMinutes()) + ':' + pad2(d.getSeconds());
  }

  function formatDateOrLong(ts) {
    ts = toNumber(ts, 0);
    if (ts <= 0) {
      return '长期';
    }
    var d = new Date(ts * 1000);
    if (isNaN(d.getTime())) {
      return '长期';
    }
    return d.getFullYear() + '-' + pad2(d.getMonth() + 1) + '-' + pad2(d.getDate());
  }

  function formatRemain(seconds) {
    seconds = Math.max(0, Math.floor(toNumber(seconds, 0)));
    var h = Math.floor(seconds / 3600);
    var m = Math.floor((seconds % 3600) / 60);
    var s = seconds % 60;
    return pad2(h) + ':' + pad2(m) + ':' + pad2(s);
  }

  function formatMoney(value) {
    return toNumber(value, 0).toFixed(2);
  }

  function currencyPrefix() {
    try {
      var raw = window.localStorage.getItem('common_set_before');
      if (raw) {
        var data = JSON.parse(raw);
        if (data && data.currency_prefix) {
          return String(data.currency_prefix);
        }
      }
    } catch (e) {
      // ignore
    }
    return '￥';
  }

  function assetUrl(name) {
    var base = '/clientarea/template/pc/default/';
    try {
      if (typeof url !== 'undefined' && url) {
        base = String(url);
      }
    } catch (e) {
      base = '/clientarea/template/pc/default/';
    }
    if (base.charAt(base.length - 1) !== '/') {
      base += '/';
    }
    return base + 'img/common/' + name;
  }

  function pluginBase() {
    var id = '';
    try {
      if (typeof getPluginId === 'function') {
        id = getPluginId(PLUGIN_NAME);
      }
    } catch (e) {
      id = '';
    }
    if (id !== undefined && id !== null && String(id) !== '') {
      return '/plugin/' + id + '/';
    }
    var path = window.location.pathname || '';
    if (/\/plugin\/[^\/]+\//.test(path)) {
      return path.replace(/[^\/]*$/, '');
    }
    return '/plugin/';
  }

  function activityUrl() {
    return pluginBase() + 'activity.htm';
  }

  function giftsUrl() {
    return pluginBase() + 'gifts.htm';
  }

  function errorMessage(err) {
    if (!err) {
      return '';
    }
    if (typeof err === 'string') {
      return err;
    }
    var body = err.data || (err.response && err.response.data) || null;
    if (body) {
      if (typeof body === 'string') {
        return body;
      }
      if (body.msg) {
        return String(body.msg);
      }
      if (body.message) {
        return String(body.message);
      }
    }
    if (err.msg) {
      return String(err.msg);
    }
    if (err.message) {
      return String(err.message);
    }
    return '';
  }

  function errorBody(err) {
    if (!err) {
      return null;
    }
    var body = err.data || (err.response && err.response.data) || null;
    return (body && typeof body === 'object') ? body : null;
  }

  function copyByTextarea(text) {
    var textarea = document.createElement('textarea');
    textarea.value = text;
    textarea.setAttribute('readonly', 'readonly');
    textarea.style.position = 'fixed';
    textarea.style.top = '-9999px';
    textarea.style.left = '-9999px';
    document.body.appendChild(textarea);
    textarea.select();
    textarea.setSelectionRange(0, textarea.value.length);
    var ok = false;
    try {
      ok = document.execCommand('copy');
    } catch (e) {
      ok = false;
    }
    document.body.removeChild(textarea);
    if (!ok) {
      throw new Error('copy failed');
    }
  }

  function copyText(text) {
    text = String(text === undefined || text === null ? '' : text);
    if (!text) {
      return Promise.reject(new Error('empty'));
    }
    if (window.navigator && window.navigator.clipboard && window.isSecureContext) {
      return window.navigator.clipboard.writeText(text).catch(function () {
        copyByTextarea(text);
      });
    }
    return new Promise(function (resolve, reject) {
      try {
        copyByTextarea(text);
        resolve();
      } catch (e) {
        reject(e);
      }
    });
  }

  function relTagClass(status) {
    if (status === 'fulfilling') {
      return 'is-success';
    }
    if (status === 'pending') {
      return 'is-warning';
    }
    if (status === 'stopped') {
      return 'is-danger';
    }
    return 'is-info';
  }

  function dlvTagClass(status) {
    if (status === 'success') {
      return 'is-success';
    }
    if (status === 'failed') {
      return 'is-danger';
    }
    if (status === 'pending_verify' || status === 'processing') {
      return 'is-warning';
    }
    return 'is-info';
  }

  function hostTagClass(status) {
    if (status === 'Active') {
      return 'is-success';
    }
    if (status === 'Suspended' || status === 'Pending' || status === 'Unpaid') {
      return 'is-warning';
    }
    if (status === 'Deleted' || status === 'Failed') {
      return 'is-danger';
    }
    return 'is-info';
  }

  function hideShellLoading() {
    var loading = document.getElementById('mainLoading');
    if (loading) {
      loading.style.display = 'none';
    }
    var root = document.getElementsByClassName('template')[0];
    if (root) {
      root.style.display = 'block';
    }
  }

  /* ================= 接口请求 ================= */

  function request(method, url, data) {
    var Axios = window.Axios;
    if (!Axios) {
      return Promise.reject(new Error('网络组件尚未就绪，请刷新页面重试'));
    }
    var config = { url: url, method: method };
    if (method === 'get') {
      if (data) {
        config.params = data;
      }
    } else {
      config.data = data || {};
    }
    return Axios(config).then(function (res) {
      return res.data;
    });
  }

  function fetchActivityList() {
    return request('get', '/mianyu_buy_gift/activity');
  }

  function fetchActivityDetail(id) {
    return request('get', '/mianyu_buy_gift/activity/' + Number(id));
  }

  function fetchGifts() {
    return request('get', '/mianyu_buy_gift/gifts');
  }

  function createOrder(payload) {
    return request('post', '/mianyu_buy_gift/order/create', payload);
  }

  function cancelOrder(orderId) {
    return request('post', '/mianyu_buy_gift/order/cancel', { order_id: Number(orderId) });
  }

  function fetchOrderStatus(orderId) {
    return request('get', '/mianyu_buy_gift/order/' + Number(orderId) + '/status');
  }

  function fetchGateways() {
    return request('get', '/gateway');
  }

  function fetchPayStatus(orderId) {
    return request('get', '/pay/' + Number(orderId) + '/status');
  }

  function startPay(orderId, gateway) {
    return request('post', '/pay', { id: Number(orderId), gateway: gateway });
  }

  function fetchBalance() {
    return request('get', '/account').then(function (body) {
      var data = (body && body.data) || {};
      var account = data.account || {};
      return toNumber(account.credit, 0);
    }).catch(function () {
      return 0;
    });
  }

  /* ================= 支付弹窗组件 ================= */

  // 安全说明：整个会员中心脚本仅支付弹窗的扫码步骤使用 v-html 渲染原生支付网关返回的 data.html
  // （如支付二维码 HTML），该内容来自系统原生 /pay 接口与已启用的官方网关插件，不是用户输入；
  // 其余页面输出一律使用 {{ }} 文本插值，模板中不直接输出未转义 HTML。
  var PAY_DIALOG_TEMPLATE = [
    '<el-dialog custom-class="mbg-pay-dialog" :visible.sync="visible" width="480px" :close-on-click-modal="false" :close-on-press-escape="false" append-to-body @close="handleClose" @closed="onDialogClosed">',
    '  <div slot="title" class="mbg-pay-title">',
    '    <span>{{ step === \'success\' ? \'支付结果\' : \'订单支付\' }}</span>',
    '    <span class="mbg-pay-order">订单号 #{{ orderId }}</span>',
    '  </div>',
    '  <div class="mbg-pay-body">',
    '    <div class="mbg-pay-amount" v-if="step !== \'success\'">',
    '      <span class="mbg-pay-amount-label">应付金额</span>',
    '      <span class="mbg-pay-amount-num">{{ currencyPrefix }}{{ formatMoney(amount) }}</span>',
    '    </div>',
    '    <template v-if="step === \'gateway\'">',
    '      <div class="mbg-pay-tip">请选择支付方式完成支付。支付成功后赠品将自动开通；未支付订单可在「我的赠品」中继续支付。</div>',
    '      <div class="mbg-pay-loading" v-if="gatewayLoading"><i class="el-icon-loading"></i> 正在加载支付方式...</div>',
    '      <div class="mbg-pay-empty" v-else-if="!gateways.length">',
    '        <p>暂无可用支付方式</p>',
    '        <el-button size="small" @click="loadGateways">重新获取</el-button>',
    '      </div>',
    '      <div class="mbg-pay-methods" v-else>',
    '        <div class="mbg-pay-method" v-for="item in gateways" :key="item.name" :class="{\'active\': selected === item.name}" @click="selected = item.name">',
    '          <img class="mbg-pay-method-icon" :src="item.url" :alt="item.title" v-if="item.url">',
    '          <span class="mbg-pay-method-name">{{ item.title }}</span>',
    '          <i class="el-icon-success mbg-pay-method-check" v-if="selected === item.name"></i>',
    '        </div>',
    '      </div>',
    '    </template>',
    '    <template v-else-if="step === \'scan\'">',
    '      <div class="mbg-pay-tip">请使用对应 App 扫码或按页面提示完成支付，支付完成后状态会自动更新。</div>',
    '      <div class="mbg-pay-qr" v-html="payHtml"></div>',
    '      <div class="mbg-pay-countdown" v-if="remainSeconds > 0">二维码有效期剩余 <span>{{ formatRemain(remainSeconds) }}</span></div>',
    '    </template>',
    '    <div class="mbg-pay-success" v-else>',
    '      <i class="el-icon-success"></i>',
    '      <div class="mbg-pay-success-title">支付成功</div>',
    '      <div class="mbg-pay-success-sub">{{ paidMsg }}</div>',
    '    </div>',
    '    <div class="mbg-pay-error" v-if="errorMsg">',
    '      <i class="el-icon-warning-outline"></i>',
    '      <span>{{ errorMsg }}</span>',
    '    </div>',
    '  </div>',
    '  <div slot="footer" class="mbg-pay-footer">',
    '    <template v-if="step === \'gateway\'">',
    '      <el-button type="text" class="mbg-pay-cancel-order" @click="cancelCurrentOrder">取消订单</el-button>',
    '      <el-button @click="laterPay">稍后支付</el-button>',
    '      <el-button type="primary" :loading="paying" :disabled="!selected || gatewayLoading" @click="doPay">立即支付</el-button>',
    '    </template>',
    '    <template v-else-if="step === \'scan\'">',
    '      <el-button @click="laterPay">稍后支付</el-button>',
    '      <el-button type="primary" @click="restartGateway">重新选择支付方式</el-button>',
    '    </template>',
    '    <template v-else>',
    '      <el-button @click="visible = false">完成</el-button>',
    '      <el-button type="primary" @click="goGifts">前往我的赠品</el-button>',
    '    </template>',
    '  </div>',
    '</el-dialog>'
  ].join('\n');

  var PayDialog = {
    name: 'MbgPayDialog',
    template: PAY_DIALOG_TEMPLATE,
    props: {
      currencyPrefix: {
        type: String,
        default: '￥'
      }
    },
    data: function () {
      return {
        visible: false,
        orderId: 0,
        amount: 0,
        step: 'gateway',
        gateways: [],
        selected: '',
        gatewayLoading: false,
        paying: false,
        payHtml: '',
        paidMsg: '',
        errorMsg: '',
        remainSeconds: 0
      };
    },
    created: function () {
      this._statusTimer = null;
      this._countdownTimer = null;
      this._openToken = 0;
    },
    beforeDestroy: function () {
      this.clearTimer();
    },
    methods: {
      formatMoney: formatMoney,
      formatRemain: formatRemain,

      clearPollTimer: function () {
        if (this._statusTimer) {
          window.clearInterval(this._statusTimer);
          this._statusTimer = null;
        }
      },

      clearCountdownTimer: function () {
        if (this._countdownTimer) {
          window.clearInterval(this._countdownTimer);
          this._countdownTimer = null;
        }
      },

      clearTimer: function () {
        this.clearPollTimer();
        this.clearCountdownTimer();
      },

      open: function (orderId, amount) {
        var self = this;
        self.clearTimer();
        self._openToken = (self._openToken || 0) + 1;
        var token = self._openToken;
        self.orderId = Number(orderId) || 0;
        self.amount = toNumber(amount, 0);
        self.step = 'gateway';
        self.gateways = [];
        self.selected = '';
        self.gatewayLoading = true;
        self.paying = false;
        self.payHtml = '';
        self.paidMsg = '';
        self.errorMsg = '';
        self.remainSeconds = 0;
        self.visible = true;
        fetchOrderStatus(self.orderId).then(function (body) {
          if (token !== self._openToken) {
            return;
          }
          var data = (body && body.data) || {};
          if (data.order_status === 'Paid') {
            self.handlePaid('订单已支付，赠品将自动开通。');
            return;
          }
          if (data.order_status === 'Cancelled') {
            self.gatewayLoading = false;
            self.errorMsg = '该订单已取消，请关闭弹窗后刷新页面重新下单。';
            return;
          }
          self.loadGateways();
        }).catch(function (err) {
          if (token !== self._openToken) {
            return;
          }
          self.errorMsg = errorMessage(err);
          self.loadGateways();
        });
      },

      loadGateways: function () {
        var self = this;
        var token = self._openToken;
        self.gatewayLoading = true;
        self.errorMsg = '';
        Promise.all([fetchGateways(), fetchBalance()]).then(function (results) {
          if (token !== self._openToken) {
            return;
          }
          var body = results[0] || {};
          var balance = toNumber(results[1], 0);
          var raw = (body && body.data && body.data.list) || [];
          var list = [];
          for (var i = 0; i < raw.length; i++) {
            list.push(raw[i]);
          }
          if (balance > 0 && Math.round(balance * 100) >= Math.round(self.amount * 100)) {
            list.unshift({
              id: 'credit',
              name: 'credit',
              title: '余额支付',
              url: assetUrl('credit-icon.svg')
            });
          }
          self.gateways = list;
          var stillValid = false;
          for (var j = 0; j < list.length; j++) {
            if (list[j].name === self.selected) {
              stillValid = true;
              break;
            }
          }
          if (!stillValid) {
            self.selected = list.length ? list[0].name : '';
          }
          self.gatewayLoading = false;
        }).catch(function (err) {
          if (token !== self._openToken) {
            return;
          }
          self.gateways = [];
          self.selected = '';
          self.gatewayLoading = false;
          self.errorMsg = errorMessage(err) || '支付方式加载失败，请点击重新获取。';
        });
      },

      doPay: function () {
        var self = this;
        if (!self.selected || self.paying) {
          return;
        }
        var token = self._openToken;
        self.paying = true;
        self.errorMsg = '';
        startPay(self.orderId, self.selected).then(function (body) {
          if (token !== self._openToken) {
            return;
          }
          self.paying = false;
          if (body && body.code === 'Paid') {
            self.handlePaid('支付成功，赠品将自动开通。');
            return;
          }
          var html = body && body.data && body.data.html;
          if (html) {
            self.payHtml = html;
            self.step = 'scan';
            self.startCountdown();
            self.pollStatus();
            return;
          }
          self.errorMsg = (body && body.msg) || '支付发起失败，请重试。';
        }).catch(function (err) {
          if (token !== self._openToken) {
            return;
          }
          self.paying = false;
          self.errorMsg = errorMessage(err) || '支付发起失败，请重试。';
        });
      },

      pollStatus: function () {
        var self = this;
        var token = self._openToken;
        self.clearPollTimer();
        self._statusTimer = window.setInterval(function () {
          fetchPayStatus(self.orderId).then(function (body) {
            if (token !== self._openToken) {
              self.clearPollTimer();
              return;
            }
            if (body && body.code === 'Paid') {
              self.handlePaid('支付成功，赠品将自动开通。');
            }
          }).catch(function (err) {
            if (token !== self._openToken) {
              self.clearPollTimer();
              return;
            }
            var data = errorBody(err);
            if (data && Number(data.status) === 400) {
              self.clearPollTimer();
              self.step = 'gateway';
              self.payHtml = '';
              self.errorMsg = data.msg || '支付状态查询失败，请重新选择支付方式。';
            }
          });
        }, PAY_POLL_INTERVAL);
      },

      startCountdown: function () {
        var self = this;
        var token = self._openToken;
        self.clearCountdownTimer();
        self.remainSeconds = PAY_COUNTDOWN_SECONDS;
        self._countdownTimer = window.setInterval(function () {
          if (token !== self._openToken) {
            self.clearCountdownTimer();
            return;
          }
          if (self.remainSeconds > 0) {
            self.remainSeconds -= 1;
          }
          if (self.remainSeconds <= 0) {
            self.clearTimer();
            fetchOrderStatus(self.orderId).then(function (body) {
              if (token !== self._openToken) {
                return;
              }
              var data = (body && body.data) || {};
              if (data.order_status === 'Paid') {
                self.handlePaid('支付成功，赠品将自动开通。');
                return;
              }
              self.step = 'gateway';
              self.payHtml = '';
              self.errorMsg = '支付二维码已过期，请重新选择支付方式后再次支付。';
            }).catch(function () {
              if (token !== self._openToken) {
                return;
              }
              self.step = 'gateway';
              self.payHtml = '';
              self.errorMsg = '支付二维码已过期，请重新选择支付方式后再次支付。';
            });
          }
        }, 1000);
      },

      restartGateway: function () {
        this.clearTimer();
        this.payHtml = '';
        this.step = 'gateway';
        this.errorMsg = '';
        if (!this.gateways.length) {
          this.loadGateways();
        }
      },

      handlePaid: function (msg) {
        this.clearTimer();
        this.paidMsg = msg || '支付成功';
        this.step = 'success';
        this.errorMsg = '';
        try {
          this.$message.success('支付成功');
        } catch (e) {
          // ignore
        }
        this.$emit('paid', this.orderId);
      },

      laterPay: function () {
        this.clearTimer();
        this.visible = false;
      },

      handleClose: function () {
        this.clearTimer();
      },

      onDialogClosed: function () {
        this.clearTimer();
        this.paying = false;
        this.payHtml = '';
        this.paidMsg = '';
        this.errorMsg = '';
        this.remainSeconds = 0;
      },

      goGifts: function () {
        this.clearTimer();
        this.visible = false;
        window.location.href = giftsUrl();
      },

      cancelCurrentOrder: function () {
        var self = this;
        if (!self.orderId) {
          return;
        }
        self.$confirm('取消后该待支付订单将关闭，已锁定的活动资格会释放，确认取消吗？', '取消订单', {
          confirmButtonText: '确定取消',
          cancelButtonText: '再想想',
          type: 'warning'
        }).then(function () {
          cancelOrder(self.orderId).then(function () {
            self.clearTimer();
            self.$message.success('订单已取消');
            self.visible = false;
            self.$emit('cancelled', self.orderId);
          }).catch(function (err) {
            self.$message.error(errorMessage(err) || '取消订单失败，请稍后重试');
          });
        }).catch(function () {
          // 用户关闭确认框
        });
      }
    }
  };

  /* ================= 公共 mixin ================= */

  var shellMixin = {
    mounted: function () {
      hideShellLoading();
    },
    updated: function () {
      hideShellLoading();
    }
  };

  var helpersMixin = {
    methods: {
      formatTime: formatDateTime,
      formatDate: formatDateOrLong,
      formatRemain: formatRemain,
      formatMoney: formatMoney
    }
  };

  var pendingMixin = {
    data: function () {
      return {
        pendingOrder: null,
        pendingRemain: 0
      };
    },
    computed: {
      hasCountdown: function () {
        return !!(this.pendingOrder && Number(this.pendingOrder.unpaid_timeout) > 0);
      }
    },
    created: function () {
      this._pendingTimer = null;
    },
    beforeDestroy: function () {
      this.clearPendingTimer();
    },
    methods: {
      syncPending: function (pending) {
        this.clearPendingTimer();
        if (!pending || !pending.order_id) {
          this.pendingOrder = null;
          this.pendingRemain = 0;
          return;
        }
        this.pendingOrder = pending;
        var timeout = Number(pending.unpaid_timeout || 0);
        this.pendingRemain = timeout > 0 ? Math.max(0, Math.floor(Number(pending.remain_pay_time || 0))) : 0;
        if (timeout > 0 && this.pendingRemain > 0) {
          this.startPendingTimer();
        }
      },
      startPendingTimer: function () {
        var self = this;
        self._pendingTimer = window.setInterval(function () {
          if (self.pendingRemain > 0) {
            self.pendingRemain -= 1;
          }
          if (self.pendingRemain <= 0) {
            self.clearPendingTimer();
            if (typeof self.onPendingExpired === 'function') {
              self.onPendingExpired();
            }
          }
        }, 1000);
      },
      clearPendingTimer: function () {
        if (this._pendingTimer) {
          window.clearInterval(this._pendingTimer);
          this._pendingTimer = null;
        }
      }
    }
  };

  var orderActionsMixin = {
    methods: {
      confirmCancelOrder: function (orderId) {
        var self = this;
        if (!orderId) {
          return;
        }
        self.$confirm('取消后该待支付订单将关闭，已锁定的活动资格会释放，确认取消吗？', '取消订单', {
          confirmButtonText: '确定取消',
          cancelButtonText: '再想想',
          type: 'warning'
        }).then(function () {
          return cancelOrder(orderId).then(function () {
            self.$message.success('订单已取消');
            if (typeof self.afterOrderCancelled === 'function') {
              self.afterOrderCancelled();
            }
          }).catch(function (err) {
            self.$message.error(errorMessage(err) || '取消订单失败，请稍后重试');
          });
        }).catch(function () {
          // 用户关闭确认框
        });
      }
    }
  };

  /* ================= 活动页 ================= */

  var ActivityPage = {
    data: function () {
      return {
        loading: true,
        loadError: '',
        activities: [],
        pageThemeDefault: 'classic',
        current: null,
        agreement: {
          required: false,
          title: '',
          content: '',
          hash: '',
          version: ''
        },
        agreed: false,
        theme: 'classic',
        agreementVisible: false,
        submitting: false,
        currencyPrefix: currencyPrefix()
      };
    },
    computed: {
      qualificationTags: function () {
        var current = this.current;
        if (!current) {
          return [];
        }
        var q = current.qualification || {};
        var tags = [];
        if (Number(q.require_certification || 0) === 1) {
          tags.push('需完成实名认证');
        }
        if (q.client_type === 'new') {
          tags.push('限新用户参与');
        } else if (q.client_type === 'old') {
          tags.push('限老用户参与');
        } else {
          tags.push('所有用户可参与');
        }
        if (q.client_level_mode === 'include') {
          tags.push('指定会员等级可参与');
        } else if (q.client_level_mode === 'exclude') {
          tags.push('部分会员等级不可参与');
        }
        var limit = Number(q.limit_per_client || 0);
        if (limit > 0) {
          var text = '每人限购 ' + limit + ' 次（已参与 ' + Number(current.used_limit || 0) + ' 次';
          if (current.remain_limit !== null && current.remain_limit !== undefined) {
            text += '，剩余 ' + Number(current.remain_limit || 0) + ' 次';
          }
          text += '）';
          tags.push(text);
        } else {
          tags.push('不限购次数');
        }
        if (Number(q.agreement_required || 0) === 1 || this.agreement.required) {
          tags.push('需同意服务协议');
        }
        return tags;
      },
      timeRangeText: function () {
        var current = this.current;
        if (!current) {
          return '';
        }
        var start = Number(current.start_time || 0) > 0 ? formatDateTime(current.start_time) : '即日起';
        var end = Number(current.end_time || 0) > 0 ? formatDateTime(current.end_time) : '长期有效';
        return start + ' 至 ' + end;
      },
      canJoin: function () {
        return !!(this.current && this.current.can_buy);
      },
      isNotLogin: function () {
        return !!(this.current && this.current.reason_code === 'not_login');
      },
      pendingHighlight: function () {
        return !!(this.current && this.current.reason_code === 'exist_pending');
      },
      joinButtonText: function () {
        if (this.isNotLogin) {
          return '登录后参与';
        }
        var current = this.current;
        if (!current) {
          return '立即参与';
        }
        var code = current.reason_code || '';
        if (code === 'exist_pending') {
          return '有待支付订单';
        }
        if (code === 'limit_reached') {
          return '已达限购次数';
        }
        if (!current.can_buy) {
          return '暂不可参与';
        }
        return current.joined ? '再次参与' : '立即参与';
      }
    },
    created: function () {
      this._initialId = 0;
      this._detailToken = 0;
      try {
        var match = /[?&]id=(\d+)/.exec(window.location.search || '');
        if (match) {
          this._initialId = Number(match[1]) || 0;
        }
      } catch (e) {
        this._initialId = 0;
      }
      this.loadAll(false);
    },
    methods: {
      loadAll: function (silent) {
        var self = this;
        if (!silent) {
          self.loading = true;
        }
        self.loadError = '';
        return fetchActivityList().then(function (body) {
          var data = (body && body.data) || {};
          var list = data.list && typeof data.list.length === 'number' ? data.list : [];
          self.activities = list;
          self.pageThemeDefault = data.theme_default === 'showcase' ? 'showcase' : 'classic';
          if (!list.length) {
            self.current = null;
            self.loading = false;
            self.syncPending(null);
            return;
          }
          var has = function (id) {
            for (var i = 0; i < list.length; i++) {
              if (Number(list[i].id) === Number(id)) {
                return true;
              }
            }
            return false;
          };
          var wanted = 0;
          if (self._initialId) {
            wanted = self._initialId;
            self._initialId = 0;
          } else if (self.current && self.current.id) {
            wanted = self.current.id;
          }
          if (!wanted || !has(wanted)) {
            wanted = list[0].id;
          }
          self.selectActivity(wanted, false);
          self.loading = false;
        }).catch(function (err) {
          self.loading = false;
          if (!silent) {
            self.loadError = errorMessage(err) || '活动加载失败，请稍后重试';
          }
        });
      },

      selectActivity: function (id, force) {
        var self = this;
        id = Number(id) || 0;
        if (!id) {
          return;
        }
        if (!force && self.current && Number(self.current.id) === id) {
          return;
        }
        self.agreed = false;
        self.agreementVisible = false;
        self.syncPendingFromList(id);
        self.applyTheme(id, null);
        self._detailToken = (self._detailToken || 0) + 1;
        var token = self._detailToken;
        fetchActivityDetail(id).then(function (body) {
          if (token !== self._detailToken) {
            return;
          }
          var item = (body && body.data) || null;
          if (!item) {
            return;
          }
          self.current = item;
          var ag = item.agreement || {};
          self.agreement = {
            required: !!ag.required,
            title: ag.title || '服务协议',
            content: ag.content || '',
            hash: ag.hash || '',
            version: ag.version || ''
          };
          self.applyTheme(item.id, item.theme_default);
          self.syncPending(item.pending_order || null);
        }).catch(function (err) {
          if (token !== self._detailToken) {
            return;
          }
          self.$message.error(errorMessage(err) || '活动详情加载失败');
        });
      },

      applyTheme: function (activityId, activityDefault) {
        var saved = '';
        try {
          saved = window.localStorage.getItem(THEME_STORAGE_PREFIX + activityId) || '';
        } catch (e) {
          saved = '';
        }
        var theme = 'classic';
        if (saved === 'classic' || saved === 'showcase') {
          theme = saved;
        } else if (activityDefault === 'classic' || activityDefault === 'showcase') {
          theme = activityDefault;
        } else if (this.pageThemeDefault === 'showcase') {
          theme = 'showcase';
        }
        this.theme = theme;
      },

      onThemeChange: function (val) {
        var id = this.current ? this.current.id : 0;
        if (!id) {
          return;
        }
        try {
          window.localStorage.setItem(THEME_STORAGE_PREFIX + id, val);
        } catch (e) {
          // ignore
        }
      },

      syncPendingFromList: function (activityId) {
        var list = this.activities || [];
        var pending = null;
        var i;
        for (i = 0; i < list.length; i++) {
          if (Number(list[i].id) === Number(activityId) && list[i].pending_order) {
            pending = list[i].pending_order;
            break;
          }
        }
        if (!pending) {
          for (i = 0; i < list.length; i++) {
            if (list[i].pending_order) {
              pending = list[i].pending_order;
              break;
            }
          }
        }
        this.syncPending(pending);
      },

      continuePay: function () {
        if (!this.pendingOrder || !this.$refs.payDialog) {
          return;
        }
        this.$refs.payDialog.open(this.pendingOrder.order_id, this.pendingOrder.amount);
      },

      cancelPending: function () {
        if (!this.pendingOrder) {
          return;
        }
        this.confirmCancelOrder(this.pendingOrder.order_id);
      },

      goLogin: function () {
        window.location.href = '/login.htm';
      },

      goGifts: function () {
        window.location.href = giftsUrl();
      },

      agreeAndClose: function () {
        this.agreed = true;
        this.agreementVisible = false;
      },

      handleJoin: function () {
        var self = this;
        if (self.submitting || !self.current) {
          return;
        }
        if (self.isNotLogin) {
          self.goLogin();
          return;
        }
        if (!self.canJoin) {
          self.$message.warning(self.current.reason || '当前暂不可参与该活动');
          return;
        }
        if (self.agreement.required && !self.agreed) {
          self.$message.warning('请先阅读并同意《' + (self.agreement.title || '服务协议') + '》');
          return;
        }
        self.$confirm('确认参与「' + self.current.name + '」活动并创建订单吗？', '确认参与', {
          confirmButtonText: '确认参与',
          cancelButtonText: '取消',
          type: 'info'
        }).then(function () {
          self.submitJoin();
        }).catch(function () {
          // 用户取消
        });
      },

      submitJoin: function () {
        var self = this;
        if (self.submitting || !self.current) {
          return;
        }
        self.submitting = true;
        var payload = {
          activity_id: Number(self.current.id),
          agreement_accept: (self.agreement.required && self.agreed) ? 1 : 0,
          agreement_hash: self.agreement.hash || ''
        };
        createOrder(payload).then(function (body) {
          self.submitting = false;
          var data = (body && body.data) || {};
          if (!data.order_id) {
            self.$message.error('订单创建失败，请稍后重试');
            return;
          }
          self.$message.success('订单创建成功，请在有效期内完成支付');
          self.loadAll(true);
          if (self.$refs.payDialog) {
            self.$refs.payDialog.open(data.order_id, data.amount);
          }
        }).catch(function (err) {
          self.submitting = false;
          var errData = errorBody(err);
          var code = errData && errData.data && errData.data.code;
          if (code === 'exist_pending') {
            self.$message.warning(errorMessage(err) || '您有该活动的待支付订单，请先完成支付或取消订单');
            self.loadAll(true);
            return;
          }
          if (code === 'not_login') {
            self.goLogin();
            return;
          }
          self.$message.error(errorMessage(err) || '订单创建失败，请稍后重试');
          if (code === 'agreement_changed' || code === 'activity_unavailable') {
            self.loadAll(true);
          }
        });
      },

      onPaid: function () {
        this.loadAll(true);
      },

      onOrderCancelled: function () {
        this.loadAll(true);
      },

      afterOrderCancelled: function () {
        this.loadAll(true);
      },

      onPendingExpired: function () {
        this.loadAll(true);
      }
    }
  };

  /* ================= 我的赠品页 ================= */

  var GiftsPage = {
    data: function () {
      return {
        loading: true,
        loadError: '',
        relations: [],
        currencyPrefix: currencyPrefix()
      };
    },
    computed: {
      isEmpty: function () {
        return !this.pendingOrder && this.relations.length === 0;
      }
    },
    created: function () {
      this.loadData(false);
    },
    methods: {
      loadData: function (silent) {
        var self = this;
        if (!silent) {
          self.loading = true;
        }
        self.loadError = '';
        return fetchGifts().then(function (body) {
          var data = (body && body.data) || {};
          self.relations = data.relations && typeof data.relations.length === 'number' ? data.relations : [];
          self.syncPending(data.pending_order || null);
          self.loading = false;
        }).catch(function (err) {
          self.loading = false;
          if (!silent) {
            self.loadError = errorMessage(err) || '赠品记录加载失败，请稍后重试';
          }
        });
      },

      copyIp: function (ip) {
        var self = this;
        copyText(ip).then(function () {
          self.$message.success('IP 已复制：' + ip);
        }).catch(function () {
          self.$message.error('复制失败，请手动选择复制');
        });
      },

      relTagClass: relTagClass,
      dlvTagClass: dlvTagClass,
      hostTagClass: hostTagClass,

      continuePay: function () {
        if (!this.pendingOrder || !this.$refs.payDialog) {
          return;
        }
        this.$refs.payDialog.open(this.pendingOrder.order_id, this.pendingOrder.amount);
      },

      cancelPending: function () {
        if (!this.pendingOrder) {
          return;
        }
        this.confirmCancelOrder(this.pendingOrder.order_id);
      },

      goActivity: function () {
        window.location.href = activityUrl();
      },

      onPaid: function () {
        this.loadData(true);
      },

      onOrderCancelled: function () {
        this.loadData(true);
      },

      afterOrderCancelled: function () {
        this.loadData(true);
      },

      onPendingExpired: function () {
        this.loadData(true);
      }
    }
  };

  /* ================= 挂载 ================= */

  function mountPage() {
    if (window.__mbgPageMounted) {
      return;
    }
    var root = document.getElementsByClassName('template')[0];
    if (!root || !window.Vue) {
      hideShellLoading();
      return;
    }
    var page = root.getAttribute('data-page') || 'activity';
    var source = page === 'gifts' ? GiftsPage : ActivityPage;
    var options = {};
    for (var key in source) {
      if (Object.prototype.hasOwnProperty.call(source, key)) {
        options[key] = source[key];
      }
    }
    options.mixins = [shellMixin, pendingMixin, helpersMixin, orderActionsMixin];
    var components = { 'mbg-pay-dialog': PayDialog };
    try {
      if (typeof asideMenu !== 'undefined') {
        components['aside-menu'] = asideMenu;
      }
    } catch (e) {
      // ignore
    }
    try {
      if (typeof topMenu !== 'undefined') {
        components['top-menu'] = topMenu;
      }
    } catch (e2) {
      // ignore
    }
    options.components = components;
    window.__mbgPageMounted = true;
    try {
      if (window.lang) {
        window.Vue.prototype.lang = window.lang;
      }
      new window.Vue(options).$mount(root);
    } catch (err) {
      window.__mbgPageMounted = false;
      hideShellLoading();
      if (window.console && console.error) {
        console.error('[mianyu_buy_gift] mount failed', err);
      }
    }
  }

  /* ================= 对外导出 ================= */

  window.MbgPage = {
    activityUrl: activityUrl,
    giftsUrl: giftsUrl,
    currencyPrefix: currencyPrefix,
    assetUrl: assetUrl,
    errorMessage: errorMessage,
    copyText: copyText,
    formatDateTime: formatDateTime,
    formatDateOrLong: formatDateOrLong,
    formatRemain: formatRemain,
    formatMoney: formatMoney,
    relTagClass: relTagClass,
    dlvTagClass: dlvTagClass,
    hostTagClass: hostTagClass,
    fetchActivityList: fetchActivityList,
    fetchActivityDetail: fetchActivityDetail,
    fetchGifts: fetchGifts,
    createOrder: createOrder,
    cancelOrder: cancelOrder,
    fetchOrderStatus: fetchOrderStatus,
    fetchGateways: fetchGateways,
    fetchPayStatus: fetchPayStatus,
    startPay: startPay,
    fetchBalance: fetchBalance,
    PayDialog: PayDialog
  };

  if (document.readyState === 'complete') {
    mountPage();
  } else {
    var oldOnload = window.onload;
    window.onload = function (event) {
      mountPage();
      if (typeof oldOnload === 'function') {
        try {
          oldOnload.call(window, event);
        } catch (e) {
          // ignore
        }
      }
    };
  }
})(window, document);
