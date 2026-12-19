(function (window) {
  function errorMessage(err, fallback) {
    if (err && err.data && err.data.msg) return err.data.msg;
    if (err && err.response && err.response.data && err.response.data.msg) return err.response.data.msg;
    if (err && err.message) return err.message;
    return fallback || 'Request failed';
  }

  function pad(n) {
    return n < 10 ? '0' + n : '' + n;
  }

  function formatDateTime(ts, withTime) {
    var num = parseInt(ts, 10) || 0;
    if (num <= 0) return '-';
    var d = new Date(num * 1000);
    var date = d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
    if (withTime === false) return date;
    return date + ' ' + pad(d.getHours()) + ':' + pad(d.getMinutes()) + ':' + pad(d.getSeconds());
  }

  function buildSummary(value) {
    var parts = [];
    function walk(val, key, depth) {
      if (depth > 4 || parts.length >= 40) return;
      if (Array.isArray(val)) {
        for (var i = 0; i < val.length; i++) walk(val[i], key, depth + 1);
        return;
      }
      if (val && typeof val === 'object') {
        for (var k in val) {
          if (!Object.prototype.hasOwnProperty.call(val, k)) continue;
          var intKey = /^\d+$/.test(k);
          walk(val[k], intKey ? key : String(k), depth + 1);
        }
        return;
      }
      if (typeof val === 'boolean') val = val ? '1' : '0';
      if (val === null || val === undefined || val === '') return;
      parts.push((key || 'value') + ':' + String(val));
    }
    walk(value, '', 0);
    var text = parts.join(', ');
    return text.length > 500 ? text.slice(0, 500) + '...' : text;
  }

  window.MbgUtil = {
    errorMessage: errorMessage,
    formatDateTime: formatDateTime,
    buildSummary: buildSummary
  };
})(window);
