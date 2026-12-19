(function () {
  var allowed = { 'zh-cn': 1, 'zh-hk': 1, 'en-us': 1 };
  var lang = localStorage.getItem('backLang');
  if (!lang || !allowed[lang]) {
    lang = 'zh-cn';
  }
  var script = document.createElement('script');
  script.async = false;
  script.src = '/plugins/addon/mianyu_buy_gift/template/admin/lang/' + lang + '.js?v=1.0.0';
  document.head.appendChild(script);
})();
