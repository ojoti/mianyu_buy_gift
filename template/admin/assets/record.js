(function (window) {
  var old_onload = window.onload;

  function normalizeRelation(row) {
    row.deliveries = row.deliveries || [];
    row.deliveries.forEach(function (d) {
      d._retrying = false;
      d._verifying = false;
      d.gift_hosts = d.gift_hosts || [];
      d.gift_hosts.forEach(function (h) {
        h.is_delete = parseInt(h.is_delete, 10) === 1 ? 1 : 0;
        h.ip_list = h.ip_list || [];
      });
    });
    if (row.main_host) {
      row.main_host.is_delete = parseInt(row.main_host.is_delete, 10) === 1 ? 1 : 0;
      row.main_host.ip_list = row.main_host.ip_list || [];
    }
    return row;
  }

  window.onload = function () {
    var el = document.getElementsByClassName('mbg-record')[0];
    if (!el) {
      if (typeof old_onload === 'function') old_onload();
      return;
    }
    var lang = Object.assign({}, window.lang || {}, window.plugin_lang || {});
    Vue.prototype.lang = lang;

    new Vue({
      el: el,
      data: function () {
        return {
          loading: false,
          stopping: false,
          previewing: false,
          recovering: false,
          list: [],
          count: 0,
          listSeq: 0,
          activities: [],
          params: {
            keywords: '',
            relation_status: '',
            delivery_status: '',
            type: '',
            activity_id: '',
            page: 1,
            limit: 20
          },
          columns: [
            { colKey: 'id', title: lang.mbg_col_relation, cell: 'relation', width: 120 },
            { colKey: 'client', title: lang.mbg_col_client, cell: 'client', width: 130 },
            { colKey: 'activity', title: lang.mbg_col_activity, cell: 'activity', width: 190 },
            { colKey: 'main_host', title: lang.mbg_col_main_host, cell: 'main_host', width: 190 },
            { colKey: 'deliveries', title: lang.mbg_col_deliveries, cell: 'deliveries', width: 380 },
            { colKey: 'status', title: lang.mbg_status, cell: 'status', width: 140 },
            { colKey: 'create_time', title: lang.mbg_col_time, cell: 'time', width: 150 }
          ],
          stopVisible: false,
          stopTarget: null,
          recoverVisible: false,
          recoverConfirmVisible: false,
          recoverOrderId: '',
          preview: null,
          selectedActivityId: 0,
          card: { visible: false, loading: false, data: null, style: {} },
          cardSeq: 0,
          cardHideTimer: null
        };
      },
      created: function () {
        this.getActivities();
        this.getList();
      },
      beforeDestroy: function () {
        this.cancelHideCard();
      },
      methods: {
        errorMessage: function (err) {
          return MbgUtil.errorMessage(err, lang.mbg_request_failed);
        },
        formatDateTime: function (ts, withTime) {
          return MbgUtil.formatDateTime(ts, withTime);
        },
        deliveryStatusTheme: function (status) {
          if (status === 'success') return 'success';
          if (status === 'failed') return 'danger';
          if (status === 'pending_verify') return 'warning';
          if (status === 'processing') return 'primary';
          return 'default';
        },
        relationStatusTheme: function (status) {
          if (status === 'fulfilling') return 'success';
          if (status === 'pending') return 'warning';
          if (status === 'stopped') return 'danger';
          return 'default';
        },
        canRetry: function (d) {
          return d.status === 'failed' || d.status === 'pending_verify' || d.status === 'waiting';
        },
        canVerify: function (d) {
          return d.status === 'pending_verify' || d.status === 'processing';
        },
        getActivities: function () {
          var self = this;
          Axios.get('/mianyu_buy_gift/activity', { params: { page: 1, limit: 200 } })
            .then(function (res) {
              var data = (res.data && res.data.data) || {};
              self.activities = data.list || [];
            })
            .catch(function () {
              self.activities = [];
            });
        },
        getList: function () {
          var self = this;
          var seq = ++self.listSeq;
          self.loading = true;
          Axios.get('/mianyu_buy_gift/record', {
            params: {
              keywords: self.params.keywords,
              relation_status: self.params.relation_status,
              delivery_status: self.params.delivery_status,
              type: self.params.type,
              activity_id: self.params.activity_id,
              page: self.params.page,
              limit: self.params.limit
            }
          })
            .then(function (res) {
              if (seq !== self.listSeq) return;
              var data = (res.data && res.data.data) || {};
              self.list = (data.list || []).map(normalizeRelation);
              self.count = parseInt(data.count, 10) || 0;
              if (!self.list.length && self.count > 0 && self.params.page > 1) {
                self.params.page = Math.max(1, Math.ceil(self.count / self.params.limit));
                self.getList();
              }
            })
            .catch(function (err) {
              if (seq !== self.listSeq) return;
              self.$message.error(self.errorMessage(err));
            })
            .then(function () {
              if (seq === self.listSeq) self.loading = false;
            });
        },
        search: function () {
          this.params.page = 1;
          this.getList();
        },
        resetSearch: function () {
          this.params.keywords = '';
          this.params.relation_status = '';
          this.params.delivery_status = '';
          this.params.type = '';
          this.params.activity_id = '';
          this.params.page = 1;
          this.getList();
        },
        onPageChange: function (info) {
          this.params.page = (info && info.current) || 1;
          this.getList();
        },
        doRetry: function (d) {
          var self = this;
          if (d._retrying) return;
          d._retrying = true;
          Axios.post('/mianyu_buy_gift/record/retry', { id: d.id })
            .then(function (res) {
              self.$message.success((res.data && res.data.msg) || lang.mbg_retry_success);
              self.getList();
            })
            .catch(function (err) {
              self.$message.error(self.errorMessage(err));
            })
            .then(function () {
              d._retrying = false;
            });
        },
        doVerify: function (d) {
          var self = this;
          if (d._verifying) return;
          d._verifying = true;
          Axios.post('/mianyu_buy_gift/record/verify', { id: d.id })
            .then(function (res) {
              self.$message.success((res.data && res.data.msg) || lang.mbg_verify_success);
              self.getList();
            })
            .catch(function (err) {
              self.$message.error(self.errorMessage(err));
            })
            .then(function () {
              d._verifying = false;
            });
        },
        openStop: function (row) {
          this.stopTarget = row;
          this.stopVisible = true;
        },
        closeStop: function () {
          this.stopVisible = false;
          this.stopTarget = null;
        },
        doStop: function () {
          var self = this;
          if (self.stopping || !self.stopTarget) return;
          self.stopping = true;
          Axios.post('/mianyu_buy_gift/record/stop', { relation_id: self.stopTarget.id })
            .then(function (res) {
              self.$message.success((res.data && res.data.msg) || lang.mbg_stop_success);
              self.closeStop();
              self.getList();
            })
            .catch(function (err) {
              self.$message.error(self.errorMessage(err));
            })
            .then(function () {
              self.stopping = false;
            });
        },
        openRecover: function () {
          this.recoverOrderId = '';
          this.preview = null;
          this.selectedActivityId = 0;
          this.recoverVisible = true;
        },
        closeRecover: function () {
          this.recoverVisible = false;
        },
        previewRecover: function () {
          var self = this;
          if (self.previewing) return;
          var orderId = parseInt(self.recoverOrderId, 10) || 0;
          if (orderId <= 0) {
            self.$message.warning(lang.mbg_recover_order_required);
            return;
          }
          self.previewing = true;
          Axios.post('/mianyu_buy_gift/record/recover_preview', { order_id: orderId })
            .then(function (res) {
              var data = (res.data && res.data.data) || null;
              self.preview = data;
              self.selectedActivityId = 0;
              if (data && data.candidates) {
                data.candidates.forEach(function (c) {
                  if (!self.selectedActivityId && c.in_window && c.qualification_diff && c.qualification_diff.passed) {
                    self.selectedActivityId = c.activity_id;
                  }
                });
              }
            })
            .catch(function (err) {
              self.preview = null;
              self.selectedActivityId = 0;
              self.$message.error(self.errorMessage(err) || lang.mbg_recover_preview_failed);
            })
            .then(function () {
              self.previewing = false;
            });
        },
        selectCandidate: function (c) {
          this.selectedActivityId = c.activity_id;
        },
        askRecover: function () {
          if (!this.preview) return;
          if (!this.selectedActivityId) {
            this.$message.warning(lang.mbg_recover_select_candidate);
            return;
          }
          this.recoverConfirmVisible = true;
        },
        closeRecoverConfirm: function () {
          this.recoverConfirmVisible = false;
        },
        doRecover: function () {
          var self = this;
          if (self.recovering || !self.preview || !self.selectedActivityId) return;
          self.recovering = true;
          Axios.post('/mianyu_buy_gift/record/recover', {
            order_id: self.preview.order.id,
            activity_id: self.selectedActivityId
          })
            .then(function (res) {
              self.$message.success((res.data && res.data.msg) || lang.mbg_recover_success);
              self.recoverConfirmVisible = false;
              self.recoverVisible = false;
              self.preview = null;
              self.selectedActivityId = 0;
              self.getList();
            })
            .catch(function (err) {
              self.$message.error(self.errorMessage(err));
            })
            .then(function () {
              self.recovering = false;
            });
        },
        showClientCard: function (clientId, event) {
          var self = this;
          var id = parseInt(clientId, 10) || 0;
          if (id <= 0) return;
          self.cancelHideCard();
          var rect = event.currentTarget.getBoundingClientRect();
          var left = Math.min(rect.left, window.innerWidth - 320);
          if (left < 8) left = 8;
          var top = rect.bottom + 8;
          if (top + 300 > window.innerHeight) top = Math.max(8, rect.top - 308);
          self.card.style = { left: left + 'px', top: top + 'px' };
          self.card.visible = true;
          if (self.card.data && parseInt(self.card.data.id, 10) === id) return;
          var seq = ++self.cardSeq;
          self.card.loading = true;
          self.card.data = null;
          Axios.get('/mianyu_buy_gift/record/client_card', { params: { client_id: id } })
            .then(function (res) {
              if (seq !== self.cardSeq) return;
              self.card.data = (res.data && res.data.data) || null;
            })
            .catch(function (err) {
              if (seq !== self.cardSeq) return;
              self.$message.error(self.errorMessage(err));
              self.card.visible = false;
            })
            .then(function () {
              if (seq === self.cardSeq) self.card.loading = false;
            });
        },
        hideClientCard: function () {
          var self = this;
          self.cancelHideCard();
          self.cardHideTimer = setTimeout(function () {
            self.card.visible = false;
          }, 200);
        },
        cancelHideCard: function () {
          if (this.cardHideTimer) {
            clearTimeout(this.cardHideTimer);
            this.cardHideTimer = null;
          }
        },
        closeClientCard: function () {
          this.cancelHideCard();
          this.card.visible = false;
        }
      }
    });
  };
})(window);
