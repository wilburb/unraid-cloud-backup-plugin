/* Cloud Backup plugin: shared page logic. Loaded by every tab; safe to load twice. */
window.UCB = window.UCB || (function ($) {
  'use strict';

  const URL = '/plugins/unraid-cloud-backup-plugin/include/Actions.php';
  const listeners = [];
  let state = null;
  let timer = null;
  let started = false;

  // ---- helpers ------------------------------------------------------------

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  function money(v) {
    v = Number(v) || 0;
    if (v === 0) return '$0.00';
    if (v < 0.005) return '<$0.01';
    return '$' + v.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  }

  function size(bytes) {
    const gib = (Number(bytes) || 0) / 1073741824;
    if (gib === 0) return '0';
    if (gib < 0.1) return (gib * 1024).toFixed(1) + ' MiB';
    return gib.toLocaleString('en-US', { minimumFractionDigits: 1, maximumFractionDigits: 1 }) + ' GiB';
  }

  function num(n) {
    return (Number(n) || 0).toLocaleString('en-US');
  }

  function pct(f) {
    return ((Number(f) || 0) * 100).toFixed(1) + '%';
  }

  function when(iso) {
    const d = new Date(iso);
    return isNaN(d) ? String(iso) : d.toLocaleString();
  }

  function api(action, data) {
    return $.post(URL, $.extend({ action: action }, data || {}), null, 'json').then(
      function (r) { return r && typeof r === 'object' ? r : { ok: false, error: 'Unexpected reply from the server.' }; },
      function (xhr) { return $.Deferred().resolve({ ok: false, error: 'Request failed (' + (xhr.status || 'no response') + ').' }); }
    );
  }

  function setState(s) {
    state = s;
    listeners.forEach(function (fn) { fn(s); });
    clearTimeout(timer);
    if (s.scanning && s.scanning.running) timer = setTimeout(refresh, 2000);
  }

  function refresh() {
    return api('state').then(function (r) {
      if (r.ok) setState(r);
      return r;
    });
  }

  function start(fn) {
    listeners.push(fn);
    if (state) fn(state);
    if (!started) {
      started = true;
      refresh().then(function (r) {
        if (!r.ok) $('.ucb-msg').first().text(r.error).addClass('ucb-error');
      });
    }
  }

  function message($el, text, isError) {
    $el.text(text || '').toggleClass('ucb-error', !!isError).toggleClass('ucb-ok', !!text && !isError);
  }

  function planName(s, id) {
    if (!id) return 'Not backed up';
    return s.plans[id] ? s.plans[id].name : id;
  }

  // ---- Estimate tab -------------------------------------------------------

  function initEstimate() {
    const $root = $('#ucb-estimate');
    if (!$root.length || $root.data('ready')) return;
    $root.data('ready', true);
    const $msg = $root.find('.ucb-msg');
    const $status = $('#ucb-scan-status');
    const $excl = $('#ucb-scan-excludes');
    const $btn = $('#ucb-scan');
    let exclDirty = false;

    $excl.on('input', function () { exclDirty = true; });

    $btn.on('click', function () {
      if (!window.confirm('Scanning reads every folder in every share. Disks that are spun down will spin up, and a large server can take several minutes.\n\nStart the scan?')) return;
      $btn.prop('disabled', true);
      api('scan_start', { scan_excludes: $excl.val() }).then(function (r) {
        exclDirty = false;
        if (!r.ok) {
          message($msg, r.error, true);
          $btn.prop('disabled', false);
        } else {
          message($msg, '');
        }
        refresh();
      });
    });

    start(function (s) {
      if (!exclDirty && !$excl.is(':focus')) $excl.val(s.settings.scan_excludes);

      const scanning = s.scanning.running;
      $btn.prop('disabled', scanning || !s.array_started);
      if (scanning) {
        $status.text('Scanning… ' + s.scanning.progress);
      } else if (s.scanning.error) {
        $status.text('The last scan failed: ' + s.scanning.error);
      } else if (!s.array_started) {
        $status.text('The array is not started, so shares cannot be scanned.');
      } else if (s.scan) {
        $status.text('Last scan: ' + when(s.scan.scanned_at));
      } else {
        $status.text('No scan yet. Scan results are kept in memory and are cleared when the server restarts.');
      }

      const est = s.estimate;
      const $table = $('#ucb-est-table');
      const $notes = $('#ucb-est-notes').empty();
      if (!est) {
        $table.hide();
        return;
      }
      const classes = est.classes.filter(function (c) { return c !== 'STANDARD'; });

      let head = '<tr><th>Share</th><th>Size</th><th>Files</th><th>Small files</th><th>Changed (30 days)</th>' +
        '<th>Plan</th><th>Per month</th><th>First upload</th><th>Full restore</th>';
      classes.forEach(function (c) { head += '<th class="ucb-whatif">If ' + esc(s.classes[c].label) + '</th>'; });
      head += '</tr>';

      let body = '';
      est.rows.forEach(function (row) {
        const skipped = !row.plan;
        body += '<tr' + (skipped ? ' class="ucb-skipped"' : '') + '><td>' + esc(row.name) + '</td>' +
          '<td>' + size(row.bytes) + '</td><td>' + num(row.files) + '</td><td>' + num(row.small_files) + '</td>' +
          '<td>' + pct(row.churn) + '</td>' +
          '<td>' + esc(planName(s, row.plan)) + (row.assigned ? '' : ' <span class="ucb-dim">(suggested)</span>') + '</td>' +
          '<td>' + (skipped ? '–' : money(row.costs.monthly)) + '</td>' +
          '<td>' + (skipped ? '–' : money(row.costs.upload_ops)) + '</td>' +
          '<td>' + (skipped ? '–' : money(row.costs.restore)) + '</td>';
        classes.forEach(function (c) { body += '<td class="ucb-whatif">' + money(row.what_if[c].monthly) + '</td>'; });
        body += '</tr>';
        row.warnings.forEach(function (w) {
          $notes.append($('<li>').text(row.name + ': ' + w));
        });
      });

      const t = est.totals;
      let foot = '<tr><td>Total (backed-up shares)</td><td>' + size(t.bytes) + '</td><td>' + num(t.files) + '</td><td></td><td></td><td></td>' +
        '<td>' + money(t.monthly) + '</td><td>' + money(t.upload_ops) + '</td><td>' + money(t.restore) + '</td>';
      classes.forEach(function (c) { foot += '<td class="ucb-whatif">' + money(t.what_if[c].monthly) + '</td>'; });
      foot += '</tr>';

      $table.find('thead').html(head);
      $table.find('tbody').html(body);
      $table.find('tfoot').html(foot);
      $table.show();
    });
  }

  // ---- Shares & Plans tab -------------------------------------------------

  const MODES = { copy: 'Copy every file (add-only)', rolling: 'Rolling (recent files only)', packed: 'Packed (one archive per run)' };
  const SCHEDULES = { daily: 'Daily', weekly: 'Weekly', monthly: 'Monthly', custom: 'Custom (cron)' };

  function options(map, selected) {
    return Object.keys(map).map(function (k) {
      return '<option value="' + esc(k) + '"' + (k === selected ? ' selected' : '') + '>' + esc(map[k]) + '</option>';
    }).join('');
  }

  function initShares() {
    const $root = $('#ucb-shares');
    if (!$root.length || $root.data('ready')) return;
    $root.data('ready', true);

    const $shareMsg = $('#ucb-shares-msg');
    const $planMsg = $('#ucb-plans-msg');
    const $shareTable = $('#ucb-share-table');
    const $planTable = $('#ucb-plan-table');
    let sharesDirty = false;
    let plansDirty = false;
    let rows = [];

    // -- shares --

    function recalc() {
      let total = 0;
      $shareTable.find('tbody tr').each(function (i) {
        const plan = $(this).find('select').val();
        const cost = plan && rows[i].plan_costs[plan] ? rows[i].plan_costs[plan].monthly : 0;
        total += cost;
        $(this).find('.ucb-cost').text(plan ? money(cost) : '–');
        $(this).toggleClass('ucb-skipped', !plan);
      });
      $('#ucb-share-total').text(money(total));
    }

    function renderShares(s) {
      const est = s.estimate;
      $('#ucb-shares-empty').toggle(!est);
      $('#ucb-shares-body').toggle(!!est);
      if (!est) return;
      rows = est.rows;
      const planMap = { '': 'Not backed up' };
      Object.keys(s.plans).forEach(function (id) { planMap[id] = s.plans[id].name; });

      let body = '';
      rows.forEach(function (row) {
        const hint = row.assigned ? '' : 'Suggested: ' + planName(s, row.suggested_plan) + ' (' + row.reason + ')';
        body += '<tr><td>' + esc(row.name) + '</td><td>' + size(row.bytes) + '</td><td>' + pct(row.churn) + '</td>' +
          '<td><select>' + options(planMap, row.plan) + '</select>' +
          (hint ? '<div class="ucb-dim">' + esc(hint) + '</div>' : '') + '</td>' +
          '<td><textarea rows="1" spellcheck="false" placeholder="one pattern per line">' + esc(s.excludes[row.name] || '') + '</textarea></td>' +
          '<td class="ucb-cost"></td></tr>';
      });
      $shareTable.find('tbody').html(body);
      $shareTable.find('tbody tr').each(function (i) { $(this).data('name', rows[i].name); });
      recalc();
    }

    $shareTable.on('change input', 'select, textarea', function () {
      sharesDirty = true;
      message($shareMsg, 'Unsaved changes.');
      $shareMsg.removeClass('ucb-ok');
      recalc();
    });
    $shareTable.on('focus', 'textarea', function () { this.rows = 4; });
    $shareTable.on('blur', 'textarea', function () { this.rows = 1; });

    $('#ucb-shares-save').on('click', function () {
      const shares = {};
      $shareTable.find('tbody tr').each(function () {
        shares[$(this).data('name')] = { plan: $(this).find('select').val(), excludes: $(this).find('textarea').val() };
      });
      api('save_shares', { shares: JSON.stringify(shares) }).then(function (r) {
        if (!r.ok) return message($shareMsg, r.error, true);
        sharesDirty = false;
        setState(r);
        message($shareMsg, 'Saved.');
      });
    });

    // -- plans --

    function syncPlanRow($tr) {
      const mode = $tr.find('[data-f=mode]').val();
      const custom = $tr.find('[data-f=schedule]').val() === 'custom';
      $tr.find('[data-f=immutable]').prop('disabled', mode !== 'copy');
      $tr.find('[data-f=max_age_days]').prop('disabled', mode !== 'rolling');
      $tr.find('[data-f=retention_days]').prop('disabled', mode === 'copy');
      $tr.find('[data-f=cron]').toggle(custom);
    }

    function planRow(s, id, plan, isNew) {
      const classMap = {};
      Object.keys(s.classes).forEach(function (c) {
        const min = s.classes[c].min_days;
        classMap[c] = s.classes[c].label + (min ? ' (min ' + min + ' days)' : '');
      });
      const $tr = $('<tr>').data('remote', plan.remote || '').html(
        '<td><input type="text" data-f="id" class="ucb-id" maxlength="32" value="' + esc(id) + '"' + (isNew ? '' : ' readonly') + '></td>' +
        '<td><input type="text" data-f="name" maxlength="60" value="' + esc(plan.name) + '"></td>' +
        '<td><select data-f="class">' + options(classMap, plan.class) + '</select></td>' +
        '<td><select data-f="mode">' + options(MODES, plan.mode) + '</select></td>' +
        '<td><select data-f="schedule">' + options(SCHEDULES, plan.schedule) + '</select>' +
        '<input type="text" data-f="cron" class="ucb-cron" placeholder="0 3 1 * *" value="' + esc(plan.cron) + '"></td>' +
        '<td><input type="checkbox" data-f="immutable"' + (plan.immutable ? ' checked' : '') + '></td>' +
        '<td><input type="number" data-f="max_age_days" min="0" class="ucb-days" value="' + esc(plan.max_age_days || '') + '"></td>' +
        '<td><input type="number" data-f="retention_days" min="0" class="ucb-days" value="' + esc(plan.retention_days || '') + '"></td>' +
        '<td><input type="button" class="ucb-plan-remove" value="Remove"></td>'
      );
      syncPlanRow($tr);
      return $tr;
    }

    function renderPlans(s) {
      const $body = $planTable.find('tbody').empty();
      Object.keys(s.plans).forEach(function (id) { $body.append(planRow(s, id, s.plans[id], false)); });
    }

    function touchPlans() {
      plansDirty = true;
      message($planMsg, 'Unsaved changes.');
      $planMsg.removeClass('ucb-ok');
    }

    $planTable.on('change input', 'input, select', function () {
      syncPlanRow($(this).closest('tr'));
      touchPlans();
    });
    $planTable.on('click', '.ucb-plan-remove', function () {
      $(this).closest('tr').remove();
      touchPlans();
    });
    $('#ucb-plan-add').on('click', function () {
      const first = Object.keys(state.classes)[0];
      $planTable.find('tbody').append(planRow(state, '', {
        name: '', remote: '', class: first, mode: 'copy', schedule: 'weekly', cron: '',
        immutable: true, max_age_days: 0, retention_days: 0
      }, true));
      touchPlans();
    });

    $('#ucb-plans-save').on('click', function () {
      const plans = {};
      let problem = '';
      $planTable.find('tbody tr').each(function () {
        const $tr = $(this);
        const id = $.trim($tr.find('[data-f=id]').val());
        if (!id) problem = 'Every plan needs an id.';
        if (plans[id]) problem = 'Two plans share the id "' + id + '".';
        plans[id] = {
          name: $tr.find('[data-f=name]').val(),
          remote: $tr.data('remote'),
          class: $tr.find('[data-f=class]').val(),
          mode: $tr.find('[data-f=mode]').val(),
          schedule: $tr.find('[data-f=schedule]').val(),
          cron: $tr.find('[data-f=cron]').val(),
          immutable: $tr.find('[data-f=immutable]').is(':checked'),
          max_age_days: $tr.find('[data-f=max_age_days]').val(),
          retention_days: $tr.find('[data-f=retention_days]').val()
        };
      });
      if (problem) return message($planMsg, problem, true);
      api('save_plans', { plans: JSON.stringify(plans) }).then(function (r) {
        if (!r.ok) return message($planMsg, r.error, true);
        plansDirty = false;
        setState(r);
        message($planMsg, 'Saved.');
      });
    });

    start(function (s) {
      // Background refreshes must not wipe edits in progress.
      if (!plansDirty) renderPlans(s);
      if (!sharesDirty) renderShares(s);
    });
  }

  return { initEstimate: initEstimate, initShares: initShares, refresh: refresh };
})(jQuery);
