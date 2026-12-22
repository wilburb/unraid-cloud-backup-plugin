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
    if ((s.scanning && s.scanning.running) || (s.run && s.run.running) || (s.footprint && s.footprint.running) ||
        (s.download && s.download.running) || (s.index && s.index.running) || (s.orphans && s.orphans.running)) timer = setTimeout(refresh, 2000);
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

  // Ask before listing every file name on a remote: show what it will cost. True on a yes.
  function confirmList(s, remote, why) {
    const ix = s.index.remotes[remote];
    let cost;
    if (ix.objects === null) {
      cost = 'How many files are on this remote is not known yet, so the cost cannot be estimated. ' +
        'At this storage class it is about ' + money(ix.per_million) + ' for every million files.';
    } else {
      const basis = { list: 'counted when the list was last made', measured: 'counted by the last "Measure now" on the History tab',
        scan: 'estimated from the last scan of your shares' }[ix.source];
      cost = 'Estimated cost: ' + (ix.fee < 0.005 ? 'less than one cent' : 'about ' + money(ix.fee)) + ' (' + num(ix.requests) +
        ' list ' + (ix.requests === 1 ? 'request' : 'requests') + ' for about ' + num(ix.objects) + ' files, ' + basis + ').';
    }
    return window.confirm(why + ' needs a list of every file name on "' + remote + '". Fetching that list from the cloud costs money.\n\n' +
      cost + '\n\nThis is an estimate, not a quote: the provider bills by the number of list requests. ' +
      'No file contents are read and nothing in the cloud is changed. The list is kept in memory until the server restarts.\n\n' +
      'List the files now?');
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

    // -- patterns skipped in every share --

    const $global = $('#ucb-global-excludes');
    const $globalMsg = $('#ucb-global-msg');
    let globalDirty = false;

    $global.on('input', function () {
      globalDirty = true;
      message($globalMsg, 'Unsaved changes.');
      $globalMsg.removeClass('ucb-ok');
    });
    $('#ucb-global-save').on('click', function () {
      api('save_settings', { settings: JSON.stringify({ global_excludes: $global.val() }) }).then(function (r) {
        if (!r.ok) return message($globalMsg, r.error, true);
        globalDirty = false;
        setState(r);
        message($globalMsg, 'Saved.');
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
      if (!globalDirty && !$global.is(':focus')) $global.val(s.settings.global_excludes);
    });
  }

  // ---- Remotes & Schedule tab ---------------------------------------------

  function scheduleText(s, id) {
    const plan = s.plans[id];
    const preset = { daily: 'Every day at 02:00', weekly: 'Sundays at 02:00', monthly: 'The 1st of each month at 02:00' }[plan.schedule];
    const text = preset || 'Custom: ' + s.plan_cron[id];
    return s.settings.schedules_enabled && plan.remote ? text : text + ' (schedule off)';
  }

  function initRun() {
    const $root = $('#ucb-run');
    if (!$root.length || $root.data('ready')) return;
    $root.data('ready', true);

    const $msg = $('#ucb-run-msg');
    const $status = $('#ucb-run-status');
    const $table = $('#ucb-run-table');
    let dirty = false;

    function touch() {
      dirty = true;
      message($msg, 'Unsaved changes. Save before running.');
      $msg.removeClass('ucb-ok');
      $root.find('.ucb-run-btn, #ucb-run-all, #ucb-run-dry-all').prop('disabled', true);
    }

    function remoteOptions(s, selected) {
      const map = { '': '(none)' };
      Object.keys(s.rclone.remotes).forEach(function (name) {
        const r = s.rclone.remotes[name];
        map[name] = name + (r.encrypted ? ' (encrypted' + (r.base_type ? ', ' + r.base_type : '') + ')' : ' (' + r.type + ', not encrypted)');
      });
      if (selected && !map[selected]) map[selected] = selected + ' (missing)';
      return options(map, selected);
    }

    function renderForm(s) {
      let body = '';
      Object.keys(s.plans).forEach(function (id) {
        const plan = s.plans[id];
        body += '<tr data-id="' + esc(id) + '"><td>' + esc(plan.name) + '</td>' +
          '<td><select>' + remoteOptions(s, plan.remote) + '</select></td>' +
          '<td>' + esc(scheduleText(s, id)) + '</td>' +
          '<td>' + num(s.plan_shares[id]) + '</td>' +
          '<td class="ucb-dim">' + esc((s.plan_notes[id] || []).join(' ')) + '</td>' +
          '<td><input type="button" class="ucb-run-btn" data-dry="1" value="Dry run"> ' +
          '<input type="button" class="ucb-run-btn" data-dry="0" value="Run now"></td></tr>';
      });
      $table.find('tbody').html(body);
      $('#ucb-set-schedules').prop('checked', !!s.settings.schedules_enabled);
      $('#ucb-set-bwlimit').val(s.settings.bwlimit);
      $('#ucb-set-transfers').val(s.settings.transfers);
      $('#ucb-set-checkers').val(s.settings.checkers);
      $('#ucb-set-config').val(s.settings.rclone_config);
    }

    function renderStatus(s) {
      const r = s.rclone;
      let text;
      if (!r.installed) {
        text = 'rclone is not installed. It is built into Unraid 7.2 and later; on older versions install the rclone plugin.';
      } else if (!r.config) {
        text = 'rclone is installed, but its config file could not be found. Enter its path under Settings below.';
      } else if (!Object.keys(r.remotes).length) {
        text = 'rclone is installed, but no remotes are set up yet in ' + r.config + '. See "Add a remote" below.';
      } else {
        text = 'rclone is installed, with ' + Object.keys(r.remotes).length + ' remotes in ' + r.config + '.';
      }
      $('#ucb-rclone-status').text(text);
      $('#ucb-config-used').text(r.config && !s.settings.rclone_config ? 'Using ' + r.config : '');

      const run = s.run;
      $('#ucb-run-stop').toggle(run.running);
      if (run.running) {
        let line = (run.dry_run ? 'Dry run' : 'Backup') + ' in progress';
        if (run.total) line += ': share ' + run.index + ' of ' + run.total + ' (' + run.share + ')';
        if (run.total_bytes) line += ', ' + size(run.bytes) + ' of ' + size(run.total_bytes);
        message($status, line + '…');
        $status.removeClass('ucb-ok');
      } else if (!s.array_started) {
        message($status, 'The array is not started.', true);
      } else if ($status.data('sticky')) {
        $status.data('sticky', false);
      } else {
        message($status, '');
      }

      const idle = !run.running && s.array_started && !dirty;
      $table.find('tbody tr').each(function () {
        const id = $(this).data('id');
        const ready = idle && s.plans[id] && s.plans[id].remote && s.plan_shares[id] > 0;
        $(this).find('.ucb-run-btn').prop('disabled', !ready);
      });
      const any = Object.keys(s.plans).some(function (id) { return s.plans[id].remote && s.plan_shares[id] > 0; });
      $('#ucb-run-all, #ucb-run-dry-all').prop('disabled', !(idle && any));

      const last = s.last_run;
      $('#ucb-last-run').toggle(!!last);
      if (!last) return;
      const label = { ok: 'finished', warning: 'finished with warnings', failed: 'failed', interrupted: 'was stopped' }[last.status] || last.status;
      $('#ucb-last-title').text((last.dry_run ? 'Last dry run' : 'Last run') + ' ' + label);
      const $notes = $('#ucb-last-notes').empty();
      $('#ucb-last-summary').text(when(last.end) + '. ' + (last.message || ''))
        .toggleClass('ucb-error', last.status === 'failed');
      let rows = '';
      last.shares.forEach(function (sh) {
        rows += '<tr><td>' + esc(sh.share) + '</td><td>' + esc(planName(s, sh.plan)) + '</td>' +
          '<td>' + num(sh.files) + '</td><td>' + size(sh.bytes) + '</td>' +
          '<td>' + num(sh.conflicts) + '</td><td>' + num(sh.errors) + '</td>' +
          '<td>' + money(sh.added_monthly) + '</td><td>' + money(sh.upload_ops) + '</td></tr>';
        if (sh.note) $notes.append($('<li>').text(sh.share + ': ' + sh.note));
        if (sh.last_error) $notes.append($('<li>').text(sh.share + ': ' + sh.last_error));
      });
      if (last.shares.length > 1) {
        rows += '<tr><td><b>Total</b></td><td></td><td>' + num(last.files) + '</td><td>' + size(last.bytes) + '</td>' +
          '<td>' + num(last.conflicts) + '</td><td>' + num(last.errors) + '</td>' +
          '<td>' + money(last.added_monthly) + '</td><td>' + money(last.upload_ops) + '</td></tr>';
      }
      $('#ucb-last-table').toggle(last.shares.length > 0).find('tbody').html(rows);
      if (last.dry_run) $notes.append($('<li>').text('A dry run uploads nothing. Files and size are what a real run would upload.'));
      if (last.conflicts) {
        $notes.append($('<li>').text('"Changed, not uploaded" counts files that are already in the cloud but differ from the local copy in size or date. ' +
          'They were left alone because the plan never overwrites. After a real run, the History tab names them.'));
      }
    }

    $root.on('change input', '#ucb-run-table select, #ucb-set-schedules, #ucb-set-bwlimit, #ucb-set-transfers, #ucb-set-checkers, #ucb-set-config', touch);

    $('#ucb-run-save').on('click', function () {
      const plans = {};
      Object.keys(state.plans).forEach(function (id) { plans[id] = $.extend({}, state.plans[id]); });
      $table.find('tbody tr').each(function () {
        const id = $(this).data('id');
        if (plans[id]) plans[id].remote = $(this).find('select').val();
      });
      const settings = {
        schedules_enabled: $('#ucb-set-schedules').is(':checked'),
        bwlimit: $('#ucb-set-bwlimit').val(),
        transfers: $('#ucb-set-transfers').val(),
        checkers: $('#ucb-set-checkers').val(),
        rclone_config: $('#ucb-set-config').val()
      };
      api('save_settings', { settings: JSON.stringify(settings) }).then(function (r) {
        if (!r.ok) return message($msg, r.error, true);
        return api('save_plans', { plans: JSON.stringify(plans) }).then(function (r2) {
          if (!r2.ok) return message($msg, r2.error, true);
          dirty = false;
          setState(r2);
          message($msg, 'Saved.');
        });
      });
    });

    function startRun(plan, dry) {
      const what = plan ? 'the plan "' + planName(state, plan) + '"' : 'every plan that has a remote';
      if (!dry && !window.confirm('This uploads the shares assigned to ' + what + '. Storage and upload fees start to apply.\n\nStart the upload?')) return;
      api('run_start', { plan: plan, dry_run: dry ? '1' : '0' }).then(function (r) {
        if (!r.ok) {
          $status.data('sticky', true);
          message($status, r.error, true);
          return refresh();
        }
        setState(r);
      });
    }

    $table.on('click', '.ucb-run-btn', function () {
      startRun($(this).closest('tr').data('id'), String($(this).data('dry')) === '1');
    });
    $('#ucb-run-dry-all').on('click', function () { startRun('', true); });
    $('#ucb-run-all').on('click', function () { startRun('', false); });
    $('#ucb-run-stop').on('click', function () {
      api('run_stop').then(function (r) {
        if (!r.ok) { $status.data('sticky', true); message($status, r.error, true); }
        refresh();
      });
    });

    // -- add a remote --

    const $nrMsg = $('#ucb-nr-msg');
    const $nrBase = $('#ucb-nr-base');
    const $nrCreate = $('#ucb-nr-create');
    let keyText = '';
    let baseList = '';

    function password() {
      // No look-alike characters, so it can be copied by hand if it has to be.
      const alphabet = 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
      const bytes = new Uint8Array(64);
      window.crypto.getRandomValues(bytes);
      let out = '';
      for (let i = 0; i < bytes.length && out.length < 32; i++) {
        // Skip values that would favour the first letters of the alphabet.
        if (bytes[i] < 224) out += alphabet[bytes[i] % alphabet.length];
      }
      return out;
    }

    function syncNewRemote() {
      const needKey = $nrBase.val() === '';
      $('#ucb-nr-key-row').toggle(needKey);
      const ready = $('#ucb-nr-name').val().trim() && $('#ucb-nr-bucket').val().trim() && $('#ucb-nr-p1').val() && $('#ucb-nr-p2').val() &&
        $('#ucb-nr-saved').is(':checked') && (!needKey || keyText);
      $nrCreate.prop('disabled', !ready);
    }

    $('#ucb-new-remote').on('change input', 'input, select', syncNewRemote);

    $('#ucb-nr-key-file').on('change', function () {
      const file = this.files && this.files[0];
      const $status = $('#ucb-nr-key-status');
      keyText = '';
      if (!file) return syncNewRemote();
      const reader = new FileReader();
      reader.onload = function () {
        let email = '';
        try { email = JSON.parse(reader.result).client_email || ''; } catch (e) { email = ''; }
        if (email) {
          keyText = String(reader.result);
          $status.text('Key for ' + email + '.').removeClass('ucb-error');
        } else {
          $status.text('That file is not a service account key.').addClass('ucb-error');
        }
        syncNewRemote();
      };
      reader.readAsText(file);
    });

    $('#ucb-nr-generate').on('click', function () {
      $('#ucb-nr-p1').val(password());
      $('#ucb-nr-p2').val(password());
      $('#ucb-nr-saved').prop('checked', false);
      syncNewRemote();
    });

    $nrCreate.on('click', function () {
      $nrCreate.prop('disabled', true);
      message($nrMsg, 'Adding…');
      $nrMsg.removeClass('ucb-ok');
      api('remote_create', {
        name: $('#ucb-nr-name').val(), bucket: $('#ucb-nr-bucket').val(), base: $nrBase.val(), key: $nrBase.val() === '' ? keyText : '',
        password: $('#ucb-nr-p1').val(), password2: $('#ucb-nr-p2').val()
      }).then(function (r) {
        if (!r.ok) {
          message($nrMsg, r.error, true);
          return syncNewRemote();
        }
        // The secrets are not kept on the page once the remote exists.
        keyText = '';
        $('#ucb-nr-name, #ucb-nr-bucket, #ucb-nr-p1, #ucb-nr-p2, #ucb-nr-key-file').val('');
        $('#ucb-nr-saved').prop('checked', false);
        $('#ucb-nr-key-status').text('Choose the JSON key file. It is saved on the flash drive.');
        setState(r);
        if (r.created.test) {
          message($nrMsg, 'Added "' + r.created.name + '", but a test listing failed: ' + r.created.test, true);
        } else {
          message($nrMsg, 'Added "' + r.created.name + '" and a test listing worked. Choose it for a plan in the table at the top, then save.');
        }
        syncNewRemote();
      });
    });

    function renderBases(s) {
      const map = { '': 'A new service account key' };
      Object.keys(s.rclone.remotes).forEach(function (name) {
        if (s.rclone.remotes[name].type === 'google cloud storage') map[name] = 'The existing remote "' + name + '"';
      });
      const key = JSON.stringify(map);
      if (key === baseList) return;
      baseList = key;
      const selected = map[$nrBase.val()] ? $nrBase.val() : '';
      $nrBase.html(options(map, selected));
      syncNewRemote();
    }

    start(function (s) {
      if (!dirty) renderForm(s);
      renderStatus(s);
      renderBases(s);
    });
  }

  // ---- History tab ----------------------------------------------------------

  const RESULTS = { ok: 'Finished', warning: 'Finished with warnings', failed: 'Failed', interrupted: 'Stopped' };

  function took(run) {
    const sec = Math.max(0, Math.round((new Date(run.end) - new Date(run.start)) / 1000));
    if (isNaN(sec)) return '';
    if (sec < 60) return sec + ' s';
    if (sec < 3600) return Math.round(sec / 60) + ' min';
    return (sec / 3600).toFixed(1) + ' h';
  }

  function initHistory() {
    const $root = $('#ucb-history');
    if (!$root.length || $root.data('ready')) return;
    $root.data('ready', true);

    const $fpMsg = $('#ucb-fp-status');
    const $fpBtn = $('#ucb-fp-measure');
    const $histMsg = $('#ucb-hist-msg');
    const $hist = $('#ucb-hist-table');
    let runs = [];
    let lastEnd = null;
    let wasRunning = false;

    function renderFootprint(s) {
      const fp = s.footprint;
      const $notes = $('#ucb-fp-notes').empty();
      $fpBtn.prop('disabled', fp.running || !fp.remotes.length || !s.rclone.installed);
      if (fp.running) {
        message($fpMsg, 'Measuring…');
        $fpMsg.removeClass('ucb-ok');
      } else if ($fpMsg.data('sticky')) {
        $fpMsg.data('sticky', false);
      } else if (!fp.remotes.length) {
        message($fpMsg, 'No plan has a remote yet.');
        $fpMsg.removeClass('ucb-ok');
      } else {
        message($fpMsg, fp.measured_at ? 'Measured ' + when(fp.measured_at) : 'Not measured since the server started.');
        $fpMsg.removeClass('ucb-ok');
      }
      const measured = fp.remotes.filter(function (r) { return r.measured; });
      let rows = '';
      measured.forEach(function (r) {
        rows += '<tr><td>' + esc(r.remote) + '</td><td>' + esc(r.plans.join(', ')) + '</td>' +
          '<td>' + esc(s.classes[r.class] ? s.classes[r.class].label : r.class) + '</td>' +
          '<td>' + (r.error ? '–' : num(r.count)) + '</td><td>' + (r.error ? '–' : size(r.bytes)) + '</td>' +
          '<td>' + (r.error ? '–' : money(r.monthly)) + '</td></tr>';
        if (r.error) $notes.append($('<li>').text(r.remote + ' could not be measured: ' + r.error));
      });
      $('#ucb-fp-table').toggle(measured.length > 0).find('tbody').html(rows);
      $('#ucb-fp-table tfoot').html(measured.length > 1
        ? '<tr><td>Total</td><td></td><td></td><td></td><td></td><td>' + money(fp.monthly) + '</td></tr>' : '');
      if (measured.length) {
        $notes.append($('<li>').text('The monthly figure is storage only, at the price of the plan\'s storage class. ' +
          'Minimum storage periods, old versions, and fees are not included.'));
      }
    }

    function detail(run, index) {
      let html = '<td colspan="10"><table class="ucb-inner"><thead><tr><th>Share</th><th>Plan</th><th>Files</th><th>Size</th>' +
        '<th>Changed, not uploaded</th><th>Errors</th><th>Adds per month</th><th>Upload fees</th><th></th></tr></thead><tbody>';
      run.shares.forEach(function (sh, i) {
        const hasProblems = (sh.conflicts || sh.errors) && sh.log_here;
        html += '<tr><td>' + esc(sh.share) + '</td><td>' + esc(planName(state, sh.plan)) + '</td>' +
          '<td>' + num(sh.files) + '</td><td>' + size(sh.bytes) + '</td><td>' + num(sh.conflicts) + '</td>' +
          '<td>' + num(sh.errors) + '</td><td>' + money(sh.added_monthly) + '</td><td>' + money(sh.upload_ops) + '</td>' +
          '<td>' + (hasProblems ? '<input type="button" class="ucb-problems" data-run="' + index + '" data-share="' + i + '" value="Show files">' : '') + '</td></tr>';
        const notes = [sh.note, sh.last_error].filter(Boolean);
        if (notes.length) html += '<tr><td colspan="9" class="ucb-dim">' + esc(notes.join(' ')) + '</td></tr>';
        if ((sh.conflicts || sh.errors) && !sh.log_here) {
          html += '<tr><td colspan="9" class="ucb-dim">The log that names the files is no longer in memory.</td></tr>';
        }
      });
      if (!run.shares.length) html += '<tr><td colspan="9" class="ucb-dim">' + esc(run.message || 'No shares were uploaded.') + '</td></tr>';
      return html + '</tbody></table><div class="ucb-problem-list"></div></td>';
    }

    function renderHistory() {
      let rows = '';
      runs.forEach(function (run, i) {
        rows += '<tr class="ucb-run-row" data-run="' + i + '"><td>' + esc(when(run.end)) + '</td>' +
          '<td' + (run.status === 'ok' ? '' : ' class="ucb-error"') + '>' + esc(RESULTS[run.status] || run.status) + '</td>' +
          '<td>' + num(run.shares.length) + '</td><td>' + num(run.files) + '</td><td>' + size(run.bytes) + '</td>' +
          '<td>' + num(run.conflicts) + '</td><td>' + num(run.errors) + '</td>' +
          '<td>' + money(run.added_monthly) + '</td><td>' + money(run.upload_ops) + '</td><td>' + esc(took(run)) + '</td></tr>';
      });
      $hist.toggle(runs.length > 0).find('tbody').html(rows);
      message($histMsg, runs.length ? '' : 'No runs recorded yet.');
      $histMsg.removeClass('ucb-ok');
    }

    function loadHistory() {
      api('history').then(function (r) {
        if (!r.ok) return message($histMsg, r.error, true);
        runs = r.runs;
        renderHistory();
      });
    }

    $hist.on('click', '.ucb-run-row', function () {
      const $row = $(this);
      const $next = $row.next('.ucb-run-detail');
      if ($next.length) return $next.remove();
      const i = Number($row.data('run'));
      $row.after($('<tr class="ucb-run-detail">').html(detail(runs[i], i)));
    });

    $hist.on('click', '.ucb-problems', function () {
      const sh = runs[Number($(this).data('run'))].shares[Number($(this).data('share'))];
      const $list = $(this).closest('td[colspan]').find('.ucb-problem-list').text('Reading the log…');
      api('problems', { log: sh.log }).then(function (r) {
        if (!r.ok || !r.found) return $list.text(r.error || 'The log is no longer in memory.');
        const $ul = $('<ul class="ucb-note">');
        r.lines.forEach(function (l) {
          const changed = l.msg.indexOf('immutable file modified') !== -1;
          $ul.append($('<li>').text((l.object ? l.object + ': ' : '') + (changed ? 'changed locally, cloud copy left alone' : l.msg)));
        });
        if (r.more) $ul.append($('<li>').text('More lines were left out.'));
        if (!r.lines.length) $ul.append($('<li>').text('The log names no files.'));
        $list.empty().append($('<p>').text(sh.share + ':')).append($ul);
      });
    });

    $fpBtn.on('click', function () {
      $fpBtn.prop('disabled', true);
      api('footprint_start').then(function (r) {
        if (!r.ok) {
          $fpMsg.data('sticky', true);
          message($fpMsg, r.error, true);
          return refresh();
        }
        setState(r);
      });
    });

    start(function (s) {
      renderFootprint(s);
      // Load the list at first, and again when a run ends while the tab is open.
      const end = s.last_run ? s.last_run.end : '';
      if (lastEnd === null || (end !== lastEnd && !s.run.running) || (wasRunning && !s.run.running)) loadHistory();
      lastEnd = end;
      wasRunning = s.run.running;
    });
  }

  // ---- Restore tab ----------------------------------------------------------

  function initRestore() {
    const $root = $('#ucb-restore');
    if (!$root.length || $root.data('ready')) return;
    $root.data('ready', true);

    const $msg = $('#ucb-rs-msg');
    const $dirMsg = $('#ucb-rs-dir-msg');
    const $dir = $('#ucb-rs-dir');
    const $remote = $('#ucb-rs-remote');
    const $table = $('#ucb-rs-table');
    const $notes = $('#ucb-rs-notes');
    const $filter = $('#ucb-rs-filter');
    const $count = $('#ucb-rs-count');
    const $q = $('#ucb-rs-q');
    const $found = $('#ucb-rs-found');
    const $searchMsg = $('#ucb-rs-search-msg');
    const $listStatus = $('#ucb-rs-list-status');
    const $listBtn = $('#ucb-rs-list');
    const $rows = $root.find('.ucb-rs-rows');
    let remote = null;
    let path = '';
    let entries = [];
    let canVersion = false;
    let dirDirty = false;
    let remoteList = '';
    let sawDownload = false;
    let wasListing = false;
    let pendingSearch = false;

    function join(name) { return path ? path + '/' + name : name; }
    function parent(p) { const i = p.lastIndexOf('/'); return i === -1 ? '' : p.slice(0, i); }
    // The message line that belongs to the table a row is in.
    function msgFor($el) { return $el.closest('table.ucb-rs-rows').is($found) ? $searchMsg : $msg; }

    function crumbs() {
      const $c = $('#ucb-rs-crumbs').empty();
      $c.append($('<a href="#">').text(remote + ':').data('path', ''));
      let sofar = '';
      path.split('/').filter(Boolean).forEach(function (part) {
        sofar = sofar ? sofar + '/' + part : part;
        $c.append(' / ').append($('<a href="#">').text(part).data('path', sofar));
      });
    }

    // One table row for a file or folder. LABEL is the HTML of the first cell.
    function row(full, e, label, versions) {
      return '<tr data-path="' + esc(full) + '" data-dir="' + (e.dir ? '1' : '0') + '" data-size="' + esc(e.size) + '"><td>' + label + '</td>' +
        '<td>' + (e.dir ? '' : size(e.size) || '0') + '</td><td>' + (e.dir || !e.modified ? '' : esc(when(e.modified))) + '</td><td>' +
        (!e.dir && versions ? '<input type="button" class="ucb-rs-versions" value="Versions"> ' : '') +
        '<input type="button" class="ucb-rs-download" value="' + (e.dir ? 'Download folder' : 'Download') + '"></td></tr>';
    }

    function render() {
      const f = $filter.val().trim().toLowerCase();
      let rows = '';
      let shown = 0;
      entries.forEach(function (e) {
        if (f && e.name.toLowerCase().indexOf(f) === -1) return;
        shown++;
        rows += row(join(e.name), e, e.dir ? '<a href="#" class="ucb-rs-open">' + esc(e.name) + '/</a>' : esc(e.name), canVersion);
      });
      $count.text(f ? num(shown) + ' of ' + num(entries.length) + ' shown' : '');
      $table.toggle(entries.length > 0).find('tbody').html(rows);
    }

    // open(PATH [, DONE]): list a folder; DONE is a message to show once it is listed.
    function open(to, done) {
      if (!remote) return;
      path = to;
      crumbs();
      $filter.val('');
      message($msg, 'Listing…');
      $msg.removeClass('ucb-ok');
      $notes.empty();
      api('browse', { remote: remote, path: path }).then(function (r) {
        if (!r.ok) { entries = []; render(); return message($msg, r.error, true); }
        entries = r.entries;
        canVersion = r.versions;
        render();
        message($msg, done || (entries.length ? '' : 'Nothing has been uploaded here.'));
        if (!done) $msg.removeClass('ucb-ok');
        if (r.truncated) $notes.append($('<li>').text('This folder has more entries than can be shown, and the filter only looks at the ones shown. Use the search below, or the terminal commands on the Help tab, for the rest.'));
        if (!canVersion) $notes.append($('<li>').text('Older versions can only be listed for an encrypted remote on Google Cloud Storage that signs in with a service account key.'));
      });
    }

    $filter.on('input', render);
    $filter.add($q).on('keydown', function (ev) {
      if (ev.key !== 'Enter') return;
      ev.preventDefault();
      if (this === $q[0]) $('#ucb-rs-search').trigger('click');
    });

    $('#ucb-rs-crumbs').on('click', 'a', function (ev) { ev.preventDefault(); open($(this).data('path')); });
    $rows.on('click', '.ucb-rs-open', function (ev) {
      ev.preventDefault();
      open($(this).attr('data-goto') !== undefined ? $(this).attr('data-goto') : $(this).closest('tr').attr('data-path'));
    });
    $remote.on('change', function () {
      remote = $remote.val();
      pendingSearch = false;
      $found.hide().find('tbody').empty();
      message($searchMsg, '');
      open('');
      listStatus(state);
    });

    $rows.on('click', '.ucb-rs-download', function () {
      const $tr = $(this).closest('tr');
      const $m = msgFor($tr);
      const target = $tr.attr('data-path');
      const isDir = $tr.attr('data-dir') === '1';
      if (!state.settings.restore_dir) return message($m, 'Set a restore folder first.', true);
      if (!window.confirm('Download "' + target + '" into ' + state.settings.restore_dir + '/' + remote + '?\n\n' +
        'The provider charges retrieval and download fees for what is downloaded' + (isDir ? '' : ' (' + (size($tr.attr('data-size')) || '0') + ')') + '.')) return;
      api('download_start', { remote: remote, path: target, dir: isDir ? '1' : '0' }).then(function (r) {
        if (!r.ok) return message($m, r.error, true);
        setState(r);
      });
    });

    $rows.on('click', '.ucb-rs-versions', function () {
      const $row = $(this).closest('tr');
      const $next = $row.next('.ucb-run-detail');
      if ($next.length) return $next.remove();
      const target = $row.attr('data-path');
      const $cell = $('<td colspan="4">').text('Asking the bucket…');
      $row.after($('<tr class="ucb-run-detail">').append($cell));
      api('versions', { remote: remote, path: target }).then(function (r) {
        if (!r.ok) return $cell.text(r.error).addClass('ucb-error');
        const old = r.versions.filter(function (v) { return !v.current; });
        if (!old.length) {
          return $cell.text('The bucket holds no older version of this file. Older versions exist only if the file was overwritten while the bucket kept versions.');
        }
        let html = '<table class="ucb-inner"><thead><tr><th>Uploaded</th><th>Size</th><th></th><th></th></tr></thead><tbody>';
        r.versions.forEach(function (v, i) {
          html += '<tr><td>' + esc(when(v.uploaded)) + '</td><td>' + (size(v.size) || '0') + '</td>' +
            '<td class="ucb-dim">' + (v.current ? 'current' : 'restoring costs about ' + money(v.fee)) + '</td>' +
            '<td>' + (v.current ? '' : '<input type="button" class="ucb-rs-restore" data-v="' + i + '" value="Restore as a copy">') + '</td></tr>';
        });
        $cell.html(html + '</tbody></table>').data('versions', r.versions).data('path', target);
      });
    });

    $rows.on('click', '.ucb-rs-restore', function () {
      const $cell = $(this).closest('td[colspan]');
      const $m = msgFor($cell.closest('tr'));
      const v = $cell.data('versions')[Number($(this).data('v'))];
      const target = $cell.data('path');
      let text = 'This copies the version uploaded ' + when(v.uploaded) + ' to a new file in the cloud:\n\n' + v.restored_as + '\n\n' +
        'Nothing is replaced. One-time fee about ' + money(v.fee) + '; the copy adds ' + money(v.monthly) + ' a month';
      if (v.min_days) text += ' and is billed for at least ' + v.min_days + ' days';
      if (!window.confirm(text + '.\n\nRestore this version?')) return;
      message($m, 'Restoring…');
      $m.removeClass('ucb-ok');
      api('restore_version', { remote: remote, path: target, generation: v.generation }).then(function (r) {
        if (!r.ok) return message($m, r.error, true);
        if ($m === $searchMsg) message($m, 'Restored as "' + r.restored + '". It is shown in its folder above.');
        // The folder that holds the file is opened, where the copy can be downloaded.
        open(parent(target), 'Restored as "' + r.restored + '". Use Download to bring it to the server.');
      });
    });

    // ---- search the whole remote ----

    function listStatus(s) {
      const ix = s && remote ? s.index.remotes[remote] : null;
      const listingThis = !!ix && s.index.running && s.index.listing === remote;
      $q.add('#ucb-rs-search').add($listBtn).toggle(!!ix);
      if (!ix) return $listStatus.text('');
      $listBtn.prop('disabled', s.index.running).val(ix.listed_at ? 'Refresh the list' : 'List files');
      let text = ix.listed_at ? 'File list from ' + when(ix.listed_at) + ': ' + num(ix.count) + ' files.' : 'No file list yet.';
      if (listingThis) text = 'Listing the files on ' + remote + '… This can take several minutes on a large remote.';
      else if (ix.error) text += ' The last listing failed: ' + ix.error;
      $listStatus.text(text).toggleClass('ucb-error', !listingThis && !!ix.error);
    }

    // Ask before listing: show what it will cost, and start only on a yes.
    function askList() {
      if (!confirmList(state, remote, 'Searching')) return false;
      message($searchMsg, '');
      api('index_start', { remote: remote, agreed: '1' }).then(function (r) {
        if (!r.ok) { pendingSearch = false; return message($searchMsg, r.error, true); }
        setState(r);
        // A small remote can be listed before this reply arrives.
        if (!r.index.running && pendingSearch) {
          pendingSearch = false;
          if (r.index.remotes[remote] && r.index.remotes[remote].listed_at) search();
        }
      });
      return true;
    }

    function search() {
      const q = $q.val().trim();
      message($searchMsg, 'Searching…');
      $searchMsg.removeClass('ucb-ok');
      api('search', { remote: remote, q: q }).then(function (r) {
        if (!r.ok) { $found.hide(); return message($searchMsg, r.error, true); }
        let rows = '';
        r.matches.forEach(function (m) {
          const dir = parent(m.path);
          const name = dir ? m.path.slice(dir.length + 1) : m.path;
          rows += row(m.path, { dir: false, size: m.size, modified: m.modified },
            '<a href="#" class="ucb-rs-open" data-goto="' + esc(dir) + '" title="Open this folder above">' + esc(dir ? dir + '/' : remote + ':') + '</a> ' + esc(name), r.versions);
        });
        $found.toggle(r.matches.length > 0).find('tbody').html(rows);
        message($searchMsg, !r.total ? 'No file name among ' + num(r.searched) + ' contains that.' :
          r.total > r.matches.length ? 'Showing the first ' + num(r.matches.length) + ' of ' + num(r.total) + ' matches. Add another word to narrow it down.' :
            num(r.total) + (r.total === 1 ? ' match.' : ' matches.'));
        $searchMsg.removeClass('ucb-ok');
      });
    }

    $('#ucb-rs-search').on('click', function () {
      if (!state || !remote || !state.index.remotes[remote]) return;
      if ($q.val().trim().length < 2) return message($searchMsg, 'Type at least two characters of the name to search for.', true);
      if (state.index.running) {
        pendingSearch = state.index.listing === remote;
        return message($searchMsg, pendingSearch ? 'The search will run when the file list is ready.' : 'Another remote is being listed. Try again when it has finished.', !pendingSearch);
      }
      if (state.index.remotes[remote].listed_at) return search();
      pendingSearch = askList();
    });
    $listBtn.on('click', function () {
      if (state && remote && state.index.remotes[remote] && !state.index.running) askList();
    });

    $dir.on('input', function () { dirDirty = true; });
    $('#ucb-rs-dir-save').on('click', function () {
      api('save_settings', { settings: JSON.stringify({ restore_dir: $dir.val() }) }).then(function (r) {
        if (!r.ok) return message($dirMsg, r.error, true);
        dirDirty = false;
        setState(r);
        message($dirMsg, 'Saved.');
      });
    });

    start(function (s) {
      if (!dirDirty && !$dir.is(':focus')) $dir.val(s.settings.restore_dir);

      const map = {};
      s.footprint.remotes.forEach(function (r) { map[r.remote] = r.remote + ' (' + r.plans.join(', ') + ')'; });
      const key = JSON.stringify(map);
      if (key !== remoteList) {
        remoteList = key;
        const names = Object.keys(map);
        if (!names.length) {
          remote = null;
          $remote.hide();
          $filter.hide();
          message($msg, 'No plan has a remote yet, so there is nothing to browse.');
          $msg.removeClass('ucb-ok');
        } else {
          if (names.indexOf(remote) === -1) remote = names[0];
          $remote.show().html(options(map, remote));
          $filter.show();
          open('');
        }
      }

      listStatus(s);
      const listingThis = s.index.running && s.index.listing === remote;
      if (wasListing && !listingThis && pendingSearch) {
        pendingSearch = false;
        if (remote && s.index.remotes[remote] && s.index.remotes[remote].listed_at && $q.val().trim().length >= 2) search();
        else message($searchMsg, '');
      }
      wasListing = listingThis;

      const d = s.download;
      if (d.active && (d.running || sawDownload)) {
        sawDownload = true;
        if (d.running) {
          message($dirMsg, 'Downloading "' + d.path + '"…');
          $dirMsg.removeClass('ucb-ok');
        } else if (d.ok) {
          message($dirMsg, 'Downloaded to ' + d.dest + '. Files that were already there were skipped.');
        } else {
          message($dirMsg, 'The download failed: ' + d.error, true);
        }
      }
    });
  }

  // ---- Cloud Only tab -------------------------------------------------------

  function initOrphans() {
    const $root = $('#ucb-orphans');
    if (!$root.length || $root.data('ready')) return;
    $root.data('ready', true);

    const $remote = $('#ucb-or-remote');
    const $msg = $('#ucb-or-msg');
    const $status = $('#ucb-or-status');
    const $listBtn = $('#ucb-or-list');
    const $cmpBtn = $('#ucb-or-compare');
    const $shares = $('#ucb-or-shares');
    const $files = $('#ucb-or-files');
    const $filesMsg = $('#ucb-or-files-msg');
    const $table = $('#ucb-or-table');
    const $q = $('#ucb-or-q');
    let remote = null;
    let remoteList = '';
    let shown = '';
    let compareNext = false;
    let wasListing = false;

    function showFiles() {
      if (!remote) return;
      message($filesMsg, 'Reading…');
      $filesMsg.removeClass('ucb-ok');
      api('orphans', { remote: remote, q: $q.val() }).then(function (r) {
        if (!r.ok) { $table.hide(); return message($filesMsg, r.error, true); }
        let rows = '';
        r.matches.forEach(function (m) {
          rows += '<tr><td>' + esc(m.path) + '</td><td>' + (size(m.size) || '0') + '</td><td>' + (m.modified ? esc(when(m.modified)) : '') + '</td></tr>';
        });
        $table.toggle(r.matches.length > 0).find('tbody').html(rows);
        message($filesMsg, !r.total ? 'No file name contains that.' :
          r.total > r.matches.length ? 'Showing the first ' + num(r.matches.length) + ' of ' + num(r.total) + ' files. Type part of a name to narrow it down.' :
            num(r.total) + (r.total === 1 ? ' file.' : ' files.'));
        $filesMsg.removeClass('ucb-ok');
      });
    }

    function compare() {
      api('orphans_start', { remote: remote }).then(function (r) {
        if (!r.ok) return message($msg, r.error, true);
        message($msg, '');
        setState(r);
      });
    }

    function render(s) {
      const ix = remote ? s.index.remotes[remote] : null;
      const or = remote ? s.orphans.remotes[remote] : null;
      $listBtn.add($cmpBtn).toggle(!!ix);
      if (!ix || !or) return;
      const listingThis = s.index.running && s.index.listing === remote;
      const comparingThis = s.orphans.running && s.orphans.comparing === remote;
      $listBtn.prop('disabled', s.index.running).val(ix.listed_at ? 'Refresh the list' : 'List files');
      $cmpBtn.prop('disabled', !ix.listed_at || s.index.running || s.orphans.running || !s.array_started);

      let text = ix.listed_at ? 'File list from ' + when(ix.listed_at) + ': ' + num(ix.count) + ' files.' : 'No file list yet. List the files first.';
      if (listingThis) text = 'Listing the files on ' + remote + '… This can take several minutes on a large remote.';
      else if (comparingThis) text = 'Comparing ' + num(ix.count) + ' files with the server…';
      else if (ix.error) text += ' The last listing failed: ' + ix.error;
      else if (or.error) text += ' The last comparison failed: ' + or.error;
      else if (!s.array_started) text += ' The array is not started, so the shares cannot be read.';
      else if (or.compared_at) {
        text += ' Compared ' + when(or.compared_at) + ': ' + (or.count
          ? num(or.count) + ' of ' + num(or.checked) + ' files (' + size(or.bytes) + ', ' + money(or.monthly) + ' a month) are no longer on the server.'
          : 'all ' + num(or.checked) + ' files are still on the server.');
        if (or.stale) text += ' The file list has been refreshed since; compare again to bring this up to date.';
      }
      $status.text(text).toggleClass('ucb-error', !listingThis && !comparingThis && !!(ix.error || or.error));

      const has = !!or.compared_at && or.count > 0 && !comparingThis;
      let rows = '';
      or.shares.forEach(function (sh) {
        rows += '<tr><td>' + esc(sh.name || '(top of the remote)') + '</td><td>' + num(sh.count) + '</td><td>' + size(sh.bytes) + '</td>' +
          '<td>' + money(sh.monthly) + '</td><td class="ucb-dim">' + (sh.gone ? 'This share is no longer on the server.' : '') + '</td></tr>';
      });
      $shares.toggle(has).find('tbody').html(rows);
      $shares.find('tfoot').html(or.shares.length > 1
        ? '<tr><td>Total</td><td>' + num(or.count) + '</td><td>' + size(or.bytes) + '</td><td>' + money(or.monthly) + '</td><td></td></tr>' : '');
      $files.toggle(has);
      // Show the files once for each new result.
      const key = has ? remote + ' ' + or.compared_at : '';
      if (key !== shown) {
        shown = key;
        $table.hide().find('tbody').empty();
        message($filesMsg, '');
        if (has) showFiles();
      }
    }

    $remote.on('change', function () {
      remote = $remote.val();
      compareNext = false;
      message($msg, '');
      $q.val('');
      render(state);
    });

    $listBtn.on('click', function () {
      if (!state || !remote || !state.index.remotes[remote] || state.index.running) return;
      if (!confirmList(state, remote, 'Finding files that are no longer on the server')) return;
      api('index_start', { remote: remote, agreed: '1' }).then(function (r) {
        if (!r.ok) return message($msg, r.error, true);
        message($msg, '');
        compareNext = true;
        setState(r);
      });
    });

    $cmpBtn.on('click', function () {
      if (!window.confirm('Comparing looks up every file of the list on the server. Disks that are spun down will spin up, and a large remote can take several minutes. ' +
        'Nothing is changed, and nothing is asked of the cloud.\n\nCompare now?')) return;
      compare();
    });

    $('#ucb-or-show').on('click', showFiles);
    $q.on('keydown', function (ev) {
      if (ev.key !== 'Enter') return;
      ev.preventDefault();
      showFiles();
    });

    start(function (s) {
      const map = {};
      s.footprint.remotes.forEach(function (r) { map[r.remote] = r.remote + ' (' + r.plans.join(', ') + ')'; });
      const key = JSON.stringify(map);
      if (key !== remoteList) {
        remoteList = key;
        const names = Object.keys(map);
        if (!names.length) {
          remote = null;
          $remote.hide();
          $status.text('No plan has a remote yet, so there is nothing to compare.');
        } else {
          if (names.indexOf(remote) === -1) remote = names[0];
          $remote.show().html(options(map, remote));
        }
      }
      // A list that was asked for here is compared as soon as it is ready.
      const listingThis = s.index.running && s.index.listing === remote;
      if (compareNext && !listingThis && (wasListing || !s.index.running)) {
        compareNext = false;
        if (remote && s.index.remotes[remote] && s.index.remotes[remote].listed_at && !s.index.remotes[remote].error &&
            s.array_started && !s.orphans.running) compare();
      }
      wasListing = listingThis;
      render(s);
    });
  }

  // ---- Restore and Help tab -------------------------------------------------

  function initHelp() {
    const $root = $('#ucb-help');
    if (!$root.length || $root.data('ready')) return;
    $root.data('ready', true);

    start(function (s) {
      if (s.rclone.config) $('#ucb-help-config').text(s.rclone.config);

      let rows = '';
      Object.keys(s.plans).forEach(function (id) {
        const plan = s.plans[id];
        rows += '<tr><td>' + esc(plan.name) + '</td><td>' + (plan.remote ? '<code>' + esc(plan.remote) + '</code>' : '(none)') + '</td>' +
          '<td>' + esc(MODES[plan.mode] || plan.mode) + '</td><td>' + num(s.plan_shares[id]) + '</td></tr>';
      });
      $('#ucb-help-plans').toggle(rows !== '').find('tbody').html(rows);

      const est = s.estimate;
      let costs = '';
      if (est) {
        est.rows.forEach(function (row) {
          if (!row.plan || !row.assigned) return;
          costs += '<tr><td>' + esc(row.name) + '</td><td>' + esc(planName(s, row.plan)) + '</td>' +
            '<td>' + size(row.bytes) + '</td><td>' + money(row.costs.restore) + '</td></tr>';
        });
      }
      $('#ucb-help-costs').toggle(costs !== '').find('tbody').html(costs);
      $('#ucb-help-noscan').toggle(!est);
    });
  }

  return { initEstimate: initEstimate, initShares: initShares, initRun: initRun, initHistory: initHistory, initRestore: initRestore, initOrphans: initOrphans, initHelp: initHelp, refresh: refresh };
})(jQuery);
