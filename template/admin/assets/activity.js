(function (window) {
  var old_onload = window.onload;

  function blankSide() {
    return {
      product_id: null,
      product_name: '',
      billing_cycle: '',
      cycle_name: '',
      config_options: null,
      config_summary: '',
      price_snapshot: 0
    };
  }

  function blankForm() {
    return {
      id: 0,
      name: '',
      description: '',
      status: 1,
      theme_default: 'classic',
      start_time: '',
      end_time: '',
      copies: 1,
      require_certification: 0,
      client_type: 'all',
      client_level_mode: 'all',
      client_level_ids: [],
      limit_per_client: 0,
      agreement_required: 0,
      agreement_title: '',
      agreement_content: '',
      sort_order: 0,
      main: blankSide(),
      gift: blankSide()
    };
  }

  function sideFromDetail(side) {
    var result = blankSide();
    if (!side) return result;
    result.product_id = parseInt(side.product_id, 10) || null;
    result.product_name = side.product_name || '';
    result.billing_cycle = side.billing_cycle || '';
    result.cycle_name = side.cycle_name || '';
    result.config_options = side.config_options && typeof side.config_options === 'object' ? side.config_options : null;
    result.config_summary = side.config_summary || '';
    result.price_snapshot = parseFloat(side.price_snapshot) || 0;
    return result;
  }

  function parseIdList(value) {
    var result = [];
    String(value == null ? '' : value).split(',').forEach(function (part) {
      var n = parseInt(part, 10);
      if (n > 0 && result.indexOf(n) === -1) result.push(n);
    });
    return result;
  }

  window.onload = function () {
    var el = document.getElementsByClassName('mbg-activity')[0];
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
          copying: false,
          deleting: false,
          sorting: false,
          list: [],
          count: 0,
          listSeq: 0,
          params: { keywords: '', status: '', page: 1, limit: 20 },
          meta: { themes: [], levels: [], products: [] },
          columns: [
            { colKey: 'id', title: lang.mbg_col_id, width: 60 },
            { colKey: 'name', title: lang.mbg_col_name, width: 150, ellipsis: true },
            { colKey: 'theme_default', title: lang.mbg_col_theme, cell: 'theme', width: 100 },
            { colKey: 'main', title: lang.mbg_col_main, cell: 'main', width: 190 },
            { colKey: 'gift', title: lang.mbg_col_gift, cell: 'gift', width: 200 },
            { colKey: 'qualification', title: lang.mbg_col_qualification, cell: 'qualification', width: 230 },
            { colKey: 'period', title: lang.mbg_col_period, cell: 'period', width: 150 },
            { colKey: 'sort_order', title: lang.mbg_col_sort, width: 66 },
            { colKey: 'status', title: lang.mbg_col_status, cell: 'status', width: 76 },
            { colKey: 'op', title: lang.mbg_col_actions, cell: 'op', width: 290, fixed: 'right' }
          ],
          formVisible: false,
          form: blankForm(),
          iframeVisible: false,
          iframeUrl: '',
          iframeTarget: '',
          iframeLoaded: false,
          copyVisible: false,
          copyTarget: null,
          deleteVisible: false,
          deleteTarget: null
        };
      },
      computed: {
        productSides: function () {
          var self = this;
          return [
            {
              key: 'main',
              side: self.form.main,
              sectionTitle: lang.mbg_main_section,
              productLabel: lang.mbg_main_product
            },
            {
              key: 'gift',
              side: self.form.gift,
              sectionTitle: lang.mbg_gift_section,
              productLabel: lang.mbg_gift_product
            }
          ];
        },
        iframeHeader: function () {
          if (this.iframeTarget === 'gift') return lang.mbg_iframe_title_gift;
          if (this.iframeTarget === 'main') return lang.mbg_iframe_title_main;
          return '';
        }
      },
      created: function () {
        window.addEventListener('message', this.onIframeMessage);
        this.getMeta();
        this.getList();
      },
      beforeDestroy: function () {
        window.removeEventListener('message', this.onIframeMessage);
      },
      methods: {
        errorMessage: function (err) {
          return MbgUtil.errorMessage(err, lang.mbg_request_failed);
        },
        formatDateTime: function (ts, withTime) {
          return MbgUtil.formatDateTime(ts, withTime);
        },
        themeLabel: function (value) {
          var found = '';
          (this.meta.themes || []).forEach(function (item) {
            if (item.value === value) found = item.label;
          });
          if (found) return found;
          return value === 'showcase' ? lang.mbg_theme_showcase : lang.mbg_theme_classic;
        },
        isQualAll: function (q) {
          if (!q) return true;
          return !q.require_certification
            && q.client_type === 'all'
            && q.client_level_mode === 'all'
            && !(parseInt(q.limit_per_client, 10) > 0)
            && !q.agreement_required;
        },
        getMeta: function () {
          var self = this;
          Axios.get('/mianyu_buy_gift/activity/meta')
            .then(function (res) {
              var data = (res.data && res.data.data) || {};
              self.meta = {
                themes: data.themes || [],
                levels: data.levels || [],
                products: data.products || []
              };
            })
            .catch(function (err) {
              self.$message.error(self.errorMessage(err));
            });
        },
        getList: function () {
          var self = this;
          var seq = ++self.listSeq;
          self.loading = true;
          Axios.get('/mianyu_buy_gift/activity', {
            params: {
              keywords: self.params.keywords,
              status: self.params.status,
              page: self.params.page,
              limit: self.params.limit
            }
          })
            .then(function (res) {
              if (seq !== self.listSeq) return;
              var data = (res.data && res.data.data) || {};
              self.list = (data.list || []).map(function (row) {
                row.status = parseInt(row.status, 10) === 1 ? 1 : 0;
                row._statusLoading = false;
                return row;
              });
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
          this.params.status = '';
          this.params.page = 1;
          this.getList();
        },
        onPageChange: function (info) {
          this.params.page = (info && info.current) || 1;
          this.getList();
        },
        onStatusChange: function (row, value) {
          var self = this;
          var newStatus = parseInt(value, 10) === 1 ? 1 : 0;
          row._statusLoading = true;
          Axios.post('/mianyu_buy_gift/activity/' + row.id + '/status', { status: newStatus })
            .then(function (res) {
              row.status = newStatus;
              self.$message.success((res.data && res.data.msg) || lang.mbg_success);
            })
            .catch(function (err) {
              row.status = newStatus === 1 ? 0 : 1;
              self.$message.error(self.errorMessage(err));
            })
            .then(function () {
              row._statusLoading = false;
            });
        },
        openCreate: function () {
          this.form = blankForm();
          this.formVisible = true;
        },
        openEdit: function (row) {
          var self = this;
          Axios.get('/mianyu_buy_gift/activity/' + row.id)
            .then(function (res) {
              var data = (res.data && res.data.data) || {};
              var startTime = parseInt(data.start_time, 10) || 0;
              var endTime = parseInt(data.end_time, 10) || 0;
              self.form = {
                id: parseInt(data.id, 10) || 0,
                name: data.name || '',
                description: data.description || '',
                status: parseInt(data.status, 10) === 1 ? 1 : 0,
                theme_default: data.theme_default === 'showcase' ? 'showcase' : 'classic',
                start_time: startTime > 0 ? MbgUtil.formatDateTime(startTime) : '',
                end_time: endTime > 0 ? MbgUtil.formatDateTime(endTime) : '',
                copies: parseInt(data.copies, 10) || 1,
                require_certification: parseInt(data.require_certification, 10) === 1 ? 1 : 0,
                client_type: ['all', 'new', 'old'].indexOf(data.client_type) !== -1 ? data.client_type : 'all',
                client_level_mode: ['all', 'include', 'exclude'].indexOf(data.client_level_mode) !== -1 ? data.client_level_mode : 'all',
                client_level_ids: parseIdList(data.client_level_ids),
                limit_per_client: parseInt(data.limit_per_client, 10) || 0,
                agreement_required: parseInt(data.agreement_required, 10) === 1 ? 1 : 0,
                agreement_title: data.agreement_title || '',
                agreement_content: data.agreement_content || '',
                sort_order: parseInt(data.sort_order, 10) || 0,
                main: sideFromDetail(data.main),
                gift: sideFromDetail(data.gift)
              };
              self.formVisible = true;
            })
            .catch(function (err) {
              self.$message.error(self.errorMessage(err));
            });
        },
        closeForm: function () {
          this.formVisible = false;
        },
        onProductChange: function (item) {
          var side = item.side;
          var productId = parseInt(side.product_id, 10) || 0;
          var productName = '';
          (this.meta.products || []).forEach(function (product) {
            if (parseInt(product.id, 10) === productId) productName = product.name || '';
          });
          side.product_name = productName;
          side.billing_cycle = '';
          side.cycle_name = '';
          side.config_options = null;
          side.config_summary = '';
          side.price_snapshot = 0;
        },
        hasConfig: function (side) {
          return !!(side && side.product_id && side.config_options
            && typeof side.config_options === 'object'
            && Object.keys(side.config_options).length > 0);
        },
        openIframe: function (key) {
          var self = this;
          var side = self.form[key];
          if (!side || !side.product_id) {
            self.$message.warning(lang.mbg_config_product_required);
            return;
          }
          Axios.post('/mianyu_buy_gift/activity/iframe_token', {})
            .then(function (res) {
              var data = (res.data && res.data.data) || {};
              if (!data.jwt || !data.website_url) {
                self.$message.error(lang.mbg_config_fetch_failed);
                return;
              }
              var base = String(data.website_url).replace(/\/+$/, '');
              self.iframeTarget = key;
              self.iframeLoaded = false;
              self.iframeUrl = base + '/cart/goods_iframe.htm?id=' + encodeURIComponent(side.product_id)
                + '&iframe_token=' + encodeURIComponent(data.jwt);
              self.iframeVisible = true;
            })
            .catch(function (err) {
              self.$message.error(self.errorMessage(err));
            });
        },
        closeIframe: function () {
          this.iframeVisible = false;
          this.iframeUrl = '';
          this.iframeTarget = '';
          this.iframeLoaded = false;
        },
        onIframeLoad: function () {
          this.iframeLoaded = true;
        },
        onIframeMessage: function (event) {
          var self = this;
          var data = event && event.data;
          if (!data || data.type !== 'iframeBuy') return;
          if (!self.iframeVisible || !self.iframeTarget) return;
          var side = self.form[self.iframeTarget];
          if (!side) return;
          var params = data.params || {};
          var configOptions = params.config_options;
          if (!configOptions || typeof configOptions !== 'object' || Array.isArray(configOptions) || !Object.keys(configOptions).length) {
            self.$message.warning(lang.mbg_config_capture_invalid);
            return;
          }
          var productId = parseInt(params.product_id, 10) || parseInt(side.product_id, 10) || 0;
          if (productId > 0 && parseInt(side.product_id, 10) !== productId) {
            self.$message.warning(lang.mbg_config_capture_invalid);
            return;
          }
          var cycle = configOptions.cycle != null ? String(configOptions.cycle) : '';
          var cycleName = '';
          if (data.cycle_name) cycleName = String(data.cycle_name);
          else if (params.cycle_name) cycleName = String(params.cycle_name);
          else if (configOptions.cycle_name) cycleName = String(configOptions.cycle_name);
          if (!cycleName) cycleName = cycle;
          side.config_options = configOptions;
          side.billing_cycle = cycle;
          side.cycle_name = cycleName;
          side.config_summary = MbgUtil.buildSummary(configOptions);
          var price = parseFloat(data.price);
          side.price_snapshot = isNaN(price) ? 0 : Math.round(price * 100) / 100;
          var products = self.meta.products || [];
          for (var i = 0; i < products.length; i++) {
            if (parseInt(products[i].id, 10) === productId) {
              side.product_name = products[i].name || side.product_name;
              break;
            }
          }
          self.$message.success(lang.mbg_config_captured);
          self.closeIframe();
        },
        sidePayload: function (side) {
          return {
            product_id: parseInt(side.product_id, 10) || 0,
            product_name: side.product_name || '',
            billing_cycle: side.billing_cycle || '',
            cycle_name: side.cycle_name || '',
            config_options: side.config_options || {},
            price_snapshot: parseFloat(side.price_snapshot) || 0
          };
        },
        submitForm: function () {
          var self = this;
          if (self.saving) return;
          var f = self.form;
          if (!String(f.name || '').trim()) {
            self.$message.warning(lang.mbg_name_required);
            return;
          }
          if (!self.hasConfig(f.main) || !self.hasConfig(f.gift)) {
            self.$message.warning(lang.mbg_config_fetch_first);
            return;
          }
          var payload = {
            name: String(f.name || '').trim(),
            description: String(f.description || ''),
            status: parseInt(f.status, 10) === 1 ? 1 : 0,
            theme_default: f.theme_default === 'showcase' ? 'showcase' : 'classic',
            start_time: String(f.start_time || '').trim(),
            end_time: String(f.end_time || '').trim(),
            copies: parseInt(f.copies, 10) || 1,
            require_certification: parseInt(f.require_certification, 10) === 1 ? 1 : 0,
            client_type: f.client_type || 'all',
            client_level_mode: f.client_level_mode || 'all',
            client_level_ids: f.client_level_mode === 'all' ? '' : (f.client_level_ids || []).join(','),
            limit_per_client: parseInt(f.limit_per_client, 10) || 0,
            agreement_required: parseInt(f.agreement_required, 10) === 1 ? 1 : 0,
            agreement_title: String(f.agreement_title || '').trim(),
            agreement_content: String(f.agreement_content || ''),
            sort_order: parseInt(f.sort_order, 10) || 0,
            main: self.sidePayload(f.main),
            gift: self.sidePayload(f.gift)
          };
          self.saving = true;
          var req = f.id > 0
            ? Axios.put('/mianyu_buy_gift/activity/' + f.id, payload)
            : Axios.post('/mianyu_buy_gift/activity', payload);
          req
            .then(function (res) {
              self.$message.success((res.data && res.data.msg) || lang.mbg_save_success);
              self.closeForm();
              self.getList();
            })
            .catch(function (err) {
              self.$message.error(self.errorMessage(err));
            })
            .then(function () {
              self.saving = false;
            });
        },
        openCopy: function (row) {
          this.copyTarget = row;
          this.copyVisible = true;
        },
        closeCopy: function () {
          this.copyVisible = false;
          this.copyTarget = null;
        },
        doCopy: function () {
          var self = this;
          if (self.copying || !self.copyTarget) return;
          self.copying = true;
          Axios.post('/mianyu_buy_gift/activity/' + self.copyTarget.id + '/copy', {})
            .then(function (res) {
              self.$message.success((res.data && res.data.msg) || lang.mbg_copy_success);
              self.closeCopy();
              self.getList();
            })
            .catch(function (err) {
              self.$message.error(self.errorMessage(err));
            })
            .then(function () {
              self.copying = false;
            });
        },
        openDelete: function (row) {
          this.deleteTarget = row;
          this.deleteVisible = true;
        },
        closeDelete: function () {
          this.deleteVisible = false;
          this.deleteTarget = null;
        },
        doDelete: function () {
          var self = this;
          if (self.deleting || !self.deleteTarget) return;
          self.deleting = true;
          Axios.delete('/mianyu_buy_gift/activity/' + self.deleteTarget.id)
            .then(function (res) {
              self.$message.success((res.data && res.data.msg) || lang.mbg_delete_success);
              self.closeDelete();
              self.getList();
            })
            .catch(function (err) {
              self.$message.error(self.errorMessage(err));
            })
            .then(function () {
              self.deleting = false;
            });
        },
        moveActivity: function (row, direction) {
          var self = this;
          if (self.sorting) return;
          self.sorting = true;
          Axios.get('/mianyu_buy_gift/activity', { params: { page: 1, limit: 200 } })
            .then(function (res) {
              var data = (res.data && res.data.data) || {};
              var rows = data.list || [];
              var ids = [];
              var index = -1;
              rows.forEach(function (item, i) {
                ids.push(parseInt(item.id, 10));
                if (parseInt(item.id, 10) === parseInt(row.id, 10)) index = i;
              });
              var target = index + direction;
              if (index === -1 || target < 0 || target >= ids.length) return null;
              var tmp = ids[index];
              ids[index] = ids[target];
              ids[target] = tmp;
              return Axios.post('/mianyu_buy_gift/activity/sort', { ids: ids });
            })
            .then(function (res) {
              if (!res) return;
              self.$message.success((res.data && res.data.msg) || lang.mbg_sort_success);
              self.getList();
            })
            .catch(function (err) {
              self.$message.error(self.errorMessage(err));
            })
            .then(function () {
              self.sorting = false;
            });
        }
      }
    });
  };
})(window);
