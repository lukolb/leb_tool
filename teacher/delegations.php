<?php
// teacher/delegations.php
declare(strict_types=1);

require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/_layout.php';
require_teacher();

$pageTitle = t('teacher.delegations.title', 'Delegationen');
$pageIntro = t('teacher.delegations.intro', 'Hier siehst du offene und fertiggemeldete Delegationen – sowohl <strong>an dich</strong> als auch <strong>an andere</strong>. Fertiggemeldete Bereiche bleiben sichtbar, sind aber bis zu einer erneuten Freigabe schreibgeschützt.');
$pageSearchLabel = t('teacher.delegations.search', 'Suche');
$pageSearchPlaceholder = t('teacher.delegations.search_placeholder', 'Klasse / Gruppe / Kollege…');
$pageSearchHint = t('teacher.delegations.search_hint', '„Bearbeiten…“ öffnet den Dialog zum Zuweisen/Status/Kommentar.');
$statusOpen = t('teacher.delegations.status.open', 'offen');
$statusDone = t('teacher.delegations.status.done', 'fertig');
$modalTitle = t('teacher.delegations.modal.title', 'Delegation bearbeiten');
$modalDelegatedTo = t('teacher.delegations.modal.delegated_to', 'Delegiert an');
$modalUserFilterLabel = t('teacher.entry.delegation_edit.users_filter_label', 'Lehrkräfte filtern');
$modalUserFilterPlaceholder = t('teacher.entry.delegation_edit.users_filter_placeholder', 'Nach Namen tippen …');
$modalUserFilterEmpty = t('teacher.entry.delegation_edit.users_filter_empty', 'Keine passende Lehrkraft gefunden.');
$modalClearNote = t('teacher.delegations.modal.clear_note', '„— aufheben —“ entfernt die Delegation komplett.');
$modalStatus = t('teacher.delegations.modal.status', 'Status');
$modalComment = t('teacher.delegations.modal.comment', 'Kommentar');
$modalCommentPlaceholder = t('teacher.delegations.modal.comment_placeholder', 'z.B. bitte prüfen…');
$modalClose = t('teacher.delegations.modal.close', 'Schließen');
$modalSave = t('teacher.delegations.modal.save', 'Speichern');
$emptyText = t('teacher.delegations.empty', 'Keine Delegationen vorhanden.');
$badgeAssigned = t('teacher.delegations.badge.assigned', '{who}');
$badgeRemoved = t('teacher.delegations.badge.removed', 'aufgehoben');
$statusLabel = t('teacher.delegations.status_label', 'Status:');
$delegatedLabel = t('teacher.delegations.delegated_label', 'Delegiert an:');
$clearShort = t('teacher.delegations.modal.clear_short', 'aufheben');
$mailFailed = t('teacher.delegations.mail_failed', 'Die Änderung wurde gespeichert, aber {failed} von {expected} E-Mail-Benachrichtigungen konnten vom Mailserver nicht angenommen werden.');
$doneReadonly = t('teacher.delegations.done_readonly', 'Fertiggemeldete Delegationen sind schreibgeschützt. Kommentaränderungen bleiben möglich.');
$doneActionDisabled = t('teacher.delegations.done_action_disabled', 'Nach der Fertigmeldung nicht mehr verfügbar');
$viewCompleted = t('teacher.delegations.view_completed', 'Ansehen');
$reopenRequest = t('teacher.delegations.reopen_request', 'Wiederöffnung beantragen');
$reopenRequestAgain = t('teacher.delegations.reopen_request_again', 'Anfrage erneut senden');
$reopenPending = t('teacher.delegations.reopen_pending', 'Wiederöffnung beantragt');

render_teacher_header($pageTitle);
?>

<div class="card">
  <h1><?=h($pageTitle)?></h1>
  <p class="muted" style="margin-top:-6px;"><?=$pageIntro?></p>

  <div class="row" style="gap:10px; align-items:flex-end; flex-wrap:wrap; display: none;">
    <div style="min-width:260px;">
      <label class="label"><?=h($pageSearchLabel)?></label>
      <input class="input" id="q" type="search" placeholder="<?=h($pageSearchPlaceholder)?>" style="width:100%;">
    </div>
    <div class="muted" style="padding-bottom:10px;"><?=h($pageSearchHint)?></div>
  </div>
</div>

<div id="errBox" class="card" style="display:none;"><div class="alert danger"><strong id="errMsg"></strong></div></div>

<div class="card" id="listCard" style="display:none;">
  <div id="list"></div>
</div>

<div id="dlgEdit" class="modal" style="display:none;">
  <div class="modal-backdrop" data-close="1"></div>
  <div class="modal-card" style="width:min(860px, calc(100vw - 24px));">
    <div class="row" style="align-items:center; justify-content:space-between; gap:10px;">
      <h3 style="margin:0;"><?=h($modalTitle)?></h3>
    </div>

    <div class="muted" style="margin-top:6px;" id="dlgMeta">—</div>

    <div class="row" style="gap:10px; margin-top:12px; align-items:flex-end; flex-wrap:wrap;">
      <div style="min-width:280px;">
        <label class="label"><?=h($modalDelegatedTo)?></label>
        <input class="input" id="dlgUserFilter" type="search" autocomplete="off" placeholder="<?=h($modalUserFilterPlaceholder)?>" aria-label="<?=h($modalUserFilterLabel)?>" style="width:100%; margin-bottom:6px;">
        <div id="dlgUsers" class="input" style="width:100%; padding:8px; max-height:220px; overflow:auto;"></div>
        <div id="dlgUsersEmpty" class="muted" style="font-size:12px; margin-top:4px; display:none;"><?=h($modalUserFilterEmpty)?></div>
        <div class="muted" style="font-size:12px; margin-top:4px;"><?=h($modalClearNote)?></div>
      </div>

      <div style="min-width:160px;">
        <label class="label"><?=h($modalStatus)?></label>
        <select class="input" id="dlgSt" style="width:100%;">
          <option value="open"><?=h($statusOpen)?></option>
          <option value="done"><?=h($statusDone)?></option>
        </select>
        <div id="dlgDoneReadonly" class="muted" style="font-size:12px; margin-top:4px; display:none;"><?=h($doneReadonly)?></div>
      </div>

      <div style="flex:1; min-width:240px;">
        <label class="label"><?=h($modalComment)?></label>
        <input class="input" id="dlgNote" type="text" placeholder="<?=h($modalCommentPlaceholder)?>" style="width:100%;">
        <div class="muted" style="font-size:12px; margin-top:4px;" id="dlgNotesAll">—</div>
      </div>

      <div style="display:flex; gap:8px; margin-top: 10px;">
        <button class="btn secondary" type="button" id="dlgRequestReopen" style="display:none;"><?=h($reopenRequest)?></button>
        <button class="btn secondary" type="button" data-close="1"><?=h($modalClose)?></button>
        <button class="btn" type="button" id="dlgSave"><?=h($modalSave)?></button>
      </div>
    </div>
  </div>
</div>

<style>
.inbox-class{ border:1px solid var(--border); border-radius:14px; padding:12px; background:#fff; margin-bottom:12px; }
.inbox-class h3{ margin:0; font-size:16px; }
.inbox-meta{ color:var(--muted); font-size:12px; margin-top:4px; }
.inbox-row{ display:flex; justify-content:space-between; gap:10px; padding:10px; border:1px solid var(--border); border-radius:12px; margin-top:10px; }
.inbox-row .l{ min-width:0; }
.inbox-row .t{ font-weight:800; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
.inbox-row .s{ color:var(--muted); font-size:12px; margin-top:3px; display:flex; gap:8px; flex-wrap:wrap; align-items:center; }
.badge-st{ display:inline-flex; align-items:center; padding:3px 8px; border-radius:999px; border:1px solid rgba(11,87,208,0.25); background: rgba(11,87,208,0.08); font-size:12px; color: rgba(11,87,208,0.95); }
.badge-st.done{ border-color: rgba(20,140,60,0.25); background: rgba(20,140,60,0.08); color: rgba(20,140,60,0.95); }
.badge-who{ display:inline-flex; align-items:center; padding:3px 8px; border-radius:999px; border:1px solid rgba(0,0,0,0.10); background: rgba(0,0,0,0.04); font-size:12px; color: rgba(0,0,0,0.75); }
.modal{ position:fixed; inset:0; z-index:9999; }
.modal-backdrop{ position:absolute; inset:0; background: rgba(0,0,0,0.35); }
.modal-card{ position:relative; margin:12px auto; background:#fff; border-radius:16px; padding:14px; box-shadow: 0 12px 40px rgba(0,0,0,0.22); border:1px solid rgba(0,0,0,0.08); max-height: calc(100vh - 24px); overflow:auto; }
.inbox-row .btn:disabled{ opacity:.45; cursor:not-allowed; filter:grayscale(1); }
</style>

<script>
(function(){
  const apiUrl = <?=json_encode(url('teacher/ajax/delegations_api.php'))?>;
  const csrf = <?=json_encode(csrf_token())?>;
  const baseOpen = <?=json_encode(url('teacher/entry.php'))?>;
  const baseSelfAssessment = <?=json_encode(url('teacher/students.php'))?>;
  const currentUserId = <?=json_encode((int)(current_user()['id'] ?? 0))?>;
  const emptyText = <?=json_encode($emptyText)?>;
  const statusOpen = <?=json_encode($statusOpen)?>;
  const statusDone = <?=json_encode($statusDone)?>;
  const badgeAssigned = <?=json_encode($badgeAssigned)?>;
  const badgeRemoved = <?=json_encode($badgeRemoved)?>;
  const statusLabel = <?=json_encode($statusLabel)?>;
  const delegatedLabel = <?=json_encode($delegatedLabel)?>;
  const clearShort = <?=json_encode($clearShort)?>;
  const mailFailed = <?=json_encode($mailFailed)?>;
  const doneActionDisabled = <?=json_encode($doneActionDisabled)?>;
  const viewCompleted = <?=json_encode($viewCompleted)?>;
  const reopenRequest = <?=json_encode($reopenRequest)?>;
  const reopenRequestAgain = <?=json_encode($reopenRequestAgain)?>;
  const reopenPending = <?=json_encode($reopenPending)?>;

  const errBox = document.getElementById('errBox');
  const errMsg = document.getElementById('errMsg');
  const listCard = document.getElementById('listCard');
  const listEl = document.getElementById('list');
  const q = document.getElementById('q');

  const dlg = document.getElementById('dlgEdit');
  const dlgMeta = document.getElementById('dlgMeta');
  const dlgUserFilter = document.getElementById('dlgUserFilter');
  const dlgUsers = document.getElementById('dlgUsers');
  const dlgUsersEmpty = document.getElementById('dlgUsersEmpty');
  const dlgSt = document.getElementById('dlgSt');
  const dlgNote = document.getElementById('dlgNote');
  const dlgSave = document.getElementById('dlgSave');
  const dlgNotesAll = document.getElementById('dlgNotesAll');
  const dlgDoneReadonly = document.getElementById('dlgDoneReadonly');
  const dlgRequestReopen = document.getElementById('dlgRequestReopen');

  function esc(s){ return String(s ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m])); }
  function showErr(msg){ errMsg.textContent = msg; errBox.style.display='block'; }
  function clearErr(){ errBox.style.display='none'; errMsg.textContent=''; }
  function mailWarning(result){
    const expected = Math.max(0, Number(result?.mail_notification?.expected || 0));
    const sent = Math.max(0, Number(result?.mail_notification?.sent || 0));
    if (expected <= sent) return '';
    return mailFailed
      .replace('{failed}', String(expected - sent))
      .replace('{expected}', String(expected));
  }

  async function api(action, payload){
    const res = await fetch(apiUrl, {
      method:'POST',
      headers:{'Content-Type':'application/json'},
      body: JSON.stringify({ action, csrf_token: csrf, ...payload })
    });
    const j = await res.json().catch(()=>null);
    if (!j || !j.ok) throw new Error((j && j.error) ? j.error : 'Fehler');
    return j;
  }

  let data = [];
  let users = [];
  let editCtx = null; // class_id, period_label, group_key, ...

  function filterDelegationUsers(){
    const needle = String(dlgUserFilter?.value || '').toLocaleLowerCase().trim();
    let visible = 0;
    dlgUsers.querySelectorAll('[data-delegation-user="1"]').forEach(row => {
      const matches = !needle || String(row.dataset.searchText || '').includes(needle);
      row.style.display = matches ? 'flex' : 'none';
      if (matches) visible++;
    });
    if (dlgUsersEmpty) dlgUsersEmpty.style.display = visible > 0 ? 'none' : 'block';
  }

  function buildUsersSelect(selectedUserIds, disabled){
    dlgUsers.innerHTML = '';
    const ids = Array.isArray(selectedUserIds) ? selectedUserIds.map(x => Number(x)).filter(x => x > 0) : [];
    const list = disabled ? users.filter(u => ids.includes(Number(u.id))) : users;
    list.forEach(u => {
      const wrap = document.createElement('label');
      wrap.style.display = 'flex';
      wrap.style.alignItems = 'center';
      wrap.style.gap = '8px';
      wrap.style.padding = '4px 2px';
      wrap.dataset.delegationUser = '1';
      wrap.dataset.searchText = `${u.name} ${u.role === 'admin' ? 'Admin' : ''}`.toLocaleLowerCase();

      const cb = document.createElement('input');
      cb.type = 'checkbox';
      cb.value = String(u.id);
      cb.checked = ids.includes(Number(u.id));
      cb.dataset.userCheckbox = '1';
      cb.disabled = !!disabled;

      const txt = document.createElement('span');
      txt.textContent = `${u.name}${u.role==='admin' ? ' (Admin)' : ''}`;

      wrap.appendChild(cb);
      wrap.appendChild(txt);
      dlgUsers.appendChild(wrap);
    });
    filterDelegationUsers();
  }

  function syncDisableIfClearing(){
    const ids = Array.from(dlgUsers.querySelectorAll('input[data-user-checkbox="1"]:checked'))
      .map(cb => Number(cb.value || 0))
      .filter(v => v > 0);
    const isDelegate = !!editCtx && !editCtx.can_assign;
    const delegateDone = isDelegate && String(editCtx.my_status || '') === 'done';
    const dis = !isDelegate && (ids.length === 0);
    dlgSt.disabled = dis || delegateDone;
    dlgNote.disabled = dis;
    if (dis) {
      dlgSt.value = 'open';
      dlgNote.value = '';
    }
  }

  function openModal(ctx){
    editCtx = ctx;
    if (dlgUserFilter) dlgUserFilter.value = '';
    const periodPart = ctx.period_label_display ? ` · ${ctx.period_label_display}` : '';
    dlgMeta.textContent = `${ctx.class_title}${periodPart} · ${ctx.group_title}`;
    buildUsersSelect(ctx.user_ids || [], !ctx.can_assign);
    const notes = (ctx.users || []).map(u => {
      const note = String(u.note || '').trim();
      if (!note) return '';
      const name = String(u.user_name || ('#' + (u.user_id || ''))).trim();
      return name ? `${name}: ${note}` : note;
    }).filter(Boolean);
    const statusValue = ctx.can_assign ? ctx.status : ctx.my_status;
    const noteValue = ctx.can_assign ? ctx.note : ctx.my_note;
    dlgSt.value = String(statusValue || 'open');
    dlgNote.value = String(noteValue || '');
    if (dlgNotesAll) {
      dlgNotesAll.textContent = notes.length ? notes.join(' · ') : '—';
    }
    const delegateDone = !ctx.can_assign && String(ctx.my_status || '') === 'done';
    if (dlgDoneReadonly) dlgDoneReadonly.style.display = delegateDone ? 'block' : 'none';
    if (dlgRequestReopen) {
      dlgRequestReopen.style.display = delegateDone ? '' : 'none';
      dlgRequestReopen.textContent = ctx.my_reopen_requested ? reopenRequestAgain : reopenRequest;
      dlgRequestReopen.disabled = false;
    }
    syncDisableIfClearing();
    dlg.style.display = 'block';
  }

  function closeModal(){
    dlg.style.display = 'none';
    editCtx = null;
  }

  function render(){
    const f = String(q.value||'').toLowerCase().trim();

    const filtered = !f ? data : data.filter(c => {
      if ((c.class_title||'').toLowerCase().includes(f)) return true;
      if ((c.school_year||'').toLowerCase().includes(f)) return true;
      return (c.groups||[]).some(g => {
        const a = (g.group_title||g.group_key||'').toLowerCase();
        const b = (g.users || []).map(u => u.user_name || '').join(' ').toLowerCase();
        return a.includes(f) || b.includes(f);
      });
    });

    if (!filtered.length) {
      listCard.style.display = 'block';
      listEl.innerHTML = '<div class="muted">'+esc(emptyText)+'</div>';
      return;
    }

    const html = filtered.map(c => {
      const canAssign = !!c.can_assign;
      const gHtml = (c.groups||[]).map(g => {
        const allDone = (g.users || []).length > 0 && (g.users || []).every(u => String(u.status || 'open') === 'done');
        const st = allDone ? 'done' : 'open';
        const note = String(g.note||'').trim();
        const who = (g.users || []).map(u => {
          const nm = u.user_name || ('#'+u.user_id);
          if (!nm) return '';
          return (u.status === 'done') ? `${nm} ✓` : nm;
        }).filter(Boolean).join(', ');
        const notes = (g.users || []).map(u => {
          const note = String(u.note || '').trim();
          if (!note) return '';
          const name = String(u.user_name || ('#' + (u.user_id || ''))).trim();
          return name ? `${name}: ${note}` : note;
        }).filter(Boolean);
        const badgeCls = st==='done' ? 'badge-st done' : 'badge-st';
        const badgeTxt = st==='done' ? statusDone : statusOpen;
        const openUrl = baseOpen + `?delegated=1&class_id=${encodeURIComponent(String(c.class_id))}&view=item&group_key=${encodeURIComponent(String(g.group_key))}`;
        const completedViewUrl = openUrl + `&read_only=1`;
        const selfAssessmentUrl = baseSelfAssessment + `?class_id=${encodeURIComponent(String(c.class_id))}`;
        const mine = (g.users || []).find(u => Number(u.user_id || 0) === currentUserId) || {};
        const mineDone = g.is_mine && String(mine.status || 'open') === 'done';
        const mineReopenRequested = mineDone && !!mine.reopen_requested;
        const flowLabel = g.is_mine ? 'eingehend' : 'ausgehend';
        const editBtn = canAssign
          ? `<a class="btn primary" type="button"
                data-edit="1"
                data-class-id="${esc(c.class_id)}"
                data-period-label="${esc(c.period_label||'')}"
                data-period-label-display="${esc(c.period_label_display||'')}"
                data-class-title="${esc(c.class_title||'')}"
                data-group-key="${esc(g.group_key||'')}"
                data-group-title="${esc(g.group_title||g.group_key||'')}"
                data-user-ids="${esc(JSON.stringify(g.user_ids || []))}"
                data-users="${esc(JSON.stringify(g.users || []))}"
                data-status="${esc(st)}"
                data-note="${esc(note)}"
                data-my-status="${esc(String(mine.status || 'open'))}"
                data-my-note="${esc(String(mine.note || ''))}"
                data-my-reopen-requested="${mine.reopen_requested ? '1' : '0'}"
                data-can-assign="1"
              ><?=h(t('teacher.delegations.edit', 'Bearbeiten…'))?></a>`
          : (g.is_mine ? `<a class="btn secondary" type="button"
                data-edit="1"
                data-class-id="${esc(c.class_id)}"
                data-period-label="${esc(c.period_label||'')}"
                data-period-label-display="${esc(c.period_label_display||'')}"
                data-class-title="${esc(c.class_title||'')}"
                data-group-key="${esc(g.group_key||'')}"
                data-group-title="${esc(g.group_title||g.group_key||'')}"
                data-user-ids="${esc(JSON.stringify(g.user_ids || []))}"
                data-users="${esc(JSON.stringify(g.users || []))}"
                data-my-status="${esc(String(mine.status || 'open'))}"
                data-my-note="${esc(String(mine.note || ''))}"
                data-my-reopen-requested="${mine.reopen_requested ? '1' : '0'}"
                data-can-assign="0"
              ><?=h(t('teacher.delegations.edit', 'Bearbeiten…'))?></a>` : '');

        return `
          <div class="inbox-row">
            <div class="l">
              <div class="t">${esc(g.group_title || g.group_key)}</div>
              <div class="s">
                <span class="${badgeCls}">${esc(badgeTxt)}</span>
                <span class="badge-who">${esc(flowLabel)}</span>
                <span class="badge-who">→ ${who ? esc(badgeAssigned.replace('{who}', who)) : '—'}</span>
                ${mineReopenRequested ? `<span class="badge-who">↻ ${esc(reopenPending)}</span>` : ''}
                ${notes.length ? ('<span class="badge-who">💬 ' + esc(notes.join(' · ')) + '</span>') : ''}
              </div>
            </div>
            <div class="row-actions" style="margin:0; display:flex; gap:8px; flex-wrap:wrap;">
              ${g.is_mine ? (mineDone
                ? `<a class="btn secondary" href="${completedViewUrl}">${esc(viewCompleted)}</a><button class="btn secondary" type="button" disabled title="${esc(doneActionDisabled)}"><?=h(t('teacher.delegations.open', 'Öffnen'))?></button>`
                : `<a class="btn secondary" href="${openUrl}"><?=h(t('teacher.delegations.open', 'Öffnen'))?></a>`) : ``}
              ${g.is_mine ? (mineDone
                ? `<button class="btn secondary" type="button" disabled title="${esc(doneActionDisabled)}"><?=h(t('teacher.delegations.self_assessment', 'Selbsteinschätzung'))?></button>`
                : `<a class="btn secondary" href="${selfAssessmentUrl}"><?=h(t('teacher.delegations.self_assessment', 'Selbsteinschätzung'))?></a>`) : ``}
              ${editBtn}
            </div>
          </div>
        `;
      }).join('');

      return `
        <div class="inbox-class">
          <h3>${esc(c.class_title)}</h3>
          <div class="inbox-meta">${esc(c.school_year || '')}${c.period_label_display ? ' · ' + esc(c.period_label_display) : ''}</div>
          ${gHtml}
        </div>
      `;
    }).join('');

    listCard.style.display = 'block';
    listEl.innerHTML = html;

    listEl.querySelectorAll('[data-edit="1"]').forEach(btn => {
      btn.addEventListener('click', () => {
        openModal({
          class_id: Number(btn.getAttribute('data-class-id')||'0'),
          period_label: String(btn.getAttribute('data-period-label')||'Standard'),
          period_label_display: String(btn.getAttribute('data-period-label-display')||''),
          class_title: String(btn.getAttribute('data-class-title')||''),
          group_key: String(btn.getAttribute('data-group-key')||''),
          group_title: String(btn.getAttribute('data-group-title')||''),
          user_ids: (() => { try { return JSON.parse(btn.getAttribute('data-user-ids')||'[]'); } catch (e){ return []; } })(),
          users: (() => { try { return JSON.parse(btn.getAttribute('data-users')||'[]'); } catch (e){ return []; } })(),
          status: String(btn.getAttribute('data-status')||'open'),
          note: String(btn.getAttribute('data-note')||''),
          my_status: String(btn.getAttribute('data-my-status')||'open'),
          my_note: String(btn.getAttribute('data-my-note')||''),
          my_reopen_requested: (btn.getAttribute('data-my-reopen-requested') === '1'),
          can_assign: (btn.getAttribute('data-can-assign') === '1'),
        });
      });
    });
  }

  q.addEventListener('input', render);

  if (dlg) {
    dlg.querySelectorAll('[data-close="1"]').forEach(el => el.addEventListener('click', closeModal));
  }
  if (dlgUsers) dlgUsers.addEventListener('change', syncDisableIfClearing);
  if (dlgUserFilter) dlgUserFilter.addEventListener('input', filterDelegationUsers);

  if (dlgRequestReopen) {
    dlgRequestReopen.addEventListener('click', async () => {
      if (!editCtx || editCtx.can_assign || String(editCtx.my_status || '') !== 'done') return;
      dlgRequestReopen.disabled = true;
      try {
        const requestResult = await api('request_reopen', {
          class_id: editCtx.class_id,
          period_label: editCtx.period_label,
          group_key: editCtx.group_key,
          note: String(dlgNote.value || '')
        });
        const j = await api('load', {});
        data = j.items || [];
        users = j.users || users;
        closeModal();
        render();
        const warning = mailWarning(requestResult);
        if (warning) showErr(warning);
      } catch (e) {
        showErr(e.message || String(e));
        dlgRequestReopen.disabled = false;
      }
    });
  }

  if (dlgSave) {
    dlgSave.addEventListener('click', async () => {
      if (!editCtx) return;
      try {
        if (!editCtx.can_assign) {
          var saveResult = await api('mark', {
            class_id: editCtx.class_id,
            period_label: editCtx.period_label,
            group_key: editCtx.group_key,
            status: String(dlgSt.value || 'open'),
            note: String(dlgNote.value || '')
          });
        } else {
          const userIds = Array.from(dlgUsers.querySelectorAll('input[data-user-checkbox="1"]:checked'))
            .map(cb => Number(cb.value || 0))
            .filter(v => v > 0);
          var saveResult = await api('save', {
            class_id: editCtx.class_id,
            period_label: editCtx.period_label,
            group_key: editCtx.group_key,
            user_ids: userIds,
            status: userIds.length > 0 ? String(dlgSt.value || 'open') : 'open',
            note: userIds.length > 0 ? String(dlgNote.value || '') : ''
          });
        }

        const j = await api('load', {});
        data = j.items || [];
        users = j.users || users;
        closeModal();
        render();
        const warning = mailWarning(saveResult);
        if (warning) showErr(warning);
      } catch (e) {
        showErr(e.message || String(e));
      }
    });
  }

  (async () => {
    try {
      clearErr();
      const j = await api('load', {});
      data = j.items || [];
      users = j.users || [];
      render();
    } catch (e) {
      showErr(e.message || String(e));
    }
  })();
})();
</script>

<?php
render_teacher_footer();
