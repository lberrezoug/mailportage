// Optional comfort: every page works without it.
(function () {
  // Live pages: replace the marked parts with their current version.
  if (document.querySelector('[data-live]')) {
    var wait = 3000;
    var refresh = function () {
      if (document.hidden) { setTimeout(refresh, wait); return; }
      fetch(location.href, { credentials: 'same-origin', redirect: 'manual', headers: { Accept: 'text/html' } }).then(function (r) {
        if (!r.ok) { throw new Error(r.type === 'opaqueredirect' ? 'reload' : 'retry'); }
        return r.text();
      }).then(function (html) {
        var next = new DOMParser().parseFromString(html, 'text/html');
        document.querySelectorAll('[data-live]').forEach(function (old) {
          var fresh = next.getElementById(old.id);
          // Never take away a field that someone is using.
          var typing = old.contains(document.activeElement) && /INPUT|SELECT|TEXTAREA/.test(document.activeElement.tagName);
          var filled = Array.prototype.some.call(old.querySelectorAll('input[type=password]'), function (i) { return i.value !== ''; });
          var ticked = Array.prototype.some.call(old.querySelectorAll('input[type=checkbox]'), function (i) { return i.checked !== i.defaultChecked; });
          var opened = old.querySelector('details[open]');
          if (fresh && !typing && !filled && !ticked && !opened && old.innerHTML !== fresh.innerHTML) { old.innerHTML = fresh.innerHTML; }
        });
        wait = 3000;
        if (next.querySelector('[data-live]')) { setTimeout(refresh, wait); }
      }).catch(function (e) {
        if (e.message === 'reload') { location.reload(); return; }
        wait = Math.min(wait * 2, 60000);
        setTimeout(refresh, wait);
      });
    };
    setTimeout(refresh, wait);
  }
  // The server field is only needed for some platforms.
  document.querySelectorAll('select[data-known]').forEach(function (s) {
    var known = s.dataset.known.split(',');
    var show = function () {
      var box = document.getElementById(s.dataset.server);
      box.hidden = known.indexOf(s.value) !== -1;
      box.querySelector('input').required = !box.hidden;
    };
    s.addEventListener('change', show);
    show();
  });
  // Menus close when one clicks elsewhere or presses Escape.
  var close = function (keep) { document.querySelectorAll('details.menu[open]').forEach(function (d) { if (d !== keep) { d.open = false; } }); };
  document.addEventListener('click', function (e) { close(e.target.closest('details.menu')); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { close(null); } });
  document.addEventListener('submit', function (e) {
    var question = e.target.dataset.confirm;
    if (question && !confirm(question)) { e.preventDefault(); }
  });
})();
