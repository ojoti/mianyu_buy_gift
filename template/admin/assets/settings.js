(function (window) {
  var old_onload = window.onload;

  var resultKeys = [
    ['verified', 'mbg_reconcile_verified'],
    ['requeued', 'mbg_reconcile_requeued'],
    ['first_deliveries', 'mbg_reconcile_first_deliveries'],
    ['renew_deliveries', 'mbg_reconcile_renew_deliveries'],
    ['waiting_requeued', 'mbg_reconcile_waiting_requeued'],
    ['failed_retried', 'mbg_reconcile_failed_retried'],
    ['recovered_candidates', 'mbg_reconcile_recovered_candidates']
  ];

  window.onload = function () {
    var el = document.getElementsByClassName('mbg-settings')[0];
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
          saving: false,
          reconciling: false,
          fields: [],
          reconcileResult: null
        };
      },
      computed: {
        resultList: function () {
          var self = this;
          if (!self.reconcileResult) return [];
          return resultKeys.map(function (item) {
            return {
              key: item[0],
              label: lang[item[1]] || item[0],
              value: parseInt(self.reconcileResult[item[0]], 10) || 0
            };
          });
        }
      },
      created: function () {
        this.getSettings();
      },
      methods: {
        errorMessage: function (err) {
          return MbgUtil.errorMessage(err, lang.mbg_request_failed);
        },
        getSettings: function () {
          var self = this;
          self.loading = true;
          Axios.get('/mianyu_buy_gift/setting')
            .then(function (res) {
              var data = (res.data && res.data.data) || {};
              self.fields = (data.fields || []).map(function (field) {
                return {
                  name: field.name,
                  title: field.title,
                  type: field.type,
                  value: String(field.value == null ? '' : field.value),
                  options: field.options || [],
                  tip: field.tip || ''
                };
              });
            })
            .catch(function (err) {
              self.$message.error(self.errorMessage(err));
            })
            .then(function () {
              self.loading = false;
            });
        },
        saveSettings: function () {
          var self = this;
          if (self.saving) return;
          var payload = {};
          self.fields.forEach(function (field) {
            payload[field.name] = String(field.value == null ? '' : field.value);
          });
          self.saving = true;
          Axios.post('/mianyu_buy_gift/setting', payload)
            .then(function (res) {
              var data = (res.data && res.data.data) || {};
              if (data.settings) {
                self.fields.forEach(function (field) {
                  if (data.settings[field.name] !== undefined) {
                    field.value = String(data.settings[field.name]);
                  }
                });
              }
              self.$message.success((res.data && res.data.msg) || lang.mbg_settings_saved);
            })
            .catch(function (err) {
              self.$message.error(self.errorMessage(err));
            })
            .then(function () {
              self.saving = false;
            });
        },
        runReconcile: function () {
          var self = this;
          if (self.reconciling) return;
          self.reconciling = true;
          Axios.post('/mianyu_buy_gift/setting/reconcile', {})
            .then(function (res) {
              self.reconcileResult = (res.data && res.data.data) || {};
              self.$message.success((res.data && res.data.msg) || lang.mbg_reconcile_done);
            })
            .catch(function (err) {
              self.$message.error(self.errorMessage(err));
            })
            .then(function () {
              self.reconciling = false;
            });
        }
      }
    });
  };
})(window);
