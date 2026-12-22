/* ==========================================================================
   subscriptions.js  —  screen logic for subscriptions.php. The overview
   answers first (headline, tiles, needs attention, PhilGEPS, 12-month cost),
   then the register by category and the Reminders tab. One side panel shows
   an item or a form (content swapped, nothing stacks). Data comes from
   query/subscriptions-action.php; every value goes through esc().
   ========================================================================== */
(function () {
  'use strict';

  var L = window.LCY, esc = L.esc, BOOT = L.boot;
  var look = null;          // lookups: categories, cycles, people, companies, ...
  var data = null;          // the last overview
  var tab = 'all';
  var company = '';         // '' = every company (super users), else a CompanyID
  var pickedMonth = null;   // timeline month shown under the bars
  var openId = 0;           // item open in the panel

  var ICON = { domain: 'fa-globe', hosting: 'fa-server', security: 'fa-shield-halved', philgeps: 'fa-landmark', software: 'fa-laptop-code', infra: 'fa-network-wired' };
  /** Kinds that never expire (Infrastructure): they hold logins; no dates, cost or reminders. */
  function noExp(c) { return !!look && (look.noExpiry || []).indexOf(c) >= 0; }

  function $id(id) { return document.getElementById(id); }
  function each(box, sel, fn) { Array.prototype.forEach.call(box.querySelectorAll(sel), fn); }
  function empty(msg) { return '<div class="lcy-empty">' + esc(msg) + '</div>'; }
  function money(n, dec) {
    if (n === null || n === undefined || n === '') { return ''; }
    return '₱' + Number(n).toLocaleString(undefined, { minimumFractionDigits: dec === 0 ? 0 : 2, maximumFractionDigits: dec === 0 ? 0 : 2 });
  }
  function plural(n, one, many) { return n + ' ' + (n === 1 ? one : (many || one + 's')); }
  function pill(tone, text) { return '<span class="wd-pill wd-pill--' + tone + '">' + esc(text) + '</span>'; }

  /** "in 5 days", "today", "3 days ago" */
  function rel(days) {
    if (days === null || days === undefined) { return 'no date'; }
    if (days === 0) { return 'today'; }
    if (days === 1) { return 'tomorrow'; }
    if (days === -1) { return 'yesterday'; }
    return days > 0 ? 'in ' + days + ' days' : (-days) + ' days ago';
  }
  /** The days-left pill used everywhere. */
  function duePill(tone, days) {
    switch (tone) {
      case 'expired':   return pill('danger', days === -1 ? 'Expired yesterday' : 'Expired ' + (-days) + 'd ago');
      case 'urgent':    return pill('warn', days === 0 ? 'Expires today' : plural(days, 'day') + ' left');
      case 'soon':      return pill('info', plural(days, 'day') + ' left');
      case 'ok':        return pill('ok', plural(days, 'day') + ' left');
      case 'cancelled': return pill('info', 'Cancelled');
      default:          return pill('info', 'No expiry date');
    }
  }
  function catIcon(c) { return '<i class="fa-solid ' + (ICON[c] || 'fa-circle') + '" aria-hidden="true"></i>'; }
  function personName(id) {
    var p = (look.people || []).filter(function (x) { return x.id === id; })[0];
    return p ? p.name : '';
  }

  /* ------------------------------------------------------------ loading */
  function loadLookups() {
    return L.post('lookups', {}).then(function (res) {
      if (res.status !== 'ok') { $id('subAnswer').innerHTML = empty(res.msg); return false; }
      look = res;
      var sel = $id('subCompany');
      if (look.allCompanies && look.companies.length > 1) {
        sel.innerHTML = '<option value="all">All companies</option>' + look.companies.map(function (c) {
          return '<option value="' + esc(c.id) + '">' + esc(c.name) + '</option>';
        }).join('');
        company = look.myCompany || 'all';
        try { company = localStorage.getItem('wd-sub-company') || company; } catch (e) { /* private window */ }
        if (!look.companies.some(function (c) { return c.id === company; })) { company = 'all'; }
        sel.value = company;
        sel.classList.remove('lcy-hidden');
      } else {
        company = look.myCompany;
      }
      return true;
    });
  }

  function load() {
    return L.post('overview', { company: company }).then(function (res) {
      if (res.status !== 'ok') { $id('subAnswer').innerHTML = empty(res.msg); return; }
      data = res;
      drawAnswer();
      drawStats();
      drawAttention();
      drawPhilgeps();
      drawTimeline();
      drawList();
    });
  }

  /* ------------------------------------------------------------ the answer */
  function drawAnswer() {
    var s = data.stats, a = data.attention, now = s.expired + s.due7, head, tone;
    if (!data.items.length) {
      head = 'Nothing is tracked yet.';
      tone = 'info';
    } else if (now > 0) {
      head = plural(now, 'renewal needs', 'renewals need') + ' action this week' + (s.expired ? ', ' + s.expired + ' already expired' : '') + '.';
      tone = s.expired ? 'danger' : 'warn';
    } else if (a.length) {
      head = plural(a.length, 'renewal is', 'renewals are') + ' coming up. Nothing is urgent this week.';
      tone = 'info';
    } else {
      head = 'Everything is current. Nothing needs renewing in the next 30 days.';
      tone = 'ok';
    }
    var bits = [];
    if (s.due30Cost > 0) { bits.push(money(s.due30Cost, 0) + ' is due in the next 30 days'); }
    if (data.next) { bits.push('next up: ' + data.next.label + ' on ' + L.fmtDate(data.next.expiresOn)); }
    if (data.philgeps.length) {
      var p = data.philgeps[0];
      bits.push(p.canBid ? 'PhilGEPS: eligible to bid' + (p.until ? ' until ' + L.fmtDate(p.until) : '') : 'PhilGEPS: not eligible to bid right now');
    }
    if (s.noDate) { bits.push(plural(s.noDate, 'item has', 'items have') + ' no expiry date, so no reminders'); }
    var sub = bits.length ? bits.join(' · ') : '';
    $id('subAnswer').className = 'sub-answer sub-answer--' + tone;
    $id('subAnswer').innerHTML = '<p class="sub-answer__date">' + esc(new Date(BOOT.today + 'T00:00:00').toLocaleDateString(undefined, { weekday: 'long', month: 'long', day: 'numeric' }))
      + '</p><h2 class="sub-answer__head">' + esc(head) + '</h2>'
      + (sub ? '<p class="sub-answer__sub">' + esc(sub.charAt(0).toUpperCase() + sub.slice(1)) + '.</p>' : '')
      + (!data.items.length ? '<p class="sub-answer__sub">Add your domains, hosting, security services and PhilGEPS registration. Reminders start on their own.</p>' : '');
  }

  function drawStats() {
    var s = data.stats;
    function tile(label, value, icon, tone, filter, title) {
      return '<button type="button" class="wd-stat sub-stat sub-stat--' + tone + '" data-filter="' + filter + '" title="' + esc(title) + '">'
        + '<div class="wd-stat__label"><i class="fa-solid ' + icon + '"></i> ' + esc(label) + '</div><div class="wd-stat__value">' + esc(value) + '</div></button>';
    }
    $id('subStats').innerHTML = tile('Expired', s.expired, 'fa-circle-xmark', s.expired ? 'danger' : 'calm', 'expired', 'Past their expiry date')
      + tile('Due in 7 days', s.due7, 'fa-hourglass-half', s.due7 ? 'warn' : 'calm', 'due7', 'Expire within a week')
      + tile('Due in 30 days', s.due30, 'fa-calendar-day', 'calm', 'due30', 'Expire within 30 days, including this week')
      + tile('Auto-renew off', s.autoOff, 'fa-hand', 'calm', 'autooff', 'Someone has to renew these by hand');
    each($id('subStats'), '[data-filter]', function (b) {
      b.addEventListener('click', function () { setTab('all'); filterBy = b.getAttribute('data-filter'); drawList(); $id('subPaneList').scrollIntoView({ behavior: 'smooth', block: 'start' }); });
    });
  }

  var ATTN_SHOWN = 3, attnAll = false;
  function drawAttention() {
    var list = data.attention;
    $id('subAttnNote').textContent = list.length ? 'Reminders go out daily for these' : '';
    $id('subAttnCard').classList.toggle('lcy-hidden', !list.length);   // all clear: the answer above already says so
    if (!list.length) {
      $id('subAttention').innerHTML = '<div class="sub-allclear"><i class="fa-solid fa-circle-check"></i><div><b>All clear</b><br><span class="lcy-muted">'
        + (data.next ? 'Next renewal: ' + esc(data.next.label) + ' on ' + esc(L.fmtDate(data.next.expiresOn)) + '.' : 'Nothing is inside its reminder window.') + '</span></div></div>';
      return;
    }
    var items = {};
    data.items.forEach(function (i) { items[i.id] = i; });
    var more = attnAll ? 0 : Math.max(0, list.length - ATTN_SHOWN);   // the rest are in the register below anyway
    $id('subAttention').innerHTML = '<ul class="sub-rows">' + list.slice(0, list.length - more).map(function (e) {
      var i = items[e.itemId] || {};
      var meta = [e.categoryLabel];
      if (!e.reqId && i.provider) { meta.push(i.provider); }
      if (!e.reqId) { meta.push(e.autoRenew ? 'auto-renews' : 'auto-renew off'); }
      if (e.owner) { meta.push('owner ' + e.owner); } else { meta.push('no owner'); }
      return '<li class="sub-row sub-row--' + e.tone + '" data-open="' + e.itemId + '">'
        + '<span class="sub-row__icon">' + catIcon(e.category) + '</span>'
        + '<div class="sub-row__main"><b>' + esc(e.label) + '</b><span class="lcy-muted" title="' + esc(meta.join(' · ')) + '">' + esc(meta.join(' · ')) + '</span>'
        + (e.impact ? '<span class="sub-row__impact" title="' + esc(e.impact) + '"><i class="fa-solid fa-triangle-exclamation"></i> If it lapses: ' + esc(e.impact) + '</span>' : '') + '</div>'
        + '<div class="sub-row__end">' + duePill(e.tone, e.days)
        + '<span class="sub-row__date">' + esc(L.fmtDate(e.expiresOn)) + '</span>'
        + '<span class="sub-row__btns">'
        + (!e.reqId && i.renewUrl ? '<a class="wd-btn wd-btn--ghost wd-btn--sm" href="' + esc(i.renewUrl) + '" target="_blank" rel="noopener" data-stop title="Open the renewal page"><i class="fa-solid fa-arrow-up-right-from-square"></i><span class="sub-hide-sm"> Renew</span></a>' : '')
        + '<button type="button" class="wd-btn wd-btn--primary wd-btn--sm" data-renew="' + e.itemId + '" data-req="' + (e.reqId || '') + '" data-stop><i class="fa-solid fa-check"></i> Mark renewed</button>'
        + '</span></div></li>';
    }).join('') + '</ul>'
      + (more ? '<button type="button" class="sub-attn-more" id="subAttnMore"><i class="fa-solid fa-chevron-down"></i> Show ' + more + ' more' + '</button>' : '');
    wireRows($id('subAttention'));
    if (more) { $id('subAttnMore').addEventListener('click', function () { attnAll = true; drawAttention(); }); }
  }

  function wireRows(box) {
    each(box, '[data-open]', function (r) {
      r.addEventListener('click', function (ev) {
        if (ev.target.closest('[data-stop]')) { return; }
        openItem(+r.getAttribute('data-open'));
      });
    });
    each(box, '[data-renew]', function (b) {
      b.addEventListener('click', function () { renewForm(+b.getAttribute('data-renew'), +b.getAttribute('data-req') || 0); });
    });
  }

  function drawPhilgeps() {
    var list = data.philgeps, box = $id('subPhilgeps');
    if (!list.length) {
      box.innerHTML = '<div class="sub-pg sub-pg--none"><p class="lcy-muted">No PhilGEPS registration recorded yet. Add it with its documents to see if you can bid.</p>'
        + '<button type="button" class="wd-btn wd-btn--ghost wd-btn--sm" id="subPgAdd"><i class="fa-solid fa-plus"></i> Add PhilGEPS</button></div>';
      $id('subPgAdd').addEventListener('click', function () { itemForm(null, 'philgeps'); });
      return;
    }
    box.innerHTML = list.map(function (p) {
      var why;
      if (p.canBid) {
        why = p.until ? 'Until ' + L.fmtDate(p.until) + (p.limitedBy ? ', limited by ' + p.limitedBy + '.' : '.') : 'No expiry dates recorded yet.';
      } else if (p.expired.length) {
        why = 'Expired: ' + p.expired.join(', ') + '.';
      } else {
        why = 'The PhilGEPS certificate has expired.';
      }
      var lines = [p.current + ' of ' + p.total + ' documents current'];
      if (p.next) { lines.push(p.next.name + ' due ' + L.fmtDate(p.next.date)); }
      if (p.certMissing) { lines.push('certificate expiry not entered'); }
      return '<div class="sub-pg" data-open="' + p.id + '" role="button" tabindex="0">'
        + '<div class="sub-pg__verdict sub-pg__verdict--' + (p.canBid ? 'yes' : 'no') + '">' + (p.canBid ? 'Yes' : 'No') + '</div>'
        + '<div class="sub-pg__text">' + (list.length > 1 || company === 'all' ? '<b>' + esc(p.name) + (p.company ? ' · ' + esc(p.company) : '') + '</b><br>' : '')
        + '<span>' + esc(why) + '</span><br><span class="lcy-muted">' + esc(lines.join(' · ')) + '</span></div></div>';
    }).join('');
    wireRows(box);
  }

  function drawTimeline() {
    var t = data.timeline, months = t.months;
    var max = Math.max.apply(null, months.map(function (m) { return m.amount; }).concat([1]));
    var noCost = data.items.filter(function (i) { return i.status === 'active' && i.expiresOn && i.cost === null; }).length;
    $id('subCostNote').textContent = t.total > 0 ? money(t.total, 0) + ' total' : '';
    if (pickedMonth === null || !months.some(function (m) { return m.ym === pickedMonth; })) {
      pickedMonth = (months.filter(function (m) { return m.count > 0; })[0] || months[0]).ym;
    }
    var busiest = t.busiest ? months.filter(function (m) { return m.ym === t.busiest; })[0] : null;
    var html = '<div class="sub-bars" role="list">' + months.map(function (m, k) {
      var h = m.amount > 0 ? Math.max(6, Math.round(m.amount / max * 100)) : (m.count ? 6 : 2);
      return '<button type="button" role="listitem" class="sub-bar' + (k === 0 ? ' is-now' : '') + (m.ym === pickedMonth ? ' is-picked' : '') + (m.count ? '' : ' is-empty') + '" data-ym="' + m.ym + '"'
        + ' title="' + esc(m.label + ' ' + m.year + ': ' + (m.count ? money(m.amount, 0) + ', ' + plural(m.count, 'renewal') : 'nothing due')) + '">'
        + '<span class="sub-bar__fill" style="height:' + h + '%"></span><span class="sub-bar__lbl">' + esc(m.label) + '</span></button>';
    }).join('') + '</div>';
    var pm = months.filter(function (m) { return m.ym === pickedMonth; })[0];
    html += '<div class="sub-month">';
    if (pm && pm.count) {
      html += '<div class="sub-month__head"><b>' + esc(pm.label + ' ' + pm.year) + '</b><span>' + esc(money(pm.amount, 0)) + '</span></div><ul>'
        + pm.items.map(function (x) {
          return '<li data-open="' + x.id + '"><span>' + esc(x.name) + ' <span class="lcy-muted">' + esc(L.fmtDate(x.date)) + '</span></span><span>' + esc(x.cost === null ? 'no cost' : money(x.cost, 0)) + '</span></li>';
        }).join('') + '</ul>';
    } else if (pm) {
      html += '<p class="lcy-muted">Nothing renews in ' + esc(pm.label + ' ' + pm.year) + '.</p>';
    }
    if (busiest && t.total > 0) { html += '<p class="lcy-muted sub-month__note">Busiest month: ' + esc(busiest.label + ' ' + busiest.year) + ' (' + esc(money(busiest.amount, 0)) + ').'
      + (noCost ? ' ' + plural(noCost, 'item has', 'items have') + ' no cost entered.' : '') + '</p>'; }
    html += '</div>';
    $id('subTimeline').innerHTML = html;
    each($id('subTimeline'), '[data-ym]', function (b) {
      b.addEventListener('click', function () { pickedMonth = b.getAttribute('data-ym'); drawTimeline(); });
    });
    wireRows($id('subTimeline'));
  }

  /* ------------------------------------------------------------ the register */
  var filterBy = '';    // a tile's filter: expired | due7 | due30 | autooff

  function setTab(t) {
    tab = t;
    each($id('subTabs'), '.lcy-tab', function (b) { b.classList.toggle('is-on', b.getAttribute('data-tab') === t); });
    $id('subPaneList').classList.toggle('lcy-hidden', t === 'reminders' || t === 'contacts');
    $id('subPaneReminders').classList.toggle('lcy-hidden', t !== 'reminders');
    $id('subPaneContacts').classList.toggle('lcy-hidden', t !== 'contacts');
    if (t === 'reminders') { loadReminders(); } else if (t === 'contacts') { loadContacts(); } else { filterBy = ''; drawList(); }
  }

  function drawList() {
    if (!data) { return; }
    var q = $id('subQ').value.trim().toLowerCase(), showCancelled = $id('subShowCancelled').checked;
    var rows = data.items.filter(function (i) {
      if (tab !== 'all' && i.category !== tab) { return false; }
      if (!showCancelled && i.status === 'cancelled') { return false; }
      if (q && (i.name + ' ' + i.provider + ' ' + i.accountRef + ' ' + i.plan + ' ' + i.owner).toLowerCase().indexOf(q) < 0) { return false; }
      if (filterBy === 'expired') { return i.tone === 'expired' || (i.eligibility && i.eligibility.expired.length); }
      if (filterBy === 'due7') { return i.days !== null && i.days >= 0 && i.days <= 7; }
      if (filterBy === 'due30') { return i.days !== null && i.days >= 0 && i.days <= 30; }
      if (filterBy === 'autooff') { return i.status === 'active' && !i.autoRenew && i.category !== 'philgeps' && i.cycle > 0; }
      return true;
    });
    var box = $id('subList');
    var chip = filterBy ? '<div class="sub-filterchip">Showing: ' + esc({ expired: 'expired', due7: 'due in 7 days', due30: 'due in 30 days', autooff: 'auto-renew off' }[filterBy])
      + ' <button type="button" class="sub-x" id="subClearFilter" aria-label="Clear filter">&times;</button></div>' : '';
    if (!rows.length) {
      box.innerHTML = chip + (data.items.length ? empty(filterBy || q ? 'Nothing matches.' : 'Nothing in this category yet.')
        : '<div class="lcy-empty">Start with your main domain: add it, its hosting and the security service on top.<br><br><button type="button" class="wd-btn wd-btn--primary" id="subFirst"><i class="fa-solid fa-plus"></i> Add your first subscription</button></div>');
      if ($id('subFirst')) { $id('subFirst').addEventListener('click', function () { itemForm(null, tab !== 'all' ? tab : 'domain'); }); }
    } else {
      var showCo = company === 'all';
      box.innerHTML = chip + '<div class="wd-tablewrap"><table class="wd-table lcy-table sub-table"><thead><tr><th>Name</th><th>Kind</th>' + (showCo ? '<th>Company</th>' : '')
        + '<th>Expires</th><th>Cost</th><th>Renewal</th><th>Owner</th></tr></thead><tbody>' + rows.map(function (i) {
          var never = noExp(i.category);
          var exp = never ? '<span class="lcy-muted">never</span>' : i.expiresOn ? esc(L.fmtDate(i.expiresOn)) : '<span class="lcy-muted">not set</span>';
          var extra = i.eligibility ? '<br>' + (i.eligibility.canBid ? pill('ok', 'Can bid') : pill('danger', 'Cannot bid')) : '';
          return '<tr class="sub-tr" data-open="' + i.id + '">'
            + '<td data-label="Name"><span class="sub-name">' + catIcon(i.category) + ' <b>' + esc(i.name) + '</b></span>'
            + (i.provider || i.plan ? '<br><span class="lcy-muted">' + esc([i.provider, i.plan].filter(Boolean).join(' · ')) + '</span>' : '') + '</td>'
            + '<td data-label="Kind">' + esc(i.categoryLabel) + '</td>'
            + (showCo ? '<td data-label="Company">' + esc(i.company) + '</td>' : '')
            + '<td data-label="Expires">' + exp + (never && i.status === 'active' ? '' : '<br>' + duePill(i.tone, i.days)) + extra + '</td>'
            + '<td data-label="Cost">' + (i.cost !== null ? esc(money(i.cost)) + '<br><span class="lcy-muted">' + esc(i.cycleLabel.toLowerCase()) + '</span>' : '<span class="lcy-muted">—</span>') + '</td>'
            + '<td data-label="Renewal">' + (never ? '<span class="lcy-muted">—</span>' : i.category === 'philgeps' ? '<span class="lcy-muted">manual</span>' : (i.autoRenew ? '<i class="fa-solid fa-rotate"></i> Auto' : '<span class="sub-manual">Manual</span>'))
            + (i.paymentNote ? '<br><span class="lcy-muted">' + esc(i.paymentNote) + '</span>' : '') + '</td>'
            + '<td data-label="Owner">' + (i.owner ? esc(i.owner) : '<span class="sub-manual">No owner</span>') + '</td></tr>';
        }).join('') + '</tbody></table></div>';
    }
    if ($id('subClearFilter')) { $id('subClearFilter').addEventListener('click', function () { filterBy = ''; drawList(); }); }
    wireRows(box);
  }

  /* ------------------------------------------------------------ reminders tab */
  function loadReminders() {
    var box = $id('subReminders');
    box.innerHTML = empty('Loading…');
    L.post('reminders', {}).then(function (res) {
      if (res.status !== 'ok') { box.innerHTML = empty(res.msg); return; }
      var m = res.mine, html = '<div class="sub-remind">';
      html += '<div class="sub-remind__how"><h3>How reminders work</h3><ul>'
        + '<li>Every day from ' + res.runHour + ':00 AM, each person gets <b>one</b> phone notification listing what needs renewing.</li>'
        + '<li>They start ' + look.notifyDefault + ' days before expiry (' + look.notifyPhilgeps + ' for PhilGEPS documents) and repeat daily until someone taps <b>Mark renewed</b> or the item is cancelled.</li>'
        + '<li>The owner and watchers get them. Once something has expired, everyone with Subscriptions access in that company gets them too.</li>'
        + '<li>On the website the reminder shows on the bell, the dashboard, and as a desktop pop-up once a day.</li></ul></div>';
      html += '<div class="sub-remind__mine"><h3>Your reminder today</h3>' + (m.entries.length
        ? '<div class="sub-notif"><i class="fa-solid fa-bell"></i><div><b>' + esc(m.title) + '</b><br><span>' + esc(m.body) + '</span></div></div>'
        : '<p class="lcy-muted">Nothing for you today: you own or watch nothing inside its reminder window.</p>')
        + '<p class="lcy-muted" id="subDeskState"></p></div></div>';
      html += '<div class="wd-card__head sub-subhead"><h3>Sent in the last 14 days</h3></div>';
      if (!res.runs.length) {
        html += empty('No reminders have gone out yet. The first run happens at ' + res.runHour + ':00 AM (or on the first page load after it).');
      } else {
        var byDay = {};
        res.sent.forEach(function (s) { (byDay[s.day] = byDay[s.day] || []).push(s); });
        html += '<div class="wd-tablewrap"><table class="wd-table lcy-table"><thead><tr><th>Day</th><th>Sent by</th><th>People</th><th>Who got what</th></tr></thead><tbody>'
          + res.runs.map(function (r) {
            var who = (byDay[r.day] || []).map(function (s) { return '<div class="sub-sent"><b>' + esc(s.emp) + '</b>: ' + esc(s.title) + '</div>'; }).join('');
            return '<tr><td data-label="Day">' + esc(L.fmtDate(r.day)) + '<br><span class="lcy-muted">' + esc((r.startedAt || '').slice(11, 16)) + '</span></td>'
              + '<td data-label="Sent by">' + (r.source === 'cron' ? 'Scheduled job' : 'Page-load fallback') + (r.finishedAt ? '' : '<br><span class="lcy-muted">did not finish</span>') + '</td>'
              + '<td data-label="People">' + r.people + '</td><td data-label="Who got what">' + (who || '<span class="lcy-muted">nobody needed one</span>') + '</td></tr>';
          }).join('') + '</tbody></table></div>';
      }
      box.innerHTML = html;
      deskState();
    });
  }

  /** Desktop pop-ups need the browser's permission: say where it stands, offer to turn it on. */
  function deskState() {
    var el = $id('subDeskState');
    if (!el) { return; }
    if (!('Notification' in window)) { el.textContent = 'This browser cannot show desktop pop-ups.'; return; }
    if (Notification.permission === 'granted') { el.innerHTML = '<i class="fa-solid fa-desktop"></i> Desktop pop-ups are on for this browser.'; return; }
    if (Notification.permission === 'denied') { el.textContent = 'Desktop pop-ups are blocked for this site in your browser settings.'; return; }
    el.innerHTML = '<button type="button" class="wd-btn wd-btn--ghost wd-btn--sm" id="subDeskOn"><i class="fa-solid fa-desktop"></i> Turn on desktop pop-ups</button>';
    $id('subDeskOn').addEventListener('click', function () { Notification.requestPermission().then(deskState); });
  }

  /* ------------------------------------------------------------ the panel */
  function showPanel(title, body, foot, locked) {
    $id('subModalTitle').textContent = title;
    $id('subModalBody').innerHTML = body;
    $id('subModalBody').scrollTop = 0;
    $id('subModalFoot').innerHTML = foot;
    $('#subModal').modal('show');
    var bs = $('#subModal').data('bs.modal');
    bs.options.backdrop = locked ? 'static' : true;
    bs.options.keyboard = !locked;
  }
  var plainClose = false;   // our own close: nothing to step back through, nothing to ask
  var formBack = null;      // the open form's way back (fn), or null = close
  var formStart = '';       // what the open form held when it opened
  function closePanel() { openId = 0; plainClose = true; $('#subModal').modal('hide'); }

  function fact(label, value) { return value ? '<div><dt>' + esc(label) + '</dt><dd>' + value + '</dd></div>' : ''; }

  function openItem(id) {
    openId = id;
    L.post('item', { id: id }).then(function (res) {
      if (res.status !== 'ok') { alert(res.msg); return; }
      var i = res.item, h = '';
      var big;
      if (i.status === 'cancelled') { big = '<div class="sub-count sub-count--cancelled"><b>Cancelled</b><span>No reminders. Resume tracking to renew it.</span></div>'; }
      else if (noExp(i.category)) { big = '<div class="sub-count sub-count--none"><b>Never expires</b><span>Keeps its logins in one place. No reminders.</span></div>'; }
      else if (i.days === null) { big = '<div class="sub-count sub-count--none"><b>No expiry date</b><span>Add one so reminders can start.</span></div>'; }
      else {
        var n = i.days < 0 ? -i.days : i.days;
        big = '<div class="sub-count sub-count--' + i.tone + '"><b>' + (i.days === 0 ? 'Today' : n) + '</b><span>'
          + (i.days === 0 ? 'expires today' : (n === 1 ? 'day' : 'days') + (i.days < 0 ? ' since it expired' : ' left'))
          + '<br>' + esc(L.fmtDate(i.expiresOn)) + (i.cycle ? ' · ' + esc(i.cycleLabel.toLowerCase()) : '') + '</span></div>';
      }
      h += '<div class="sub-top">' + big + '<div class="sub-top__btns">'
        + (i.status === 'active' ? (noExp(i.category) ? '' : '<button type="button" class="wd-btn wd-btn--primary" data-act="renew"><i class="fa-solid fa-check"></i> Mark renewed</button>') : '<button type="button" class="wd-btn wd-btn--primary" data-act="resume"><i class="fa-solid fa-rotate-left"></i> Resume tracking</button>')
        + (i.renewUrl ? '<a class="wd-btn wd-btn--ghost" href="' + esc(i.renewUrl) + '" target="_blank" rel="noopener"><i class="fa-solid fa-arrow-up-right-from-square"></i> Renewal page</a>' : '')
        + '</div></div>';

      if (i.eligibility) {
        var el = i.eligibility;
        h += '<div class="sub-elig sub-elig--' + (el.canBid ? 'yes' : 'no') + '"><b>' + (el.canBid ? 'Eligible to bid' : 'Not eligible to bid') + '</b> '
          + esc(el.canBid ? (el.until ? 'until ' + L.fmtDate(el.until) + (el.limitedBy ? ' (limited by ' + el.limitedBy + ')' : '') : '— no expiry dates entered yet')
            : (el.expired.length ? 'expired: ' + el.expired.join(', ') : 'the certificate has expired')) + '</div>';
      }

      // if it lapses
      var lapse = '';
      if (i.impact) { lapse += '<p>' + esc(i.impact) + '</p>'; }
      if (i.children.length) { lapse += '<p class="lcy-muted">Needed by: ' + i.children.map(function (c) { return '<a href="#" data-open="' + c.id + '">' + esc(c.name) + '</a>'; }).join(', ') + '</p>'; }
      if (i.parent) { lapse += '<p class="lcy-muted">Depends on: <a href="#" data-open="' + i.parentId + '">' + esc(i.parent) + '</a></p>'; }
      if (lapse) { h += '<h4 class="sub-h">If it lapses</h4><div class="sub-lapse">' + lapse + '</div>'; }

      // reminders
      var r = i.reminders, rem;
      if (i.status !== 'active') { rem = 'No reminders while it is cancelled.'; }
      else if (!i.expiresOn) { rem = 'No reminders: there is no expiry date.'; }
      else if (!r.people.length) { rem = 'Nobody will be reminded until it expires — choose an owner.'; }
      else {
        rem = (r.active ? 'Reminding ' : 'Daily reminders from ' + L.fmtDate(r.from) + ' to ') + r.people.join(', ') + (r.active ? ' every day until it is marked renewed.' : '.')
          + ' ' + (r.withApp === r.people.length ? '' : (r.withApp === 0 ? 'None of them has' : (r.withApp === 1 ? '1 of them has' : r.withApp + ' of them have')) + ' the WeDo app; the others see it on the website.');
      }
      if (!noExp(i.category)) h += '<h4 class="sub-h">Reminders</h4><p class="sub-remline' + (r.problems.length ? ' sub-remline--warn' : '') + '"><i class="fa-solid fa-bell"></i> ' + esc(rem)
        + (r.problems.length ? '<br><b>' + esc(r.problems.join('; ').replace(/^./, function (c) { return c.toUpperCase(); })) + '.</b>' : '') + '</p>';

      // PhilGEPS documents
      if (i.requirements) {
        h += '<h4 class="sub-h">Eligibility documents <button type="button" class="wd-btn wd-btn--ghost wd-btn--sm" data-act="reqadd"><i class="fa-solid fa-plus"></i> Add</button></h4>';
        h += i.requirements.length ? '<ul class="sub-reqs">' + i.requirements.map(function (q) {
          var files = i.files.filter(function (f) { return f.reqId === q.id; });
          return '<li><div><b>' + esc(q.name) + '</b><br><span class="lcy-muted">' + (q.expiresOn ? 'Expires ' + esc(L.fmtDate(q.expiresOn)) : 'Does not expire / not entered')
            + (q.issuedOn ? ' · issued ' + esc(L.fmtDate(q.issuedOn)) : '') + '</span>'
            + (files.length ? '<br>' + files.map(fileLink).join(' ') : '') + '</div>'
            + '<div class="sub-reqs__end">' + (q.expiresOn ? duePill(q.tone, q.days) : '')
            + '<button type="button" class="wd-btn wd-btn--ghost wd-btn--sm" data-reqrenew="' + q.id + '"><i class="fa-solid fa-check"></i> Renewed</button>'
            + '<button type="button" class="sub-x" data-reqedit="' + q.id + '" title="Edit" aria-label="Edit ' + esc(q.name) + '"><i class="fa-solid fa-pen"></i></button></div></li>';
        }).join('') + '</ul>' : empty('No documents listed.');
      }

      // details
      h += '<h4 class="sub-h">Details</h4><dl class="lcy-facts">'
        + fact('Kind', esc(i.categoryLabel)) + fact('Company', esc(i.company)) + fact('Provider', esc(i.provider)) + fact('Plan', esc(i.plan))
        + fact('Account / login', esc(i.accountRef)) + fact('Cost', i.cost !== null ? esc(money(i.cost) + ' · ' + i.cycleLabel.toLowerCase()) : '')
        + (noExp(i.category) ? '' : fact('Renews', i.category === 'philgeps' ? 'Manually' : (i.autoRenew ? 'Automatically' : 'Manually')) + fact('Payment', esc(i.paymentNote)))
        + fact('Owner', esc(i.owner || 'No owner')) + fact('Watchers', esc(i.watcherNames.join(', ')))
        + (noExp(i.category) ? '' : fact('Reminders start', i.notifyDays + ' days before expiry')) + '</dl>';
      if (i.notes) { h += '<h4 class="sub-h">Notes</h4><p class="sub-notes">' + esc(i.notes) + '</p>'; }
      h += contactsHtml(i) + vaultHtml(i) + networkHtml(i);

      // files
      var loose = i.files.filter(function (f) { return !f.reqId; });
      h += '<h4 class="sub-h">Receipts and files</h4>' + (loose.length ? '<div class="sub-files">' + loose.map(fileLink).join('') + '</div>' : '<p class="lcy-muted">None yet. A receipt added with Mark renewed lands here.</p>')
        + '<form class="sub-upload" id="subUpload"><select class="wd-select" name="kind">' + Object.keys(look.fileKinds).map(function (k) { return '<option value="' + k + '">' + esc(look.fileKinds[k]) + '</option>'; }).join('') + '</select>'
        + '<label class="wd-btn wd-btn--ghost wd-btn--sm"><i class="fa-solid fa-paperclip"></i> Attach file<input type="file" name="file" accept=".pdf,.jpg,.jpeg,.png"></label></form>';

      // history
      if (!noExp(i.category) || i.renewals.length) h += '<h4 class="sub-h">Renewal history</h4>' + (i.renewals.length ? '<ul class="lcy-timeline sub-history">' + i.renewals.map(function (x) {
        return '<li class="is-hired"><div class="t-date">' + esc(L.fmtDateTime(x.at)) + ' · ' + esc(x.by) + '</div><div class="t-what">' + (x.what ? esc(x.what) + ': ' : '')
          + (x.oldExpiry ? esc(L.fmtDate(x.oldExpiry)) + ' → ' : 'until ') + esc(L.fmtDate(x.newExpiry)) + '</div><div class="t-note">'
          + esc([x.amount !== null ? money(x.amount) + ' paid' + (x.paidOn ? ' on ' + L.fmtDate(x.paidOn) : '') : '', x.reference ? 'ref ' + x.reference : '', x.notes].filter(Boolean).join(' · ')) + '</div></li>';
      }).join('') + '</ul>' : '<p class="lcy-muted">Not renewed in WeDo yet.</p>');

      var foot = '<div class="sub-footmore">'
        + (i.status === 'active' ? '<button type="button" class="wd-btn wd-btn--ghost wd-btn--sm" data-act="cancel">Stop tracking</button>' : '')
        + '<button type="button" class="wd-btn wd-btn--ghost wd-btn--sm sub-danger" data-act="delete">Delete</button></div>'
        + '<button type="button" class="wd-btn wd-btn--ghost" data-act="edit"><i class="fa-solid fa-pen"></i> Edit</button>'
        + (i.status === 'active' && !noExp(i.category) ? '<button type="button" class="wd-btn wd-btn--primary" data-act="renew"><i class="fa-solid fa-check"></i> Mark renewed</button>' : '');
      showPanel(i.name, h, foot, false);

      var root = document.getElementById('subModal');
      each(root, '[data-act]', function (b) {
        b.addEventListener('click', function () {
          var a = b.getAttribute('data-act');
          if (a === 'renew') { renewForm(i.id, 0, i); }
          if (a === 'edit') { itemForm(i); }
          if (a === 'reqadd') { reqForm(i, null); }
          if (a === 'resume') { simple('item_resume', { id: i.id }, 'Tracking resumed.'); }
          if (a === 'cancel' && confirm('Stop tracking ' + i.name + '? Reminders stop; the history is kept and you can resume later.')) { simple('item_cancel', { id: i.id }); }
          if (a === 'delete' && confirm('Delete ' + i.name + ' with its documents, files and renewal history? This cannot be undone.\n\nIf it was simply cancelled, use Stop tracking instead.')) {
            L.post('item_delete', { id: i.id }).then(function (res) { if (res.status !== 'ok') { alert(res.msg); return; } closePanel(); load(); });
          }
        });
      });
      each(root, '[data-reqrenew]', function (b) { b.addEventListener('click', function () { renewForm(i.id, +b.getAttribute('data-reqrenew'), i); }); });
      each(root, '[data-reqedit]', function (b) {
        b.addEventListener('click', function () { reqForm(i, i.requirements.filter(function (q) { return q.id === +b.getAttribute('data-reqedit'); })[0]); });
      });
      each($id('subModalBody'), 'a[data-open]', function (a) { a.addEventListener('click', function (ev) { ev.preventDefault(); openItem(+a.getAttribute('data-open')); }); });
      each($id('subModalBody'), '[data-delfile]', function (b) {
        b.addEventListener('click', function () {
          if (!confirm('Remove this file?')) { return; }
          L.post('file_delete', { fileId: b.getAttribute('data-delfile') }).then(function (res) { if (res.status !== 'ok') { alert(res.msg); return; } openItem(i.id); });
        });
      });
      wireVault(i);
      wireNet(i);
      var up = $id('subUpload');
      up.elements.file.addEventListener('change', function () {
        if (!up.elements.file.files.length) { return; }
        postForm('file_add', up, { id: i.id }).then(function (res) { if (res.status !== 'ok') { alert(res.msg); return; } openItem(i.id); });
      });
    });
  }

  /* ------------------------------------------------------------ logins vault */
  var VAULT_HIDE_MS = 30000;   // a shown password hides itself again
  var vaultTimers = [];
  function vaultHtml(i) {
    var v = i.vault;
    if (!v) { return ''; }
    var h = '<h4 class="sub-h">Logins' + (v.can && !v.locked ? ' <button type="button" class="wd-btn wd-btn--ghost wd-btn--sm" data-act="credadd"><i class="fa-solid fa-plus"></i> Add</button>' : '') + '</h4>';
    if (!v.can) {
      return h + '<p class="lcy-muted sub-vault-note"><i class="fa-solid fa-lock"></i> ' + (v.count
        ? esc(plural(v.count, 'saved login')) + '. Seeing them needs the Subscription logins right.'
        : 'No saved logins.') + '</p>';
    }
    if (v.locked) {
      return h + '<p class="sub-remline sub-remline--warn"><i class="fa-solid fa-lock"></i> The logins vault is locked on this server: its key (sub_vault_key in config.local.php) is not set up.</p>';
    }
    if (!v.creds.length) {
      h += '<p class="lcy-muted">No saved logins. Add the registrar, hosting or portal account so whoever renews can sign in. Passwords are stored encrypted and every view is logged.</p>';
    } else {
      h += '<ul class="sub-creds">' + v.creds.map(function (c) {
        return '<li class="sub-cred" data-cred="' + c.id + '">'
          + '<div class="sub-cred__head"><b>' + esc(c.label) + '</b>'
          + (c.url ? (/^https?:\/\//i.test(c.url)
              ? ' <a href="' + esc(c.url) + '" target="_blank" rel="noopener noreferrer" class="sub-cred__link"><i class="fa-solid fa-arrow-up-right-from-square"></i> Sign-in page</a>'
              : ' <span class="sub-cred__link sub-cred__addr"><i class="fa-solid fa-network-wired"></i> ' + esc(c.url) + '</span>') : '')
          + '<span class="sub-cred__tools"><button type="button" class="sub-x" data-credit="' + c.id + '" title="Edit" aria-label="Edit ' + esc(c.label) + '"><i class="fa-solid fa-pen"></i></button></span></div>'
          + (c.unreadable ? '<p class="sub-remline sub-remline--warn">This login cannot be read with this server\'s key. Edit it and enter it again.</p>' : '')
          + (c.username ? '<div class="sub-cred__row"><span class="sub-cred__k">Username</span><span class="sub-cred__v">' + esc(c.username) + '</span>'
            + '<button type="button" class="wd-btn wd-btn--ghost wd-btn--sm" data-copyuser="' + esc(c.username) + '"><i class="fa-regular fa-copy"></i><span class="sub-hide-sm"> Copy</span></button></div>' : '')
          + (c.hasSecret ? '<div class="sub-cred__row"><span class="sub-cred__k">Password</span><span class="sub-cred__v sub-cred__secret" data-secret>••••••••••</span>'
            + '<button type="button" class="wd-btn wd-btn--ghost wd-btn--sm" data-credshow="' + c.id + '"><i class="fa-regular fa-eye"></i><span class="sub-hide-sm"> Show</span></button>'
            + '<button type="button" class="wd-btn wd-btn--ghost wd-btn--sm" data-credcopy="' + c.id + '"><i class="fa-regular fa-copy"></i><span class="sub-hide-sm"> Copy</span></button></div>' : '')
          + (c.hasNotes ? '<div class="sub-cred__notes lcy-hidden" data-notes></div>' + (c.hasSecret ? '' : '<button type="button" class="wd-btn wd-btn--ghost wd-btn--sm" data-credshow="' + c.id + '"><i class="fa-regular fa-eye"></i> Show notes</button>') : '')
          + '</li>';
      }).join('') + '</ul>';
    }
    if (v.log.length) {
      h += '<details class="sub-credlog"><summary>Access log</summary><ul>' + v.log.map(function (l) {
        return '<li><b>' + esc(l.by) + '</b> ' + esc(l.action.toLowerCase()) + ' ' + esc(l.label) + ' <span class="lcy-muted">· ' + esc(L.fmtDateTime(l.at)) + '</span></li>';
      }).join('') + '</ul></details>';
    }
    return h;
  }

  /** Copy text: the async clipboard where allowed, else a hidden textarea. */
  function copyText(text) {
    if (navigator.clipboard && window.isSecureContext) {
      return navigator.clipboard.writeText(text).then(function () { return true; }, function () { return legacyCopy(text); });
    }
    return Promise.resolve(legacyCopy(text));
  }
  function legacyCopy(text) {
    var t = document.createElement('textarea');
    t.value = text;
    t.setAttribute('readonly', '');
    t.style.position = 'fixed';
    t.style.opacity = '0';
    document.body.appendChild(t);
    t.select();
    var ok = false;
    try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
    t.remove();
    return ok;
  }
  function flash(btn, text) {
    var old = btn.innerHTML;
    btn.innerHTML = '<i class="fa-solid fa-check"></i> ' + esc(text);
    btn.disabled = true;
    setTimeout(function () { btn.innerHTML = old; btn.disabled = false; }, 1600);
  }

  function wireVault(i) {
    vaultTimers.forEach(clearTimeout);
    vaultTimers = [];
    var body = $id('subModalBody');
    each(body, '[data-act="credadd"]', function (b) { b.addEventListener('click', function () { credForm(i, null); }); });
    each(body, '[data-copyuser]', function (b) {
      b.addEventListener('click', function () { copyText(b.getAttribute('data-copyuser')).then(function (ok) { flash(b, ok ? 'Copied' : 'Could not copy'); }); });
    });
    each(body, '[data-credshow]', function (b) {
      b.addEventListener('click', function () {
        var li = b.closest('[data-cred]'), sec = li.querySelector('[data-secret]'), notes = li.querySelector('[data-notes]');
        if (li.classList.contains('is-shown')) { hideCred(li); return; }
        L.post('cred_reveal', { id: b.getAttribute('data-credshow'), why: 'view' }).then(function (res) {
          if (res.status !== 'ok') { alert(res.msg); return; }
          li.classList.add('is-shown');
          if (sec) { sec.textContent = res.cred.secret || '(no password)'; }
          if (notes && res.cred.notes) { notes.textContent = res.cred.notes; notes.classList.remove('lcy-hidden'); }
          each(li, '[data-credshow]', function (x) { x.__shown = x.innerHTML; x.innerHTML = '<i class="fa-regular fa-eye-slash"></i><span class="sub-hide-sm"> Hide</span>'; });
          vaultTimers.push(setTimeout(function () { hideCred(li); }, VAULT_HIDE_MS));
        });
      });
    });
    each(body, '[data-credcopy]', function (b) {
      b.addEventListener('click', function () {
        L.post('cred_reveal', { id: b.getAttribute('data-credcopy'), why: 'copy' }).then(function (res) {
          if (res.status !== 'ok') { alert(res.msg); return; }
          copyText(res.cred.secret).then(function (ok) { flash(b, ok ? 'Copied' : 'Could not copy'); });
        });
      });
    });
    each(body, '[data-credit]', function (b) {
      b.addEventListener('click', function () {
        L.post('cred_reveal', { id: b.getAttribute('data-credit'), why: 'edit' }).then(function (res) {
          if (res.status !== 'ok') { alert(res.msg); return; }
          credForm(i, res.cred);
        });
      });
    });
  }
  function hideCred(li) {
    if (!li.isConnected) { return; }
    li.classList.remove('is-shown');
    var sec = li.querySelector('[data-secret]'), notes = li.querySelector('[data-notes]');
    if (sec) { sec.textContent = '••••••••••'; }
    if (notes) { notes.textContent = ''; notes.classList.add('lcy-hidden'); }
    each(li, '[data-credshow]', function (x) { if (x.__shown) { x.innerHTML = x.__shown; } });
  }

  var CRED_LABELS = { domain: ['Registrar account', 'DNS / Cloudflare'], hosting: ['cPanel', 'Hosting account', 'FTP', 'Database'],
    security: ['Security dashboard', 'Vendor account'], philgeps: ['PhilGEPS portal', 'Authorized user'],
    infra: ['Server SSH', 'Root / admin', 'Database', 'Control panel', 'API key'] };
  function genPassword() {
    var chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789!@#$%^&*-_=+', out = '', a = new Uint32Array(20);
    crypto.getRandomValues(a);
    for (var k = 0; k < a.length; k++) { out += chars.charAt(a[k] % chars.length); }
    return out;
  }
  function credForm(i, c) {
    c = c || {};
    var labels = (CRED_LABELS[i.category] || []).concat(['Other']);
    var html = field('Name', input('label', c.label || (c.id ? '' : labels[0]), 'text', ' maxlength="100" required list="subCredLabels"')
        + '<datalist id="subCredLabels">' + labels.map(function (l) { return '<option value="' + esc(l) + '">'; }).join('') + '</datalist>', 'which account this is')
      + field('Sign-in page or IP', input('url', c.url || (c.id ? '' : i.renewUrl || ''), 'text', ' maxlength="255" autocomplete="off" placeholder="https://… or 192.168.1.1"'))
      + field('Username or e-mail', input('username', c.username || (c.id ? '' : i.accountRef || ''), 'text', ' maxlength="255" autocomplete="off" autocapitalize="off" spellcheck="false"'))
      + field('Password', '<div class="sub-pass">' + input('secret', c.secret || '', 'password', ' maxlength="1000" autocomplete="new-password" spellcheck="false"')
        + '<button type="button" class="wd-btn wd-btn--ghost" id="subPassEye" aria-label="Show password"><i class="fa-regular fa-eye"></i></button>'
        + '<button type="button" class="wd-btn wd-btn--ghost" id="subPassGen" title="Make a strong password"><i class="fa-solid fa-wand-magic-sparkles"></i><span class="sub-hide-sm"> Generate</span></button></div>',
        c.id ? 'clear it to remove the password' : '')
      + field('Notes', '<textarea class="wd-textarea" rows="3" name="notes" maxlength="2000" placeholder="2FA phone, recovery codes, security answers…">' + esc(c.notes || '') + '</textarea>', 'encrypted too')
      + (c.id ? '<p><button type="button" class="wd-btn wd-btn--ghost wd-btn--sm sub-danger" id="subCredDel"><i class="fa-solid fa-trash"></i> Delete this login</button></p>' : '')
      + '<p class="lcy-muted"><i class="fa-solid fa-lock"></i> Stored encrypted. Only people with the Subscription logins right can see it, and every view or copy is logged.</p>';
    formPanel(c.id ? 'Edit login' : 'Add login', html, 'cred_save', { itemId: i.id, id: c.id || '' }, 'Save login', function () {
      openItem(i.id);
    }, function () { openItem(i.id); });
    var pass = $id('subForm').elements.secret;
    $id('subPassEye').addEventListener('click', function () {
      pass.type = pass.type === 'password' ? 'text' : 'password';
      this.innerHTML = '<i class="fa-regular ' + (pass.type === 'password' ? 'fa-eye' : 'fa-eye-slash') + '"></i>';
    });
    $id('subPassGen').addEventListener('click', function () {
      if (pass.value && !confirm('Replace the password with a new one? Change it at the provider too.')) { return; }
      pass.value = genPassword();
      pass.type = 'text';
      $id('subPassEye').innerHTML = '<i class="fa-regular fa-eye-slash"></i>';
    });
    if ($id('subCredDel')) {
      $id('subCredDel').addEventListener('click', function () {
        if (!confirm('Delete the saved login ' + c.label + '? This cannot be undone.')) { return; }
        L.post('cred_delete', { id: c.id }).then(function (res) { if (res.status !== 'ok') { alert(res.msg); return; } openItem(i.id); });
      });
    }
  }

  function fileLink(f) {
    var url = BOOT.fileUrl + '?id=' + f.id;
    return '<span class="sub-file"><a href="' + url + '" target="_blank" rel="noopener" data-file><i class="fa-solid ' + (/\.pdf$/i.test(f.name) ? 'fa-file-pdf' : 'fa-file-image') + '"></i> '
      + esc(f.name || f.kindLabel) + '</a> <span class="lcy-muted">' + esc(f.kindLabel) + '</span><button type="button" class="sub-x" data-delfile="' + f.id + '" aria-label="Remove file">&times;</button></span>';
  }

  /** A quick action that needs no form; reloads the panel and the overview. */
  function simple(action, payload) {
    L.post(action, payload).then(function (res) {
      if (res.status !== 'ok') { alert(res.msg); return; }
      load();
      openItem(payload.id);
    });
  }

  /** multipart POST of a form (files included) + extra fields */
  function postForm(action, form, extra) {
    var fd = new FormData(form);
    fd.append('action', action);
    fd.append('token', BOOT.token || '');
    Object.keys(extra || {}).forEach(function (k) {
      var v = extra[k];
      if (Array.isArray(v)) { v.forEach(function (x) { fd.append(k + '[]', x); }); } else if (v !== undefined && v !== null) { fd.append(k, v); }
    });
    var f = form.querySelector('input[type=file]');
    if (f && f.files.length && BOOT.maxUpload && f.files[0].size > BOOT.maxUpload) {
      return Promise.resolve({ status: 'error', msg: 'That file is too large for the server (' + Math.round(BOOT.maxUpload / 1048576) + ' MB at most).' });
    }
    return fetch(BOOT.endpoint, { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json().catch(function () { return { status: 'error', msg: 'Unexpected answer from the server.' }; }); })
      .catch(function () { return { status: 'error', msg: 'Could not reach the server — check your connection.' }; });
  }

  /* ------------------------------------------------------------ forms */
  function field(label, ctl, help) {
    return '<div class="wd-field"><label>' + esc(label) + (help ? ' <span class="lcy-muted">' + esc(help) + '</span>' : '') + '</label>' + ctl + '</div>';
  }
  function input(name, value, type, extra) {
    return '<input class="wd-input" type="' + (type || 'text') + '" name="' + name + '" value="' + esc(value === null || value === undefined ? '' : value) + '"' + (extra || '') + '>';
  }
  function select(name, opts, value) {
    return '<select class="wd-select" name="' + name + '">' + opts.map(function (o) {
      return '<option value="' + esc(o[0]) + '"' + (String(o[0]) === String(value === null || value === undefined ? '' : value) ? ' selected' : '') + '>' + esc(o[1]) + '</option>';
    }).join('') + '</select>';
  }

  /** Shows a form in the panel; submit posts it (multipart) and calls done(res). action may be a function(form) -> res to check it here instead. */
  function formPanel(title, html, action, extra, submitText, done, back) {
    showPanel(title, '<form id="subForm" autocomplete="off">' + html + '<p class="lcy-modal-error" id="subFormErr" role="alert"></p><button type="submit" class="lcy-hidden" tabindex="-1" aria-hidden="true"></button></form>',
      '<button type="button" class="wd-btn wd-btn--ghost" id="subFormBack">' + (back ? 'Back' : 'Cancel') + '</button>'
      + '<button type="button" class="wd-btn wd-btn--primary" id="subFormGo"><i class="fa-solid fa-check"></i> ' + esc(submitText || 'Save') + '</button>', true);
    var f = $id('subForm');
    formBack = back || null;
    formStart = $(f).serialize();
    // Cancel / Back, Esc and the phone's Back button all go through hide.bs.modal: one level back, asking first
    $id('subFormBack').addEventListener('click', function () { $('#subModal').modal('hide'); });
    function go() {
      var b = $id('subFormGo');
      b.disabled = true;
      $id('subFormErr').textContent = '';
      var sent = typeof action === 'function' ? Promise.resolve(action(f)) : postForm(action, f, typeof extra === 'function' ? extra(f) : extra);
      sent.then(function (res) {
        b.disabled = false;
        if (res.status !== 'ok') { $id('subFormErr').textContent = res.msg; return; }
        done(res);
      });
    }
    f.addEventListener('submit', function (ev) { ev.preventDefault(); go(); });
    $id('subFormGo').addEventListener('click', go);
    return f;
  }

  /* ------------------------------------------------------------ contacts and IP addresses
     Contacts: who to call about an item. IP addresses: an item's IPv4 blocks and what each usable
     address is for; free ones are worked out from the block, not stored. Neither holds a password,
     so the Subscriptions right is enough. Both can be pasted straight from the team's sheet. */
  function ipInt(s) {
    var m = /^(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})$/.exec(String(s || '').trim());
    if (!m || m.slice(1).some(function (x) { return +x > 255; })) { return null; }
    return ((+m[1] << 24) >>> 0) + (+m[2] << 16) + (+m[3] << 8) + (+m[4]);
  }
  function intIp(n) { return [n >>> 24, (n >>> 16) & 255, (n >>> 8) & 255, n & 255].join('.'); }
  /** Same rules as sub_parse_cidr(): {cidr, mask, first, last, broadcast, usable} plus error when it is not a usable block. */
  function blockMath(text) {
    var t = String(text || '').replace(/\s+/g, ''), m = /^([\d.]+)\/(\d{1,2})$/.exec(t);
    if (!t) { return { error: '' }; }
    if (!m) { return { error: ipInt(t) !== null ? 'Add the block size after the address, e.g. ' + t + '/28.' : 'Enter the block as address/size, e.g. 126.209.8.32/28.' }; }
    var ip = ipInt(m[1]), p = +m[2];
    if (ip === null) { return { error: m[1] + ' is not an IPv4 address.' }; }
    if (p < 22 || p > 32) { return { error: 'Blocks from /22 to /32 only.' }; }
    var mask = (0xFFFFFFFF << (32 - p)) >>> 0, net = (ip & mask) >>> 0, bc = (net | (~mask >>> 0)) >>> 0, small = p >= 31;
    var b = { cidr: intIp(net) + '/' + p, mask: intIp(mask), first: small ? net : net + 1, last: small ? bc : bc - 1, broadcast: small ? '' : intIp(bc) };
    b.usable = b.last - b.first + 1;
    if (net !== ip) { b.error = m[1] + '/' + p + ' does not start a block. Did you mean ' + b.cidr + '?'; }
    return b;
  }
  /** "126.209.8.39" .. "126.209.8.46" -> ".46" (the part that differs) */
  function tailOf(a, b) { var x = a.split('.'), y = b.split('.'), k = 0; while (k < 3 && x[k] === y[k]) { k++; } return '.' + y.slice(k).join('.'); }
  function telHref(p) { return p.replace(/\s*(ext|loc|local)\.?\s*(\d+)$/i, ',$2').replace(/[^\d+,]/g, ''); }

  function contactLine(c, editable) {
    return '<li class="sub-contact"><div class="sub-contact__who"><b>' + esc(c.name) + '</b>' + (c.role ? ' <span class="lcy-muted">· ' + esc(c.role) + '</span>' : '')
      + (c.notes ? '<br><span class="lcy-muted">' + esc(c.notes) + '</span>' : '') + '</div><div class="sub-contact__how">'
      + (c.phone ? '<a class="wd-btn wd-btn--ghost wd-btn--sm" href="tel:' + esc(telHref(c.phone)) + '"><i class="fa-solid fa-phone"></i> ' + esc(c.phone) + '</a>' : '')
      + (c.email ? '<a class="wd-btn wd-btn--ghost wd-btn--sm" href="mailto:' + esc(c.email) + '"><i class="fa-regular fa-envelope"></i> ' + esc(c.email) + '</a>' : '')
      + (editable ? '<button type="button" class="sub-x" data-contact="' + c.id + '" title="Edit" aria-label="Edit ' + esc(c.name) + '"><i class="fa-solid fa-pen"></i></button>' : '')
      + '</div></li>';
  }
  function contactsHtml(i) {
    if (!i.netReady) { return ''; }
    var h = '<h4 class="sub-h">Contacts <span class="sub-h__btns">'
      + '<button type="button" class="wd-btn wd-btn--ghost wd-btn--sm" data-net="contactpaste"><i class="fa-solid fa-paste"></i> Paste</button>'
      + '<button type="button" class="wd-btn wd-btn--ghost wd-btn--sm" data-net="contactadd"><i class="fa-solid fa-plus"></i> Add</button></span></h4>';
    if (!i.contacts.length) { return h + '<p class="lcy-muted">Who to call about it: the support line, an account manager, the building admin.</p>'; }
    return h + '<ul class="sub-contacts">' + i.contacts.map(function (c) { return contactLine(c, true); }).join('') + '</ul>';
  }

  function networkHtml(i) {
    if (!i.netReady || (!i.network.length && i.category !== 'infra' && i.category !== 'hosting')) { return ''; }
    var h = '<h4 class="sub-h">IP addresses <button type="button" class="wd-btn wd-btn--ghost wd-btn--sm" data-net="blockadd"><i class="fa-solid fa-plus"></i> Add block</button></h4>';
    if (!i.network.length) { return h + '<p class="lcy-muted">Add the block your provider gave you (e.g. 126.209.8.32/28) and note what each address is used for.</p>'; }
    return h + i.network.map(function (b) {
      var c = b.counts;
      return '<div class="sub-block"><div class="sub-block__head"><div><b>' + esc(b.cidr) + '</b>' + (b.label ? ' <span class="lcy-muted">' + esc(b.label) + '</span>' : '')
        + '<div class="sub-block__facts">Mask ' + esc(b.mask) + (b.gateway ? ' · Gateway ' + esc(b.gateway) : '')
        + ' · Usable ' + esc(b.first) + (b.usable > 1 ? '–' + esc(tailOf(b.first, b.last)) : '') + ' (' + b.usable + ')'
        + (b.broadcast ? ' · Broadcast ' + esc(b.broadcast) : '') + (b.dns ? ' · DNS ' + esc(b.dns) : '') + '</div></div>'
        + '<button type="button" class="sub-x" data-block="' + b.id + '" title="Edit block" aria-label="Edit ' + esc(b.cidr) + '"><i class="fa-solid fa-pen"></i></button></div>'
        + '<div class="sub-block__counts">' + pill('ok', c.used + ' in use') + (c.reserved ? pill('info', c.reserved + ' reserved') : '')
        + (c.conflict ? pill('danger', c.conflict + (c.conflict === 1 ? ' conflict' : ' conflicts')) : '') + pill('info', c.free + ' free') + '</div>'
        + '<ul class="sub-ips">' + b.rows.map(function (r) {
          if (r.gateway) { return '<li class="sub-ip sub-ip--gw"><span class="sub-ip__addr">' + esc(r.ip) + '</span><span class="sub-ip__what lcy-muted">Gateway</span></li>'; }
          if (r.free) {
            return '<li class="sub-ip sub-ip--free"><span class="sub-ip__addr">' + esc(r.from) + (r.count > 1 ? '–' + esc(tailOf(r.from, r.to)) : '') + '</span>'
              + '<span class="sub-ip__what lcy-muted">' + (r.count > 1 ? r.count + ' free' : 'free') + '</span>'
              + '<button type="button" class="wd-btn wd-btn--ghost wd-btn--sm" data-ipnew="' + b.id + '" data-ip="' + esc(r.from) + '">Assign</button></li>';
          }
          return '<li class="sub-ip sub-ip--' + esc(r.state) + '"><span class="sub-ip__addr">' + esc(r.ip) + '</span><span class="sub-ip__what">' + esc(r.note || r.stateLabel)
            + (r.credLabel ? ' <span class="lcy-muted sub-ip__login"><i class="fa-solid fa-key"></i> ' + esc(r.credLabel) + '</span>' : '') + '</span>'
            + (r.state !== 'used' ? pill(r.state === 'conflict' ? 'danger' : 'info', r.stateLabel) : '')
            + '<button type="button" class="sub-x" data-ipedit="' + b.id + '" data-ip="' + esc(r.ip) + '" title="Edit" aria-label="Edit ' + esc(r.ip) + '"><i class="fa-solid fa-pen"></i></button></li>';
        }).join('') + '</ul></div>';
    }).join('');
  }

  function wireNet(i) {
    var root = $id('subModalBody');
    var blockOf = function (id) { return i.network.filter(function (b) { return b.id === +id; })[0]; };
    each(root, '[data-net]', function (b) {
      b.addEventListener('click', function () {
        var a = b.getAttribute('data-net');
        if (a === 'contactadd') { contactForm(i, null); }
        if (a === 'contactpaste') { contactPaste(i); }
        if (a === 'blockadd') { blockForm(i, null); }
      });
    });
    each(root, '[data-contact]', function (b) {
      b.addEventListener('click', function () { contactForm(i, i.contacts.filter(function (c) { return c.id === +b.getAttribute('data-contact'); })[0]); });
    });
    each(root, '[data-block]', function (b) { b.addEventListener('click', function () { blockForm(i, blockOf(b.getAttribute('data-block'))); }); });
    each(root, '[data-ipnew],[data-ipedit]', function (b) {
      b.addEventListener('click', function () {
        var editing = b.hasAttribute('data-ipedit'), blk = blockOf(b.getAttribute(editing ? 'data-ipedit' : 'data-ipnew')), ip = b.getAttribute('data-ip');
        ipForm(i, blk, blk.rows.filter(function (r) { return r.ip === ip; })[0] || { ip: ip, state: 'used', note: '' }, editing);
      });
    });
  }

  function contactForm(i, c) {
    var editing = !!c;
    c = c || {};
    var html = field('Name', input('name', c.name, 'text', ' maxlength="100" required placeholder="Jen, Support line, Building admin"'))
      + field('Role', input('role', c.role, 'text', ' maxlength="100" placeholder="Account manager, Technical support"'), 'optional')
      + '<div class="sub-2col">' + field('Phone', input('phone', c.phone, 'tel', ' maxlength="50" placeholder="0917 123 4567"'))
      + field('E-mail', input('email', c.email, 'email', ' maxlength="150"')) + '</div>'
      + field('Notes', input('notes', c.notes, 'text', ' maxlength="255" placeholder="Office hours, account number…"'), 'optional')
      + (editing ? '<button type="button" class="wd-btn wd-btn--ghost wd-btn--sm sub-danger" id="subContactDel"><i class="fa-regular fa-trash-can"></i> Delete contact</button>' : '');
    var back = function () { openItem(i.id); };
    formPanel(editing ? 'Edit contact' : 'Add contact · ' + i.name, html, 'contact_save', editing ? { id: c.id } : { itemId: i.id }, editing ? 'Save' : 'Add contact', back, back);
    if (editing) {
      $id('subContactDel').addEventListener('click', function () {
        if (!confirm('Delete ' + c.name + '?')) { return; }
        L.post('contact_delete', { id: c.id }).then(function (res) { if (res.status !== 'ok') { alert(res.msg); return; } back(); });
      });
    }
  }

  /** "Infinivan - Jen #09178469655", "name@example.com - Malibay Storage": phone and e-mail picked out, the rest is the name. */
  function readContacts(text) {
    return String(text || '').split(/\r?\n/).map(function (raw) {
      var line = raw.replace(/\t+/g, ' - ').trim();
      if (!line) { return null; }
      var email = (line.match(/[^\s<>()"',;]+@[^\s<>()"',;]+\.[a-z]{2,}/i) || [''])[0];
      var phone = (line.match(/#?\s*\+?\(?\d[\d\s().\/-]{5,}\d(\s*(ext|loc|local)\.?\s*\d+)?/i) || [''])[0];
      var name = [email, phone].reduce(function (t, x) { return x ? t.split(x).join(' ') : t; }, line)
        .replace(/\s{2,}/g, ' ').replace(/^[\s\-–—:·|,#]+|[\s\-–—:·|,#]+$/g, '').replace(/\s+[\-–—]\s+[\-–—]\s+/g, ' - ').trim();
      phone = phone.replace(/^#\s*/, '').trim();
      return { name: (name || email || phone).slice(0, 100), phone: phone, email: email, skip: !phone && !email };
    }).filter(Boolean);
  }
  function contactPaste(i) {
    var html = '<p class="lcy-muted sub-help">One contact per line, as in your sheet, e.g. <i>Infinivan - Jen #0917…</i> or <i>name@example.com - Malibay Storage</i>. '
      + 'Phone numbers and e-mails are picked out; the rest becomes the name. You can edit each one afterwards.</p>'
      + '<textarea class="wd-textarea sub-imp-paste" name="paste" rows="7" spellcheck="false" autocomplete="off" placeholder="Paste here (Ctrl+V)"></textarea>'
      + '<div class="sub-imp-prev" id="subPastePrev"></div>';
    var back = function () { openItem(i.id); };
    var f = formPanel('Paste contacts · ' + i.name, html, 'contact_save', function (form) {
      return { itemId: i.id, list: JSON.stringify(readContacts(form.elements.paste.value).filter(function (c) { return !c.skip; })
        .map(function (c) { return { name: c.name, phone: c.phone, email: c.email }; })) };
    }, 'Add contacts', back, back);
    f.elements.paste.addEventListener('input', function () {
      var list = readContacts(f.elements.paste.value), n = list.filter(function (c) { return !c.skip; }).length;
      $id('subPastePrev').innerHTML = !list.length ? '' : '<b>' + esc(plural(n, 'contact')) + ' to add</b><ul>' + list.map(function (c) {
        return '<li' + (c.skip ? ' class="is-skip"' : '') + '><b>' + esc(c.name) + '</b> ' + esc(c.skip ? '· no phone or e-mail, left out' : [c.phone, c.email].filter(Boolean).join(' · ')) + '</li>';
      }).join('') + '</ul>';
    });
    f.elements.paste.focus();
  }

  /**
   * An IP sheet, in sections: "Network : 209.146.22.56/30" starts one; "Gateway: …", "Subnet: …", "dns …"
   * belong to it; "126.209.8.38<tab>CCTV" (or "Usable: 126.209.8.34 WIFI") says what an address is for.
   */
  function readIpSheet(text) {
    var secs = [], cur = null;
    var sec = function () { if (!cur) { cur = { cidr: '', gateway: '', masks: [], dns: [], lines: [] }; secs.push(cur); } return cur; };
    String(text || '').split(/\r?\n/).forEach(function (raw) {
      var line = raw.replace(/\t+/g, ' ').trim();
      var cidr = /(\d{1,3}(?:\.\d{1,3}){3})\s*\/\s*(\d{1,2})/.exec(line);
      if (cidr) { cur = null; sec().cidr = cidr[1] + '/' + cidr[2]; return; }
      var ip = /\d{1,3}(?:\.\d{1,3}){3}/.exec(line);
      if (!ip) { return; }
      if (/gate\s*way/i.test(line)) { sec().gateway = ip[0]; return; }
      if (/subnet|mask/i.test(line)) { sec().masks.push(ip[0]); return; }
      if (/\bdns\b/i.test(line)) { sec().dns.push(ip[0]); return; }
      var at = line.indexOf(ip[0]);     // a label before the address ("Usable:") is not part of the note
      var note = (line.slice(0, at).replace(/\b(usable|ip|address)\b\s*:?/ig, ' ') + ' ' + line.slice(at + ip[0].length))
        .replace(/^[\s:\-–·|]+|[\s:\-–·|]+$/g, '').replace(/\s{2,}/g, ' ');
      sec().lines.push({ ip: ip[0], note: note.slice(0, 150), state: /conflict/i.test(note) ? 'conflict' : 'used' });
    });
    return secs;
  }

  function blockForm(i, blk) {
    var editing = !!blk;
    blk = blk || {};
    var html = '<div class="sub-2col">' + field('Block', input('cidr', blk.cidr, 'text', ' maxlength="18" required autocomplete="off" spellcheck="false" placeholder="126.209.8.32/28"'), 'address/size')
      + field('Gateway', input('gateway', blk.gateway, 'text', ' maxlength="15" autocomplete="off" placeholder="126.209.8.33"'), 'optional') + '</div>'
      + '<div class="sub-netcalc" id="subNetCalc" aria-live="polite"></div>'
      + '<div class="sub-2col">' + field('DNS', input('dns', blk.dns, 'text', ' maxlength="100" placeholder="From the provider"'), 'optional')
      + field('Label', input('label', blk.label, 'text', ' maxlength="100" placeholder="Infinivan public IPs"'), 'optional') + '</div>'
      + '<details class="sub-fold"' + (editing ? '' : ' open') + '><summary><span><b>Paste from your sheet</b><small>Network, gateway and what each address is used for (optional)</small></span>'
      + '<i class="fa-solid fa-chevron-down"></i></summary><div class="sub-fold__body">'
      + '<textarea class="wd-textarea sub-imp-paste" name="paste" rows="8" spellcheck="false" autocomplete="off" placeholder="Network: 126.209.8.32/28&#10;Gateway: 126.209.8.33&#10;126.209.8.38&#9;CCTV"></textarea>'
      + '<div class="sub-imp-prev" id="subIpPrev"></div></div></details>'
      + (editing ? '<button type="button" class="wd-btn wd-btn--ghost wd-btn--sm sub-danger" id="subBlockDel"><i class="fa-regular fa-trash-can"></i> Delete block</button>' : '');
    var assign = [], back = function () { openItem(i.id); };
    var f = formPanel(editing ? 'Edit IP block' : 'Add IP block · ' + i.name, html, 'ipblock_save', function () {
      return { id: editing ? blk.id : '', itemId: i.id, assign: JSON.stringify(assign) };
    }, editing ? 'Save' : 'Add block', back, back);
    var el = f.elements;

    function refresh() {
      var secs = readIpSheet(el.paste.value), blocks = secs.filter(function (s) { return s.cidr; });
      if (!el.cidr.value.trim() && blocks.length) {
        el.cidr.value = blockMath(blocks[0].cidr).cidr || blocks[0].cidr;
        if (!el.gateway.value.trim()) { el.gateway.value = blocks[0].gateway; }
      }
      var b = blockMath(el.cidr.value), gw = ipInt(el.gateway.value), warn = [];
      var mine = blocks.filter(function (s) { return !b.error && blockMath(s.cidr).cidr === b.cidr; })[0] || (blocks.length ? null : secs[0]);
      if (mine && mine.gateway && !el.gateway.value.trim()) { el.gateway.value = mine.gateway; gw = ipInt(mine.gateway); }
      if (mine && mine.dns.length && !el.dns.value.trim()) { el.dns.value = mine.dns.join(', '); }

      // the block, worked out
      var calc = '';
      if (b.error) { calc = b.error ? '<span class="sub-netcalc__warn"><i class="fa-solid fa-triangle-exclamation"></i> ' + esc(b.error) + '</span>' : ''; }
      else {
        calc = '<i class="fa-solid fa-calculator"></i> Mask <b>' + esc(b.mask) + '</b> · Usable <b>' + esc(intIp(b.first)) + (b.usable > 1 ? '–' + esc(tailOf(intIp(b.first), intIp(b.last))) : '')
          + '</b> (' + b.usable + ')' + (b.broadcast ? ' · Broadcast ' + esc(b.broadcast) : '');
        if (el.gateway.value.trim() && (gw === null || gw < b.first || gw > b.last)) { warn.push('The gateway is not inside ' + b.cidr + '.'); }
        if (mine) {
          mine.masks.filter(function (m) { return m !== b.mask; }).forEach(function (m) {
            warn.push('Your sheet says subnet ' + m + ', but a /' + b.cidr.split('/')[1] + ' is ' + b.mask + '. Check which one the router uses.');
          });
        }
      }
      $id('subNetCalc').innerHTML = calc + warn.map(function (w) { return '<span class="sub-netcalc__warn"><i class="fa-solid fa-triangle-exclamation"></i> ' + esc(w) + '</span>'; }).join('');

      // what the paste will set: only lines inside this block, never the gateway, never blank
      assign = [];
      var outside = 0;
      secs.forEach(function (s) {
        s.lines.forEach(function (l) {
          var n = ipInt(l.ip);
          if (b.error || n === null || n < b.first || n > b.last || n === gw) { outside++; return; }
          if (l.note) { assign.push(l); }
        });
      });
      var others = blocks.filter(function (s) { return s !== mine; });
      $id('subIpPrev').innerHTML = (!el.paste.value.trim() ? '' : '<b>' + esc(plural(assign.length, 'address', 'addresses')) + ' to set</b>'
        + (assign.length ? '<ul>' + assign.map(function (a) { return '<li><b>' + esc(a.ip) + '</b> ' + esc(a.note) + (a.state === 'conflict' ? ' ' + pill('danger', 'Conflict') : '') + '</li>'; }).join('') + '</ul>' : '')
        + (outside ? '<p class="lcy-muted">' + esc(plural(outside, 'line is', 'lines are')) + ' outside this block and left out.</p>' : '')
        + (others.length ? '<p class="lcy-muted">This paste has ' + (others.length === 1 ? 'another block' : 'other blocks') + ': '
          + others.map(function (s) { return '<button type="button" class="sub-pick" data-useblock="' + esc(s.cidr) + '" data-gw="' + esc(s.gateway) + '">' + esc(s.cidr) + '</button>'; }).join(' ')
          + '. Add it as its own block after saving this one, or switch to it now.</p>' : ''));
      each($id('subIpPrev'), '[data-useblock]', function (x) {
        x.addEventListener('click', function () { el.cidr.value = x.getAttribute('data-useblock'); el.gateway.value = x.getAttribute('data-gw'); el.dns.value = ''; refresh(); });
      });
    }
    ['cidr', 'gateway', 'paste'].forEach(function (n) { el[n].addEventListener('input', refresh); });
    refresh();
    if (editing) {
      $id('subBlockDel').addEventListener('click', function () {
        if (!confirm('Delete ' + blk.cidr + ' and what its addresses are used for?')) { return; }
        L.post('ipblock_delete', { id: blk.id }).then(function (res) { if (res.status !== 'ok') { alert(res.msg); return; } back(); });
      });
    } else { el.cidr.focus(); }
  }

  function ipForm(i, blk, r, editing) {
    var opts = [['', 'None']].concat((i.credOptions || []).map(function (c) { return [c.id, c.label]; }));
    var html = '<p class="sub-renewing"><i class="fa-solid fa-network-wired"></i> <b>' + esc(blk.cidr) + '</b>' + (blk.label ? ' · ' + esc(blk.label) : '') + '</p>'
      + field('Address', input('ip', r.ip, 'text', ' maxlength="15" required autocomplete="off"' + (editing ? ' readonly' : '')), editing ? '' : blk.first + ' to ' + blk.last)
      + '<div class="wd-field"><label>State</label><div class="sub-segs">' + Object.keys(look.ipStates).map(function (k) {
          return chipRadio('state', k, esc(look.ipStates[k]), (r.state || 'used') === k, ' sub-seg');
        }).join('') + '</div></div>'
      + field('Used for', input('note', r.note, 'text', ' maxlength="150" placeholder="CCTV, WiFi, Dialer (VICIDIAL)"'))
      + (opts.length > 1 ? field('Login', select('credId', opts, r.credId || ''), 'the login for what is on it') : '')
      + (editing ? '<button type="button" class="wd-btn wd-btn--ghost wd-btn--sm sub-danger" id="subIpFree"><i class="fa-solid fa-eraser"></i> Free this address</button>' : '');
    var back = function () { openItem(i.id); };
    var f = formPanel((editing ? '' : 'Assign ') + r.ip, html, 'ip_save', { blockId: blk.id }, 'Save', back, back);
    if (editing) {
      $id('subIpFree').addEventListener('click', function () {
        if (!confirm('Mark ' + r.ip + ' as free?')) { return; }
        L.post('ip_free', { blockId: blk.id, ip: r.ip }).then(function (res) { if (res.status !== 'ok') { alert(res.msg); return; } back(); });
      });
      f.elements.note.focus();
    } else { f.elements.note.focus(); }
  }

  /* ------------------------------------------------------------ contacts tab: everyone, by item */
  var contactsAll = [];
  function loadContacts() {
    var box = $id('subContacts');
    box.innerHTML = empty('Loading…');
    L.post('contacts', { company: company }).then(function (res) {
      if (res.status !== 'ok') { box.innerHTML = empty(res.msg); return; }
      contactsAll = res.contacts;
      drawContacts();
    });
  }
  function drawContacts() {
    var box = $id('subContacts'), q = $id('subCQ').value.trim().toLowerCase();
    if (!contactsAll.length) { box.innerHTML = empty('No contacts yet. Open an item (your internet provider, say) and add who to call under Contacts.'); return; }
    var list = contactsAll.filter(function (c) {
      return !q || [c.name, c.role, c.phone, c.email, c.notes, c.item, c.company].join(' ').toLowerCase().indexOf(q) >= 0;
    });
    if (!list.length) { box.innerHTML = empty('Nothing matches.'); return; }
    var groups = [], by = {};
    list.forEach(function (c) { if (!by[c.itemId]) { by[c.itemId] = { c: c, list: [] }; groups.push(by[c.itemId]); } by[c.itemId].list.push(c); });
    box.innerHTML = groups.map(function (g) {
      return '<div class="sub-cgroup"><a href="#" class="sub-cgroup__item" data-open="' + g.c.itemId + '">' + catIcon(g.c.category) + ' ' + esc(g.c.item) + '</a>'
        + (company === 'all' || company === '' ? ' <span class="lcy-muted">' + esc(g.c.company) + '</span>' : '') + (g.c.cancelled ? ' ' + pill('info', 'Cancelled') : '')
        + '<ul class="sub-contacts">' + g.list.map(function (c) { return contactLine(c, false); }).join('') + '</ul></div>';
    }).join('');
    each(box, 'a[data-open]', function (a) { a.addEventListener('click', function (ev) { ev.preventDefault(); openItem(+a.getAttribute('data-open')); }); });
  }

  /* ------------------------------------------------------------ import logins
     Move a spreadsheet of logins (e.g. the team's Google Sheet) into the vault in one go.
     1. Paste: copy the table in Google Sheets and paste it. It is read here, in the browser;
        nothing is uploaded or stored until Import.
     2. Preview: each group (the first column; merged cells carry down) becomes one item, a new
        Infrastructure item unless it is pointed at an existing one. Rows with nothing to save are
        left out. 3. Import: one request, all or nothing, every login encrypted and logged. */
  var IMP_ADDR = /^(https?:\/\/\S+|[a-z0-9][a-z0-9.-]*(:\d{1,5})?(\/\S*)?)$/i;   // = sub_cred_clean()
  var IMP_COLS = [
    ['secret', /pass|pwd|pin\b/i],
    ['user', /user|login|e-?mail|account id/i],
    ['url', /access\s*\/\s*ip|(^|[^a-z])(ip|url|address|link|host|server|website|sign.?in)([^a-z]|$)/i],
    ['notes', /note|remark|comment|detail/i],
    ['group', /group|categor|type|section|kind/i],
    ['label', /name|label|access|system|service|account/i]
  ];

  /** Tab-separated text (what Google Sheets and Excel put on the clipboard) -> rows of cells. */
  function parseTsv(text) {
    var rows = [], row = [], cell = '', q = false, i = 0, ch;
    text = String(text || '').replace(/\r\n?/g, '\n');
    for (; i < text.length; i++) {
      ch = text.charAt(i);
      if (q) {
        if (ch === '"' && text.charAt(i + 1) === '"') { cell += '"'; i++; }
        else if (ch === '"') { q = false; }
        else { cell += ch; }
      } else if (ch === '"' && cell === '') { q = true; }
      else if (ch === '\t') { row.push(cell); cell = ''; }
      else if (ch === '\n') { row.push(cell); rows.push(row); row = []; cell = ''; }
      else { cell += ch; }
    }
    if (cell !== '' || row.length) { row.push(cell); rows.push(row); }
    return rows.map(function (r) { return r.map(function (c) { return c.trim(); }); });
  }

  /** Rows of cells -> [{name, rows: [{label, url, username, secret, notes, skip}]}]. */
  function readSheet(text) {
    var rows = parseTsv(text).filter(function (r) { return r.some(function (c) { return c !== ''; }); });
    if (!rows.length) { return { error: 'Nothing was pasted. Copy the table in Google Sheets (headers included) and paste it here.' }; }
    var width = Math.max.apply(null, rows.map(function (r) { return r.length; }));
    rows = rows.map(function (r) { while (r.length < width) { r.push(''); } return r; });
    // drop columns that are empty everywhere (a blank column A, say)
    var used = [];
    for (var c = 0; c < width; c++) { if (rows.some(function (r) { return r[c] !== ''; })) { used.push(c); } }
    rows = rows.map(function (r) { return used.map(function (k) { return r[k]; }); });
    width = used.length;

    // headers: the first row (of the first five) that names a password column
    var head = -1, map = {};
    for (var h = 0; h < Math.min(5, rows.length) && head < 0; h++) {
      if (rows[h].some(function (x) { return /pass|pwd/i.test(x); })) { head = h; }
    }
    if (head >= 0) {
      rows[head].forEach(function (title, k) {
        if (!title) { return; }
        for (var j = 0; j < IMP_COLS.length; j++) {
          if (map[IMP_COLS[j][0]] === undefined && IMP_COLS[j][1].test(title)) { map[IMP_COLS[j][0]] = k; return; }
        }
      });
      // an unnamed first column in front of the names is the group (merged "ROUTER", "GoDaddy" ...)
      if (map.group === undefined && rows[head][0] === '' && map.label !== 0) { map.group = 0; }
    } else {
      var order = width >= 5 ? ['group', 'label', 'url', 'user', 'secret', 'notes'] : ['label', 'url', 'user', 'secret', 'notes'];
      order.forEach(function (k, n) { if (n < width) { map[k] = n; } });
    }
    if (map.secret === undefined && map.user === undefined) {
      return { error: 'Could not find a Username or Password column. Include the header row when you copy.' };
    }
    var known = Object.keys(map).map(function (k) { return map[k]; });
    var titles = head >= 0 ? rows[head] : [];

    var groups = [], byName = {}, last = '';
    rows.slice(head + 1).forEach(function (r) {
      var get = function (k) { return map[k] === undefined ? '' : r[map[k]]; };
      var g = get('group') || last || 'Imported logins';
      last = g;
      var notes = get('notes') ? [get('notes')] : [];
      r.forEach(function (v, k) {     // anything in an unrecognised column is kept in the notes
        if (v !== '' && known.indexOf(k) < 0) { notes.push((titles[k] ? titles[k] + ': ' : '') + v); }
      });
      var url = get('url');
      if (url && !IMP_ADDR.test(url)) { notes.unshift('Address: ' + url); url = ''; }
      var row = { label: (get('label') || g).slice(0, 100), url: url, username: get('user'), secret: get('secret'), notes: notes.join('\n') };
      row.skip = !row.username && !row.secret && !row.notes;
      if (!byName[g.toLowerCase()]) { byName[g.toLowerCase()] = { name: g, rows: [] }; groups.push(byName[g.toLowerCase()]); }
      byName[g.toLowerCase()].rows.push(row);
    });
    if (!groups.length) { return { error: 'Only a header row was pasted.' }; }
    return { groups: groups };
  }

  /** A sensible first guess of where a group goes: an existing item of that name, else a new item of a likely kind. */
  function importGuess(name) {
    var n = name.toLowerCase(), items = data.items.filter(function (x) { return x.status === 'active'; });
    var same = items.filter(function (x) { return x.name.toLowerCase() === n; })[0]
      || (/philgeps/.test(n) ? items.filter(function (x) { return x.category === 'philgeps'; })[0] : null);
    if (same) { return { target: String(same.id), cat: 'infra' }; }
    return { target: 'new', cat: /cpanel|godaddy|hosting|ipower|hostinger/.test(n) ? 'hosting' : /sophos|firewall|ssl|sitelock|security/.test(n) ? 'security'
      : /claude|anthropic|chatgpt|openai|microsoft 365|office 365|canva|zoom|adobe/.test(n) ? 'software' : 'infra' };
  }

  function importForm(pasted) {
    if (!BOOT.vaultOpen) {
      showPanel('Import logins', '<p class="sub-remline sub-remline--warn"><i class="fa-solid fa-lock"></i> The logins vault is locked on this server: its key (sub_vault_key in config.local.php) is not set up, so nothing can be imported yet.</p>',
        '<button type="button" class="wd-btn wd-btn--ghost" data-dismiss="modal">Close</button>', false);
      return;
    }
    var html = '<ol class="sub-imp-how">'
      + '<li>In Google Sheets, select the whole table <b>including the header row</b> (Access Name, Access/IP, Username, Password …) and copy it.</li>'
      + '<li>Paste it below. It is only read in this browser; nothing is saved until you press Import on the next step.</li></ol>'
      + '<textarea class="wd-textarea sub-imp-paste" name="paste" rows="10" spellcheck="false" autocomplete="off" placeholder="Paste here (Ctrl+V)">' + esc(pasted || '') + '</textarea>'
      + '<p class="lcy-muted sub-help">The first column is the group (Router, GoDaddy, cPanel …); rows under a merged cell stay in its group. Each group becomes one item.</p>';
    var f = formPanel('Import logins', html, function (form) {
      var r = readSheet(form.elements.paste.value);
      return r.error ? { status: 'error', msg: r.error } : { status: 'ok', groups: r.groups, text: form.elements.paste.value };
    }, null, 'Next', function (res) { importPreview(res.groups, res.text); }, null);
    f.elements.paste.focus();
  }

  function importPreview(groups, pasted) {
    var items = data.items.filter(function (x) { return x.status === 'active'; });
    var into = [['new', 'A new item']].concat(items.map(function (x) { return [String(x.id), x.name + ' (' + x.categoryLabel + ')']; }));
    var kinds = ['infra', 'hosting', 'domain', 'security', 'software'].map(function (k) { return [k, look.categories[k]]; });
    var total = 0, skipped = 0;
    groups.forEach(function (g) { g.rows.forEach(function (r) { if (r.skip) { skipped++; } else { total++; } }); });

    var html = '<div class="sub-preview sub-preview--ok"><span class="sub-preview__icon"><i class="fa-solid fa-key"></i></span><div><b>'
      + esc(plural(total, 'login')) + ' in ' + esc(plural(groups.length, 'group')) + '</b>'
      + '<span><i class="fa-solid fa-lock"></i> Encrypted when saved; every login is logged as imported.</span>'
      + (skipped ? '<span><i class="fa-solid fa-forward"></i> ' + esc(plural(skipped, 'row has', 'rows have')) + ' no username, password or notes and ' + (skipped === 1 ? 'is' : 'are') + ' left out.</span>' : '')
      + '</div></div>'
      + (look.allCompanies && look.companies.length > 1
        ? field('Company for new items', select('companyId', look.companies.map(function (c) { return [c.id, c.name]; }), company !== 'all' && company ? company : look.myCompany)) : '')
      + groups.map(function (g, n) {
        var guess = importGuess(g.name);
        return '<section class="sub-imp" data-group="' + n + '">'
          + '<div class="sub-imp__head">' + input('name_' + n, g.name, 'text', ' maxlength="150" aria-label="Item name" required')
          + '<span class="lcy-muted">' + esc(plural(g.rows.filter(function (r) { return !r.skip; }).length, 'login')) + '</span></div>'
          + '<div class="sub-2col">' + field('Put into', select('target_' + n, into, guess.target))
          + '<div class="wd-field" data-kindbox' + (guess.target === 'new' ? '' : ' hidden') + '><label>Kind</label>' + select('cat_' + n, kinds, guess.cat) + '</div></div>'
          + '<ul class="sub-imp__rows">' + g.rows.map(function (r, k) {
            var bits = [r.url, r.username, r.secret ? 'password ••••' : 'no password'].filter(Boolean);
            return '<li' + (r.skip ? ' class="is-skip"' : '') + '><label><input type="checkbox" name="keep_' + n + '_' + k + '" value="1"' + (r.skip ? ' disabled' : ' checked') + '>'
              + '<span><b>' + esc(r.label) + '</b><small>' + esc(r.skip ? 'nothing to save' : bits.join(' · ')) + (r.notes && !r.skip ? ' · notes' : '') + '</small></span></label></li>';
          }).join('') + '</ul></section>';
      }).join('');

    var f = formPanel('Import logins: check and import', html, 'cred_import', function (form) {
      var out = [];
      groups.forEach(function (g, n) {
        var rows = g.rows.filter(function (r, k) { var c = form.elements['keep_' + n + '_' + k]; return c && c.checked; })
          .map(function (r) { return { label: r.label, url: r.url, username: r.username, secret: r.secret, notes: r.notes }; });
        if (!rows.length) { return; }
        out.push({ target: form.elements['target_' + n].value, category: form.elements['cat_' + n].value, name: form.elements['name_' + n].value.trim(), rows: rows });
      });
      return { groups: JSON.stringify(out) };
    }, 'Import ' + plural(total, 'login'), function (res) {
      pasted = ''; groups = null;
      load().then(function () {
        var made = data.items.filter(function (x) { return res.itemIds.indexOf(x.id) >= 0; });
        showPanel('Logins imported', '<div class="sub-preview sub-preview--ok"><span class="sub-preview__icon"><i class="fa-solid fa-circle-check"></i></span><div><b>'
          + esc(plural(res.logins, 'login')) + ' saved' + (res.items ? ', ' + esc(plural(res.items, 'new item')) : '') + '</b>'
          + '<span><i class="fa-solid fa-trash-can"></i> Now delete the spreadsheet (and empty its trash) so the passwords only live here.</span>'
          + '<span><i class="fa-solid fa-rotate"></i> Change the passwords that were shared widely: hosting, router, server root.</span></div></div>'
          + '<ul class="sub-imp-done">' + made.map(function (x) { return '<li><a href="#" data-open="' + x.id + '">' + catIcon(x.category) + ' ' + esc(x.name) + '</a></li>'; }).join('') + '</ul>',
          '<button type="button" class="wd-btn wd-btn--primary" data-dismiss="modal">Done</button>', false);
        each($id('subModalBody'), '[data-open]', function (a) { a.addEventListener('click', function (ev) { ev.preventDefault(); openItem(+a.getAttribute('data-open')); }); });
      });
    }, function () { importForm(pasted); });

    each(f, '[data-group]', function (sec) {
      var n = sec.getAttribute('data-group'), t = f.elements['target_' + n];
      t.addEventListener('change', function () { sec.querySelector('[data-kindbox]').hidden = t.value !== 'new'; });
    });
  }

  /* ------------------------------------------------------------ add / edit a subscription
     One guided form: pick the kind (tiles), and a live card at the top answers "what will happen"
     (when it expires, when reminders start and who gets them, what it costs) while it is filled in.
     Quick picks (providers, cycles, reminder lead, people, what breaks) save typing; the optional
     "if it lapses" part is folded away. Field names are the endpoint's, unchanged. */
  var KIND = {
    domain:   { tip: 'Web address, e.g. wedo.ph', name: 'wedo.ph', providers: ['GoDaddy', 'dot.ph', 'Namecheap', 'Cloudflare'],
                impacts: ['Website, app and company e-mail stop working', 'Someone else can register the name'] },
    hosting:  { tip: 'Where the site and e-mail live', name: 'GoDaddy cPanel hosting', providers: ['GoDaddy', 'Hostinger', 'SiteGround', 'DigitalOcean'],
                impacts: ['WeDo site and app go down', 'Files and databases can be deleted'] },
    security: { tip: 'SSL, malware scan, firewall', name: 'SiteLock / SSL certificate', providers: ['SiteLock', 'Sucuri', 'Cloudflare', 'Sectigo'],
                impacts: ['Browsers show "Not secure"', 'Site loses malware scanning and firewall'] },
    philgeps: { tip: 'Certificate + eligibility documents', name: 'PhilGEPS Platinum registration', providers: ['PhilGEPS'],
                impacts: ['Cannot join government biddings'] },
    software: { tip: 'Paid apps and AI tools, e.g. Claude, Microsoft 365', name: 'Claude Team plan', providers: ['Anthropic', 'OpenAI', 'Microsoft', 'Google', 'Canva', 'Zoom', 'Adobe'],
                impacts: ['Team loses access to the tool', 'Saved work and chats may be locked'] },
    infra:    { tip: 'Servers, code, API keys — logins only, never expires', name: 'Production server', providers: ['GoDaddy', 'GitHub', 'Brevo', 'Cloudflare'],
                impacts: ['WeDo site and app go down', 'E-mails stop sending'] }
  };
  var CYCLE_PICKS = [[1, 'Monthly'], [12, 'Yearly'], [24, '2 years'], [36, '3 years']];
  var LEAD_PICKS = [7, 14, 30, 45, 60, 90];

  function isoAddMonths(iso, n) {
    var d = new Date(iso + 'T00:00:00'), day = d.getDate();
    d.setDate(1);
    d.setMonth(d.getMonth() + n);
    d.setDate(Math.min(day, new Date(d.getFullYear(), d.getMonth() + 1, 0).getDate()));
    return d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2);
  }
  function isoAddDays(iso, n) {
    var d = new Date(iso + 'T00:00:00');
    d.setDate(d.getDate() + n);
    return d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2);
  }
  function daysBetween(a, b) { return Math.round((new Date(b + 'T00:00:00') - new Date(a + 'T00:00:00')) / 86400000); }
  function initials(name) {
    var p = String(name || '').trim().split(/\s+/);
    return ((p[0] || '').charAt(0) + (p.length > 1 ? p[p.length - 1].charAt(0) : '')).toUpperCase() || '?';
  }
  function chipRadio(name, value, label, on, extra) {
    return '<label class="sub-chip' + (extra || '') + '"><input type="radio" name="' + name + '" value="' + esc(value) + '"' + (on ? ' checked' : '') + '><span>' + label + '</span></label>';
  }

  function itemForm(i, presetCat) {
    var editing = !!i;
    i = i || { category: presetCat || (look.categories[tab] ? tab : 'domain'), cycle: 12, notifyDays: '', autoRenew: false, watchers: [],
               companyId: company !== 'all' ? company : look.myCompany, ownerId: BOOT.me };
    var defLead = function (c) { return c === 'philgeps' ? look.notifyPhilgeps : c === 'software' ? look.notifySoftware : look.notifyDefault; };
    var lead = +i.notifyDays || defLead(i.category);
    var leads = LEAD_PICKS.indexOf(lead) < 0 ? LEAD_PICKS.concat([lead]).sort(function (a, b) { return a - b; }) : LEAD_PICKS;
    var cyclePicked = CYCLE_PICKS.some(function (c) { return c[0] === +i.cycle; });
    var parents = [['', 'Nothing — it stands on its own']].concat(data.items.filter(function (x) { return x.id !== i.id && x.status === 'active'; })
      .map(function (x) { return [x.id, x.name + ' (' + x.categoryLabel + ')']; }));
    var lapseOpen = editing && (i.impact || i.parentId || i.notes);

    var html = ''
      // the answer, live
      + '<div class="sub-preview" id="subPreview" aria-live="polite"></div>'
      // kind
      + '<section class="sub-sec"><h4 class="sub-h">What are you tracking?</h4><div class="sub-kinds">'
      + Object.keys(look.categories).map(function (k) {
          return '<label class="sub-kind"><input type="radio" name="category" value="' + k + '"' + (i.category === k ? ' checked' : '') + '>'
            + '<span><i class="fa-solid ' + (ICON[k] || 'fa-circle') + '"></i><b>' + esc(look.categories[k]) + '</b><small>' + esc((KIND[k] || {}).tip || '') + '</small></span></label>';
        }).join('') + '</div>'
      + (look.allCompanies && look.companies.length > 1 ? field('Company', select('companyId', look.companies.map(function (c) { return [c.id, c.name]; }), i.companyId)) : '')
      + field('Name', input('name', i.name, 'text', ' maxlength="150" required id="subFName" autocomplete="off" placeholder="' + esc(KIND[i.category].name) + '"'))
      + '<div class="wd-field"><label>Provider</label>' + input('provider', i.provider, 'text', ' maxlength="100" autocomplete="off" placeholder="Who you pay"')
      + '<div class="sub-picks" id="subProvPicks"></div></div>'
      + '<div class="sub-2col">' + field('Plan', input('plan', i.plan, 'text', ' maxlength="100" placeholder="Deluxe, Platinum…"'))
      + field('Account / login', input('accountRef', i.accountRef, 'text', ' maxlength="150" autocomplete="off" placeholder="it@company.ph"'), 'never a password') + '</div>'
      + '</section>'

      // renewal
      + '<section class="sub-sec" id="subRenewSec"><h4 class="sub-h">When does it renew?</h4>'
      + '<div class="wd-field"><label>Expires on <span class="lcy-muted" id="subExpHelp">' + (i.category === 'philgeps' ? 'the certificate' : '') + '</span></label>'
      + input('expiresOn', i.expiresOn, 'date')
      + '<div class="sub-picks"><button type="button" class="sub-pick" id="subBoughtToday"><i class="fa-solid fa-bolt"></i> <span></span></button></div></div>'
      + '<div class="wd-field"><label>Renews</label><input type="hidden" name="cycle" value="' + esc(i.cycle) + '"><div class="sub-segs" id="subCycleSegs">'
      + CYCLE_PICKS.map(function (c) { return chipRadio('cyclePick', c[0], c[1], +i.cycle === c[0], ' sub-seg'); }).join('')
      + chipRadio('cyclePick', 'other', 'Other', !cyclePicked, ' sub-seg') + '</div>'
      + '<div class="sub-cycleother' + (cyclePicked ? ' lcy-hidden' : '') + '" id="subCycleOther">'
      + select('cycleOther', [1, 3, 6, 12, 24, 36, 60, 120, 0].map(function (k) { return [k, look.cycles[k]]; }), cyclePicked ? 12 : i.cycle) + '</div></div>'
      + '<div class="sub-2col">'
      + '<div class="wd-field"><label>Cost per renewal</label><div class="sub-money"><span>₱</span>' + input('cost', i.cost, 'text', ' inputmode="decimal" placeholder="0.00"') + '</div></div>'
      + field('Paid with', input('paymentNote', i.paymentNote, 'text', ' maxlength="100" placeholder="Visa ending 4411"')) + '</div>'
      + '<label class="sub-switch" id="subAutoRow"><input type="checkbox" name="autoRenew" value="1"' + (i.autoRenew ? ' checked' : '') + '><span class="sub-switch__track"></span>'
      + '<span class="sub-switch__text"><b>Renews automatically</b><small>Reminders still go out: auto-renew fails when a card expires.</small></span></label>'
      + field('Renewal page', input('renewUrl', i.renewUrl, 'url', ' maxlength="255" placeholder="https://"'), 'the reminder links here')
      + '</section>'

      // people
      + '<section class="sub-sec" id="subPeopleSec"><h4 class="sub-h">Who gets reminded?</h4>'
      + '<div class="wd-field"><label>Owner <span class="lcy-muted">renews it and gets the daily reminder</span></label><div class="sub-people" id="subOwners">'
      + chipRadio('ownerId', '', '<i class="sub-av sub-av--none">?</i> Nobody yet', !i.ownerId)
      + look.people.map(function (p) { return chipRadio('ownerId', p.id, '<i class="sub-av">' + esc(initials(p.name)) + '</i> ' + esc(p.name) + (p.id === BOOT.me ? ' <small>(you)</small>' : ''), i.ownerId === p.id); }).join('')
      + '</div></div>'
      + '<div class="wd-field"><label>Also remind</label><div class="sub-people" id="subWatchers">' + (look.people.length ? look.people.map(function (p) {
          return '<label class="sub-chip" data-person="' + esc(p.id) + '"><input type="checkbox" name="watchers[]" value="' + esc(p.id) + '"' + (i.watchers.indexOf(p.id) >= 0 ? ' checked' : '') + '>'
            + '<span><i class="sub-av">' + esc(initials(p.name)) + '</i> ' + esc(p.name) + '</span></label>';
        }).join('') : '<span class="lcy-muted">Nobody else has Subscriptions access yet.</span>') + '</div></div>'
      + '<div class="wd-field"><label>Start reminding</label><div class="sub-segs" id="subLeadSegs">'
      + leads.map(function (d) { return chipRadio('notifyDays', d, d + ' days', d === lead, ' sub-seg'); }).join('') + '</div>'
      + '<p class="lcy-muted sub-help">before it expires, then every day until it is marked renewed.</p></div>'
      + '</section>'

      // optional
      + '<details class="sub-fold"' + (lapseOpen ? ' open' : '') + '><summary><span><b>If it lapses</b><small>What breaks, what it depends on, notes — optional</small></span><i class="fa-solid fa-chevron-down"></i></summary><div class="sub-fold__body">'
      + '<div class="wd-field"><label>What breaks</label>' + input('impact', i.impact, 'text', ' maxlength="255" id="subFImpact" placeholder="Shown on every reminder"')
      + '<div class="sub-picks" id="subImpactPicks"></div></div>'
      + field('Depends on', select('parentId', parents, i.parentId || ''), 'e.g. the SSL depends on the hosting')
      + field('Notes', '<textarea class="wd-textarea" rows="3" name="notes" maxlength="1000">' + esc(i.notes || '') + '</textarea>')
      + '</div></details>'
      + '<p class="lcy-note sub-pgnote' + (!editing && i.category === 'philgeps' ? '' : ' lcy-hidden') + '" id="subPgNote"><i class="fa-solid fa-list-check"></i> The usual eligibility documents are added for you; enter their expiry dates afterwards.</p>';

    var f = formPanel(editing ? 'Edit ' + i.name : 'Add subscription', html, 'item_save', { id: editing ? i.id : '' }, editing ? 'Save changes' : 'Add subscription', function (res) {
      load().then(function () { openItem(res.id); });
    }, editing ? function () { openItem(i.id); } : null);
    var el = f.elements, leadTouched = editing && !!+i.notifyDays;
    var cat = function () { var c = f.querySelector('input[name="category"]:checked'); return c ? c.value : 'domain'; };
    var radio = function (n) { var c = f.querySelector('input[name="' + n + '"]:checked'); return c ? c.value : ''; };
    var personName = function (id) { var p = look.people.filter(function (x) { return x.id === id; })[0]; return p ? p.name : ''; };

    function picks(box, list, target) {
      $id(box).innerHTML = list.map(function (v) { return '<button type="button" class="sub-pick" data-v="' + esc(v) + '">' + esc(v) + '</button>'; }).join('');
      each($id(box), '[data-v]', function (b) {
        b.addEventListener('click', function () { el[target].value = b.getAttribute('data-v'); el[target].dispatchEvent(new Event('input', { bubbles: true })); });
      });
    }
    function onKind(first) {
      var c = cat(), k = KIND[c] || KIND.domain;
      el.name.placeholder = k.name;
      picks('subProvPicks', k.providers, 'provider');
      picks('subImpactPicks', k.impacts, 'impact');
      $id('subExpHelp').textContent = c === 'philgeps' ? 'the certificate' : '';
      $id('subAutoRow').classList.toggle('lcy-hidden', c === 'philgeps');
      $id('subPgNote').classList.toggle('lcy-hidden', editing || c !== 'philgeps');
      $id('subRenewSec').classList.toggle('lcy-hidden', noExp(c));     // nothing to renew, nobody to remind
      $id('subPeopleSec').classList.toggle('lcy-hidden', noExp(c));
      if (!first && c === 'philgeps' && !el.provider.value) { el.provider.value = 'PhilGEPS'; }
      if (!first && !leadTouched) {                     // follow the kind's default lead until it is chosen by hand
        var d = String(defLead(c)), r = f.querySelector('input[name="notifyDays"][value="' + d + '"]');
        if (r) { r.checked = true; }
      }
    }
    function syncCycle() {
      var p = radio('cyclePick');
      $id('subCycleOther').classList.toggle('lcy-hidden', p !== 'other');
      el.cycle.value = p === 'other' ? el.cycleOther.value : p;
    }
    function syncPeople() {
      var owner = radio('ownerId');
      each($id('subWatchers'), '[data-person]', function (l) {
        var me = l.getAttribute('data-person') === owner;
        l.classList.toggle('lcy-hidden', me);
        if (me) { l.querySelector('input').checked = false; }
      });
    }
    function preview() {
      var c = cat(), name = el.name.value.trim(), exp = el.expiresOn.value, cyc = +el.cycle.value, lead = +radio('notifyDays') || defLead(c);
      var owner = radio('ownerId'), watchers = [].filter.call(f.querySelectorAll('input[name="watchers[]"]:checked'), function (x) { return true; }).length;
      var bought = $id('subBoughtToday');
      bought.classList.toggle('lcy-hidden', !cyc);
      if (cyc) { bought.querySelector('span').textContent = 'Bought today: expires ' + L.fmtDate(isoAddMonths(BOOT.today, cyc)); }
      var lines = [], tone = 'ok';
      if (noExp(c)) {
        lines.push(['fa-key', 'Never expires, so no reminders. Add its logins after saving.']);
      } else if (!exp) {
        lines.push(['fa-calendar-xmark', 'No expiry date yet, so no reminders can start.']);
        tone = 'none';
      } else {
        var left = daysBetween(BOOT.today, exp), from = isoAddDays(exp, -lead);
        tone = left < 0 ? 'expired' : left <= 7 ? 'urgent' : left <= lead ? 'soon' : 'ok';
        lines.push(['fa-calendar-day', 'Expires ' + L.fmtDate(exp) + ' · ' + (left === 0 ? 'today' : left > 0 ? 'in ' + plural(left, 'day') : plural(-left, 'day') + ' ago')]);
        var who = owner ? personName(owner) + (owner === BOOT.me ? ' (you)' : '') + (watchers ? ' + ' + watchers + ' more' : '') : '';
        lines.push(['fa-bell', !owner ? 'Nobody is reminded until it expires. Choose an owner.'
          : (from <= BOOT.today ? 'Reminders start today' : 'Reminders start ' + L.fmtDate(from)) + ' for ' + who + ', every day']);
      }
      var cost = el.cost.value.replace(/[^\d.]/g, '');
      if (cost && !noExp(c)) {
        lines.push(['fa-peso-sign', money(+cost) + ' ' + (cyc ? look.cycles[cyc].toLowerCase() : 'one time')
          + (c === 'philgeps' ? '' : el.autoRenew.checked ? ' · renews automatically' : ' · renewed by hand')]);
      }
      $id('subPreview').className = 'sub-preview sub-preview--' + tone;
      $id('subPreview').innerHTML = '<span class="sub-preview__icon">' + catIcon(c) + '</span><div><b>' + esc(name || (c === 'philgeps' ? 'New PhilGEPS registration' : 'New ' + look.categories[c].toLowerCase())) + '</b>'
        + lines.map(function (l) { return '<span><i class="fa-solid ' + l[0] + '"></i> ' + esc(l[1]) + '</span>'; }).join('') + '</div>';
    }

    each(f, 'input[name="category"]', function (r) { r.addEventListener('change', function () { onKind(false); preview(); }); });
    each(f, 'input[name="cyclePick"]', function (r) { r.addEventListener('change', function () { syncCycle(); preview(); }); });
    each(f, 'input[name="ownerId"]', function (r) { r.addEventListener('change', function () { syncPeople(); preview(); }); });
    each(f, 'input[name="notifyDays"]', function (r) { r.addEventListener('change', function () { leadTouched = true; preview(); }); });
    el.cycleOther.addEventListener('change', function () { syncCycle(); preview(); });
    f.addEventListener('input', preview);
    f.addEventListener('change', preview);
    $id('subBoughtToday').addEventListener('click', function () { el.expiresOn.value = isoAddMonths(BOOT.today, +el.cycle.value || 12); preview(); });
    el.name.addEventListener('blur', function () {      // a pasted address -> the bare domain
      if (cat() !== 'domain') { return; }
      el.name.value = el.name.value.trim().toLowerCase().replace(/^[a-z]+:\/\//, '').replace(/^www\./, '').replace(/[\/?#].*$/, '');
      preview();
    });
    onKind(true);
    syncCycle();
    syncPeople();
    preview();
    formStart = $(f).serialize();                       // after the quick setup above: untouched = nothing to discard
    if (!editing) { el.name.focus(); }
  }

  /** "Mark renewed" for an item, or for one PhilGEPS document (reqId). */
  function renewForm(itemId, reqId, item) {
    var get = item ? Promise.resolve(item) : L.post('item', { id: itemId }).then(function (r) { return r.status === 'ok' ? r.item : null; });
    get.then(function (i) {
      if (!i) { return; }
      var q = reqId ? (i.requirements || []).filter(function (x) { return x.id === reqId; })[0] : null;
      var cur = q ? q.expiresOn : i.expiresOn;
      var suggest = q ? (cur ? addYear(cur) : '') : i.suggestExpiry;
      var html = '<p class="sub-renewing">' + catIcon(i.category) + ' <b>' + esc(q ? q.name : i.name) + '</b>' + (q ? '<br><span class="lcy-muted">' + esc(i.name) + '</span>' : '')
        + '<br><span class="lcy-muted">Current expiry: ' + (cur ? esc(L.fmtDate(cur)) + ' (' + esc(rel(q ? q.days : i.days)) + ')' : 'not set') + '</span></p>'
        + field('New expiry date', input('newExpiry', suggest, 'date', ' required'), q ? 'from the new document' : (i.cycle ? 'suggested: one ' + i.cycleLabel.toLowerCase().replace('every ', '') + ' later' : ''))
        + (q ? field('Issued on', input('issuedOn', BOOT.today, 'date')) : '')
        + (!q ? '<div class="sub-2col">' + field('Amount paid (₱)', input('amount', i.cost !== null ? i.cost : '', 'text', ' inputmode="decimal"')) + field('Paid on', input('paidOn', BOOT.today, 'date')) + '</div>' : '')
        + field('Reference', input('reference', '', 'text', ' maxlength="100" placeholder="' + (q ? 'Document / OR no.' : 'Invoice or order no.') + '"'))
        + field(q ? 'Scan of the new document' : 'Receipt', '<input class="wd-input" type="file" name="file" accept=".pdf,.jpg,.jpeg,.png">', 'optional, PDF / JPG / PNG')
        + field('Notes', '<textarea class="wd-textarea" rows="2" name="notes" maxlength="500"></textarea>')
        + '<p class="lcy-muted">Reminders stop as soon as this is saved.</p>';
      formPanel('Mark renewed', html, 'renew', { id: i.id, reqId: reqId || '' }, 'Mark renewed', function () {
        load();
        if (openId === i.id || item) { openItem(i.id); } else { closePanel(); }
      }, item ? function () { openItem(i.id); } : null);
    });
  }
  function addYear(d) {
    var x = new Date(d + 'T00:00:00');
    x.setFullYear(x.getFullYear() + 1);
    return x.getFullYear() + '-' + ('0' + (x.getMonth() + 1)).slice(-2) + '-' + ('0' + x.getDate()).slice(-2);
  }

  function reqForm(i, q) {
    q = q || {};
    var html = field('Document', input('name', q.name, 'text', ' maxlength="120" required placeholder="Tax clearance (BIR)"'))
      + '<div class="sub-2col">' + field('Issued on', input('issuedOn', q.issuedOn, 'date')) + field('Expires on', input('expiresOn', q.expiresOn, 'date'), 'blank if it does not expire') + '</div>'
      + field('Start reminders', input('notifyDays', q.notifyDays || '', 'number', ' min="1" max="365" placeholder="' + look.notifyPhilgeps + '"'), 'days before expiry')
      + field('Notes', '<textarea class="wd-textarea" rows="2" name="notes" maxlength="500">' + esc(q.notes || '') + '</textarea>')
      + (q.id ? '<p><button type="button" class="wd-btn wd-btn--ghost wd-btn--sm sub-danger" id="subReqDel"><i class="fa-solid fa-trash"></i> Remove this document</button></p>' : '')
      + '<p class="lcy-muted">Changing the date here does not log a renewal; use <b>Renewed</b> for that.</p>';
    formPanel(q.id ? 'Edit document' : 'Add document', html, 'req_save', { itemId: i.id, id: q.id || '' }, 'Save', function () {
      load();
      openItem(i.id);
    }, function () { openItem(i.id); });
    if ($id('subReqDel')) {
      $id('subReqDel').addEventListener('click', function () {
        if (!confirm('Remove ' + q.name + ' and its scans?')) { return; }
        L.post('req_delete', { reqId: q.id }).then(function (res) { if (res.status !== 'ok') { alert(res.msg); return; } load(); openItem(i.id); });
      });
    }
  }

  /* ------------------------------------------------------------ start */
  $('#subModal').on('hide.bs.modal', function (ev) {
    if (plainClose) { plainClose = false; return; }
    var f = $id('subForm');
    if (!f) { return; }
    ev.preventDefault();
    if ($(f).serialize() !== formStart && !confirm('Discard what you typed?')) { return; }
    if (formBack) { formBack(); } else { closePanel(); }
  });
  $('#subModal').on('hidden.bs.modal', function () { openId = 0; vaultTimers.forEach(clearTimeout); vaultTimers = []; $id('subModalBody').innerHTML = ''; });
  $id('subAdd').addEventListener('click', function () { itemForm(null); });
  $id('subCQ').addEventListener('input', drawContacts);
  if ($id('subImport')) { $id('subImport').addEventListener('click', function () { importForm(''); }); }
  $id('subCompany').addEventListener('change', function () {
    company = $id('subCompany').value;
    try { localStorage.setItem('wd-sub-company', company); } catch (e) { /* private window */ }
    load();
    if (tab === 'contacts') { loadContacts(); }
  });
  each($id('subTabs'), '.lcy-tab', function (b) { b.addEventListener('click', function () { setTab(b.getAttribute('data-tab')); }); });
  $id('subQ').addEventListener('input', drawList);
  $id('subShowCancelled').addEventListener('change', drawList);

  loadLookups().then(function (ok) {
    if (!ok) { return; }
    load().then(function () { if (BOOT.open) { openItem(BOOT.open); } });
  });
})();
