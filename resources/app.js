(function () {
  'use strict';
  var $ = window.jQuery;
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
      var menu = el.closest('.dropdown-menu');
      (menu ? menu.previousElementSibling : el).focus();
    };
    ask.returnValue = '';
    ask.showModal();
  }

  function busy(button) {
    if (!button || !button.dataset.busy)
      return;
    button.classList.add('busy');
    var text = button.querySelector('span');
    if (text)
      text.textContent = button.dataset.busy;
    // After the submit, a disabled button would not be sent.
    setTimeout(function () { button.disabled = true; }, 0);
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

  // ---- lists ----

  // Rows that a filter hides leave the document but stay picked.
  var lists = [];

  function pickedBoxes() {
    return lists.reduce(function (all, table) {
      return all.concat(table.rows().nodes().toArray().map(function (row) {
        return row.querySelector('input[type=checkbox]');
      }));
    }, []).filter(function (b) { return b && b.checked; });
  }

  function pickedNames() {
    return pickedBoxes().map(function (b) {
      return b.closest('tr').querySelector('.n b').textContent;
    });
  }

  document.addEventListener('submit', function (e) {
    if (e.defaultPrevented)
      return;
    e.target.querySelectorAll('[data-picked]').forEach(function (i) { i.remove(); });
    pickedBoxes().forEach(function (b) {
      if (b.isConnected || b.getAttribute('form') !== e.target.id)
        return;
      var i = document.createElement('input');
      i.type = 'hidden';
      i.name = b.name;
      i.value = b.value;
      i.dataset.picked = '';
      e.target.appendChild(i);
    });
  });

  document.querySelectorAll('table[data-list]').forEach(function (el) {
    var o = JSON.parse(el.dataset.list);
    var bulk = document.getElementById('tb_bulk');
    var tools = document.getElementById('tb_tools');
    var all = el.querySelector('thead input[type=checkbox]');
    var state = '';

    var find = document.getElementById('tb_find');
    var groups = [].slice.call(document.querySelectorAll('.pick button'));

    var table = $(el).DataTable({
      paging: false, info: false, autoWidth: false, order: o.order,
      // The device list keeps its search and sorting for this visit.
      stateSave: !!find, stateDuration: -1,
      stateSaveParams: function (s, data) {
        data.tb = [JSON.stringify(o.order), state];
      },
      stateLoadParams: function (s, data) {
        if (!data.tb || data.tb[0] !== JSON.stringify(o.order))
          return false; // the setting changed, it wins
        state = data.tb[1];
      },
      columnDefs: o.columns, language: o.language,
      layout: { topStart: null, topEnd: null, bottomStart: null, bottomEnd: null }
    });

    lists.push(table);

    function boxes() {
      return [].slice.call(el.querySelectorAll('tbody input[type=checkbox]'));
    }

    function count() {
      var list = boxes();
      var n = pickedBoxes().length;
      var here = list.filter(function (b) { return b.checked; }).length;
      if (all) {
        all.checked = here > 0 && here === list.length;
        all.indeterminate = here > 0 && here < list.length;
      }
      document.querySelectorAll('[data-count]').forEach(function (c) {
        c.textContent = c.dataset.count.replace('%d', n);
      });
      if (bulk) {
        bulk.hidden = n === 0;
        if (tools)
          tools.hidden = n > 0;
      }
      document.querySelectorAll('[data-needs-pick]').forEach(function (b) {
        b.disabled = n === 0;
      });
    }

    function pick(on) {
      boxes().forEach(function (b) { b.checked = on; });
      count();
    }

    el.addEventListener('change', function (e) {
      if (e.target === all)
        pick(all.checked);
      else
        count();
    });
    document.querySelectorAll('[data-clear]').forEach(function (b) {
      b.addEventListener('click', function () {
        pickedBoxes().forEach(function (box) { box.checked = false; });
        count();
      });
    });
    document.querySelectorAll('[data-all]').forEach(function (b) {
      b.addEventListener('click', function () { pick(true); });
    });

    $.fn.dataTable.ext.search.push(function (settings, data, index) {
      if (settings.nTable !== el || state === '')
        return true;
      return state.split(' ').indexOf(table.row(index).node().dataset.state) >= 0;
    });

    if (find) {
      find.value = table.search();
      find.addEventListener('input', function () {
        table.search(find.value).draw();
        count();
      });
    }

    function show(want) {
      state = want;
      groups.forEach(function (g) {
        g.classList.toggle('on', g.dataset.state === want);
        g.setAttribute('aria-pressed', g.dataset.state === want);
      });
      table.draw();
      count();
    }

    groups.forEach(function (b) {
      b.addEventListener('click', function () { show(b.dataset.state); });
    });
    // The last late device may be gone, and its filter with it.
    if (state !== '')
      show(groups.some(function (g) { return g.dataset.state === state; }) ? state : '');

    count();
  });
})();
