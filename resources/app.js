(function () {
  'use strict';
  var act = document.getElementById('tb_act');
  var ask = document.getElementById('tb_confirm');
  var sent = false; // one action at a time, a second click runs nothing

  // A reload must not run the last action again.
  if (window.history.replaceState)
    window.history.replaceState(null, '', window.location.href);

  // ---- one question before anything that cannot be undone ----

  function confirmed(el, run) {
    if (!el.dataset.confirm)
      return run();
    ask.querySelector('h2').textContent = el.dataset.confirm;
    var text = el.dataset.text || '';
    if ('names' in el.dataset)
      text = pickedNames().join(', ') + '. ' + text;
    ask.querySelector('p').textContent = text;
    ask.querySelector('[value=yes]').textContent = el.dataset.yes;
    ask.onclose = function () {
      if (ask.returnValue === 'yes')
        return run();
      // The menu entry that asked is hidden again by now.
      var menu = el.closest('[popover]');
      (menu ? menu.previousElementSibling : el).focus();
    };
    ask.returnValue = '';
    ask.showModal();
  }

  function busy(button) {
    if (!button || !('busy' in button.dataset))
      return;
    button.classList.add('busy');
    // After the submit, a disabled button would not be sent.
    setTimeout(function () { button.disabled = true; }, 0);
    var menu = button.closest('.menu');
    if (menu)
      busyRow(menu, button);
  }

  // The menu closes with the click, so its row has to show the work.
  function busyRow(menu, item) {
    var opener = menu.previousElementSibling;
    var last = menu.closest('tr').querySelector('.last');
    opener.querySelector('use').setAttribute('href',
      item.querySelector('use').getAttribute('href'));
    opener.classList.add('busy');
    opener.disabled = true;
    last.classList.add('busy');
    last.firstElementChild.textContent = item.dataset.busy;
  }

  document.addEventListener('click', function (e) {
    var el = e.target.closest('[data-task], [data-open], [data-close]');
    if (!el || el.disabled || (sent && el.dataset.task))
      return;
    if ('close' in el.dataset) {
      el.closest('dialog').close();
    } else if (el.dataset.open) {
      document.getElementById(el.dataset.open).showModal();
    } else {
      confirmed(el, function () {
        act.action = el.dataset.action || '';
        act.elements.task.value = el.dataset.task;
        act.elements.id.value = el.dataset.id || '';
        act.elements.backupid.value = el.dataset.backupid || '';
        busy(el);
        sent = el.dataset.task !== 'download'; // that one stays on the page
        act.submit();
      });
    }
  });

  document.addEventListener('submit', function (e) {
    var button = e.submitter;
    if (button && button.dataset.confirm && !button.dataset.asked) {
      e.preventDefault();
      confirmed(button, function () {
        button.dataset.asked = '1';
        button.click();
        delete button.dataset.asked;
      });
      return;
    }
    busy(button);
  });

  // The back button brings a page back the way it was left.
  window.addEventListener('pageshow', function (e) {
    if (e.persisted && (sent || document.querySelector('.busy')))
      window.location.reload();
  });

  document.querySelectorAll('dialog[data-show]').forEach(function (d) {
    d.showModal();
  });

  // Enter on a checkbox in the list presses Send, also while its dialog is
  // closed. An empty command is not sent.
  var command = document.querySelector('#tb_command [name=command]');
  if (command)
    document.getElementById('tb_command').addEventListener('close', function () {
      command.value = '';
    });

  // ---- the two ways to find devices ----

  document.querySelectorAll('[data-part]').forEach(function (radio) {
    function show() {
      var form = radio.form;
      form.querySelectorAll('[data-for]').forEach(function (part) {
        var on = part.dataset.for === form.elements.task.value;
        part.hidden = !on;
        part.querySelectorAll('input').forEach(function (i) { i.disabled = !on; });
      });
    }
    radio.addEventListener('change', show);
    if (radio.checked)
      show();
  });

  // ---- a saved password ----

  // The page does not have it, the dots only stand for it. The first key
  // in the field starts a new one.
  document.querySelectorAll('[data-saved]').forEach(function (i) {
    i.addEventListener('beforeinput', function () {
      if (i.value === i.defaultValue)
        i.value = '';
    });
  });

  // ---- the order of the backup methods ----

  document.addEventListener('click', function (e) {
    var up = e.target.closest('[data-up]');
    if (!up)
      return;
    var way = up.closest('.way');
    way.parentNode.insertBefore(way, way.previousElementSibling);
    way.closest('form').elements.method_order.value = [].map.call(
      document.querySelectorAll('.way'), function (w) { return w.dataset.way; }).join();
    // The button is gone in the first row, the switch is next to it.
    way.querySelector('.sw').focus();
  });

  // ---- the header of the proxy ----

  document.querySelectorAll('[name=access_header]').forEach(function (s) {
    s.addEventListener('change', function () {
      var value = s.form.elements.access_value;
      value.value = s.selectedOptions[0].dataset.is;
      value.placeholder = s.selectedOptions[0].dataset.now;
    });
  });

  // ---- does the broker take these settings ----

  document.querySelectorAll('[data-mqtt-test]').forEach(function (b) {
    var said = document.getElementById('tb_mqtt_said');

    b.addEventListener('click', function () {
      var data = new FormData(b.form);
      data.set('testmqtt', '1');
      b.disabled = true;
      b.classList.add('busy');
      said.textContent = '';
      fetch('settings.php', { method: 'POST', body: data }).then(function (r) {
        return r.json();
      }).catch(function () {
        return { ok: false, text: b.dataset.failed };
      }).then(function (r) {
        said.textContent = r.text;
        said.className = 'sub ' + (r.ok ? 'good' : 'bad');
        b.disabled = false;
        b.classList.remove('busy');
      });
    });
  });

  // ---- the menus ----

  document.addEventListener('beforetoggle', function (e) {
    if (!e.target.matches('.menu') || e.newState !== 'open')
      return;
    var at = e.target.previousElementSibling.getBoundingClientRect();
    var up = at.bottom > window.innerHeight * 0.6;
    if (document.dir === 'rtl')
      e.target.style.left = at.left + 'px';
    else
      e.target.style.right = (document.body.getBoundingClientRect().right - at.right) + 'px';
    e.target.style.top = up ? 'auto' : (at.bottom + 4) + 'px';
    e.target.style.bottom = up ? (window.innerHeight - at.top + 4) + 'px' : 'auto';
  }, true);

  function closeMenus() {
    document.querySelectorAll('.menu:popover-open').forEach(function (m) { m.hidePopover(); });
  }

  // It stays where it opened, so it cannot scroll along with its row.
  window.addEventListener('scroll', closeMenus, { passive: true });

  document.addEventListener('click', function (e) {
    if (e.target.closest('.menu .item'))
      closeMenus();
  });

  document.addEventListener('keydown', function (e) {
    var step = { ArrowDown: 1, ArrowUp: -1 }[e.key];
    var menu = document.querySelector('.menu:popover-open');
    if (!step || !menu)
      return;
    e.preventDefault();
    var items = [].filter.call(menu.querySelectorAll('.item'), function (i) {
      return !i.disabled && i.offsetParent !== null;
    });
    var at = items.indexOf(document.activeElement);
    items[at < 0 ? (step > 0 ? 0 : items.length - 1)
      : (at + step + items.length) % items.length].focus();
  });

  // ---- lists ----

  function pickedBoxes() {
    return [].slice.call(document.querySelectorAll('table[data-list] tbody input:checked'));
  }

  function pickedNames() {
    return pickedBoxes().map(function (b) {
      return b.closest('tr').querySelector('.n b').textContent;
    });
  }

  // "Lamp 9" before "Lamp 10", 9.4.0 before 15.1.0, 192.0.2.9 before .10
  var order = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' });

  function saved(store, name) {
    try {
      return JSON.parse(window[store].getItem(name));
    } catch (e) { return null; } // storage is off, nothing was kept
  }

  function save(store, name, value) {
    try {
      window[store].setItem(name, JSON.stringify(value));
    } catch (e) { /* same */ }
  }

  document.querySelectorAll('table[data-list]').forEach(function (el) {
    var bulk = document.getElementById('tb_bulk');
    var tools = document.getElementById('tb_tools');
    var find = document.getElementById('tb_find');
    var groups = document.querySelectorAll('.pick button');
    var none = el.parentNode.querySelector('[data-nomatch]');
    var all = el.querySelector('thead input[type=checkbox]');
    var heads = [].slice.call(el.tHead.rows[0].cells);
    var state = '';

    var rows = [].map.call(el.tBodies[0].rows, function (tr) {
      var cells = [].slice.call(tr.cells);
      return {
        tr: tr,
        box: tr.querySelector('input[type=checkbox]'),
        keys: cells.map(function (td) {
          return 'order' in td.dataset ? td.dataset.order : td.textContent.trim();
        }),
        text: cells.filter(function (td) { return !td.matches('.c, .r'); })
          .map(function (td) { return td.textContent; }).join(' ').toLowerCase()
      };
    });

    function sorting() {
      var at = heads.findIndex(function (th) {
        return /ending$/.test(th.getAttribute('aria-sort'));
      });
      return [at, at < 0 ? '' : heads[at].getAttribute('aria-sort')];
    }

    function sort(at, way) {
      heads.forEach(function (th, i) {
        if (th.hasAttribute('aria-sort'))
          th.setAttribute('aria-sort', i === at ? way : 'none');
      });
      rows.sort(function (a, b) {
        return (a.tr.dataset.group || 0) - (b.tr.dataset.group || 0) ||
          order.compare(a.keys[at], b.keys[at]) * (way === 'descending' ? -1 : 1);
      });
      rows.forEach(function (r) { el.tBodies[0].appendChild(r.tr); });
    }

    function count() {
      var here = rows.filter(function (r) { return !r.tr.hidden; });
      var on = here.filter(function (r) { return r.box.checked; }).length;
      var n = pickedBoxes().length;
      all.checked = on > 0 && on === here.length;
      all.indeterminate = on > 0 && on < here.length;
      document.querySelectorAll('[data-count]').forEach(function (c) {
        c.textContent = c.dataset.count.replace('%d', n);
      });
      // Both lie in the same place, so the list below stays where it is.
      if (bulk && tools) {
        bulk.classList.toggle('off', n === 0);
        tools.classList.toggle('off', n > 0);
      }
      document.querySelectorAll('[data-needs-pick]').forEach(function (b) {
        b.disabled = n === 0;
      });
    }

    function filter() {
      var words = find ? find.value.toLowerCase().split(/\s+/) : [];
      var left = 0;
      rows.forEach(function (r) {
        r.tr.hidden = !((state === '' || state.split(' ').indexOf(r.tr.dataset.state) >= 0) &&
          words.every(function (w) { return r.text.indexOf(w) >= 0; }));
        left += r.tr.hidden ? 0 : 1;
      });
      if (none)
        none.hidden = left > 0;
      groups.forEach(function (g) {
        g.classList.toggle('on', g.dataset.state === state);
        g.setAttribute('aria-pressed', g.dataset.state === state);
      });
      count();
    }

    // The browser keeps the order of every list, by the names of the columns,
    // the one with the mac can come and go. A changed sort setting starts over.
    var start = heads[sorting()[0]].textContent;
    var kept = saved('localStorage', 'tb_sort_' + el.dataset.list);
    if (kept && kept[0] !== start)
      save('localStorage', 'tb_sort_' + el.dataset.list, kept = null);
    var by = kept ? heads.findIndex(function (th) {
      return th.hasAttribute('aria-sort') && th.textContent === kept[1];
    }) : -1;
    if (by >= 0)
      sort(by, kept[2]);
    else
      sort.apply(null, sorting());

    // The search is only for this visit, or devices would seem to be missing
    // the next time.
    function saveSearch() {
      save('sessionStorage', 'tb_search', [find.value, state]);
    }

    if (find) {
      var search = saved('sessionStorage', 'tb_search');
      if (search) {
        find.value = search[0];
        // The last late device may be gone, and its filter with it.
        if ([].some.call(groups, function (g) { return g.dataset.state === search[1]; }))
          state = search[1];
      }
      find.addEventListener('input', function () { filter(); saveSearch(); });
    }

    heads.forEach(function (th, i) {
      if (th.hasAttribute('aria-sort'))
        th.querySelector('button').addEventListener('click', function () {
          sort(i, th.getAttribute('aria-sort') === 'ascending' ? 'descending' : 'ascending');
          save('localStorage', 'tb_sort_' + el.dataset.list,
            [start, th.textContent, th.getAttribute('aria-sort')]);
        });
    });
    groups.forEach(function (b) {
      b.addEventListener('click', function () {
        state = b.dataset.state;
        filter();
        saveSearch();
      });
    });

    function pick(on) {
      rows.forEach(function (r) { if (!r.tr.hidden) r.box.checked = on; });
      count();
    }

    el.addEventListener('change', function (e) {
      if (e.target === all)
        pick(all.checked);
      else
        count();
    });
    document.querySelectorAll('[data-all]').forEach(function (b) {
      b.addEventListener('click', function () { pick(true); });
    });
    document.querySelectorAll('[data-clear]').forEach(function (b) {
      b.addEventListener('click', function () {
        pickedBoxes().forEach(function (box) { box.checked = false; });
        count();
      });
    });

    // Keep the columns where they are, whatever the search leaves.
    var whole = el.getBoundingClientRect().width;
    var widths = heads.map(function (th) { return th.getBoundingClientRect().width; });
    if (heads[0].offsetParent !== null) {
      heads.forEach(function (th, i) { th.style.width = widths[i] / whole * 100 + '%'; });
      el.classList.add('set-widths');
    }

    filter();
  });
})();
