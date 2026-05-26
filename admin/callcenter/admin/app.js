'use strict';

// ── Config ────────────────────────────────────────────────────────────────
const API = '/callcenter/api/v1';

// ── State ─────────────────────────────────────────────────────────────────
const state = {
  token: localStorage.getItem('agc_token'),
  user:  JSON.parse(localStorage.getItem('agc_user') || 'null'),
  page:  'dashboard',
};

// ── API helper ────────────────────────────────────────────────────────────
async function api(path, opts = {}) {
  const headers = { 'Content-Type': 'application/json' };
  if (state.token) headers['Authorization'] = `Bearer ${state.token}`;

  const res = await fetch(`${API}${path}`, {
    ...opts,
    headers: { ...headers, ...(opts.headers || {}) },
    body: opts.body ? JSON.stringify(opts.body) : undefined,
  });

  const data = await res.json().catch(() => ({}));

  if (res.status === 401) {
    logout();
    return null;
  }

  return data;
}

const get    = (path)         => api(path, { method: 'GET' });
const post   = (path, body)   => api(path, { method: 'POST',   body });
const put    = (path, body)   => api(path, { method: 'PUT',    body });
const del    = (path)         => api(path, { method: 'DELETE' });

// ── UI helpers ────────────────────────────────────────────────────────────
function $(id)   { return document.getElementById(id); }
function el(tag, attrs = {}, ...children) {
  const e = document.createElement(tag);
  Object.entries(attrs).forEach(([k, v]) => {
    if (k === 'class') e.className = v;
    else if (k === 'html') e.innerHTML = v;
    else if (k.startsWith('on')) e.addEventListener(k.slice(2).toLowerCase(), v);
    else e.setAttribute(k, v);
  });
  children.forEach(c => c !== null && c !== undefined && e.append(c));
  return e;
}

function toast(msg, type = 'success') {
  const t = $('toast');
  t.textContent = msg;
  t.className = `toast show ${type}`;
  setTimeout(() => t.className = 'toast', 2800);
}

function setLoading(btn, loading) {
  if (loading) {
    btn.disabled = true;
    btn._text = btn.textContent;
    btn.innerHTML = '<span class="spin"></span>';
  } else {
    btn.disabled = false;
    btn.textContent = btn._text;
  }
}

// ── Modal ─────────────────────────────────────────────────────────────────
function openModal(title, bodyHtml, footerHtml = '') {
  $('modal-title').textContent = title;
  $('modal-body').innerHTML = bodyHtml;
  $('modal-footer').innerHTML = footerHtml;
  $('modal-overlay').style.display = 'flex';
}
function closeModal() { $('modal-overlay').style.display = 'none'; }
$('modal-close').addEventListener('click', closeModal);
$('modal-overlay').addEventListener('click', e => { if (e.target === $('modal-overlay')) closeModal(); });

// ── Auth ──────────────────────────────────────────────────────────────────
$('login-form').addEventListener('submit', async e => {
  e.preventDefault();
  const btn = $('login-btn');
  setLoading(btn, true);
  $('login-error').style.display = 'none';

  const data = await post('/auth/login', {
    company_id: $('company-id').value.trim(),
    user_id:    $('user-id').value.trim(),
    password:   $('password').value,
  });

  setLoading(btn, false);

  if (!data?.success) {
    $('login-error').textContent = data?.message || 'Login failed';
    $('login-error').style.display = 'block';
    return;
  }

  state.token = data.data.token;
  state.user  = data.data.user;
  localStorage.setItem('agc_token', state.token);
  localStorage.setItem('agc_user', JSON.stringify(state.user));
  showApp();
});

function logout() {
  if (state.token) post('/auth/logout').catch(() => {});
  state.token = null;
  state.user  = null;
  localStorage.removeItem('agc_token');
  localStorage.removeItem('agc_user');
  $('app').style.display = 'none';
  $('login-screen').style.display = 'flex';
}

$('logout-btn').addEventListener('click', logout);

// ── Navigation ────────────────────────────────────────────────────────────
function showApp() {
  $('login-screen').style.display = 'none';
  $('app').style.display = 'grid';
  const u = state.user;
  $('user-chip').textContent = `${u.name} · ${u.designation}`;
  navigate('dashboard');
}

document.querySelectorAll('.nav-item').forEach(a => {
  a.addEventListener('click', e => {
    e.preventDefault();
    navigate(a.dataset.page);
  });
});

$('menu-toggle').addEventListener('click', () => {
  document.querySelector('.sidebar').classList.toggle('open');
});

function navigate(page) {
  state.page = page;
  document.querySelectorAll('.nav-item').forEach(a => a.classList.toggle('active', a.dataset.page === page));
  $('page-title').textContent = page.charAt(0).toUpperCase() + page.slice(1);
  $('topbar-right').innerHTML = '';

  const pages = { dashboard, leads, users, reports, settings };
  (pages[page] || (() => {}))();
}

// ── Pages ─────────────────────────────────────────────────────────────────

// ─── Dashboard ─────────────────────────────────────────────────────────────
async function dashboard() {
  const content = $('content');
  content.innerHTML = '<p style="color:var(--muted)">Loading dashboard…</p>';

  const res = await get('/reports/dashboard');
  if (!res?.success) { content.innerHTML = '<p class="no-data">Failed to load</p>'; return; }

  const { kpis, response_breakdown, daily_volume, active_callers } = res.data;

  const kpiCards = [
    { label: 'Total Leads',     value: fmt(kpis.total_leads),     cls: 'kpi-accent' },
    { label: 'Free Leads',      value: fmt(kpis.free_leads),      cls: 'kpi-success' },
    { label: 'Issued Leads',    value: fmt(kpis.issued_leads),    cls: 'kpi-warn' },
    { label: 'Active Callers',  value: fmt(kpis.total_callers),   cls: 'kpi-blue' },
    { label: "Today's Calls",   value: fmt(kpis.calls_today),     cls: 'kpi-success' },
    { label: 'Monthly Calls',   value: fmt(kpis.calls_this_month),cls: 'kpi-accent' },
  ].map(k => `<div class="kpi-card ${k.cls}"><div class="kpi-value">${k.value}</div><div class="kpi-label">${k.label}</div></div>`).join('');

  const maxVol = Math.max(1, ...daily_volume.map(r => r.calls));
  const barChart = daily_volume.map(r => `
    <div class="chart-bar-col" title="${r.date}: ${r.calls} calls">
      <div class="bar-fill" style="height:${Math.round(r.calls/maxVol*100)}px"></div>
      <div class="bar-label">${r.date.slice(5)}</div>
    </div>`).join('');

  const breakdownRows = response_breakdown.map(r =>
    `<tr><td>${r.response || 'NA'}</td><td>${fmt(r.count)}</td>
     <td><div style="background:var(--accent);height:6px;width:${Math.round(r.count/kpis.total_leads*100)}%;border-radius:3px;min-width:2px"></div></td></tr>`
  ).join('');

  const callerRows = active_callers.map(r =>
    `<tr><td>${r.name || r.user_id}</td><td>${r.calls_today}</td></tr>`
  ).join('');

  content.innerHTML = `
    <div class="kpi-grid">${kpiCards}</div>

    <div class="chart-grid">
      <div class="card">
        <div class="card-title">Call Volume (14 days)</div>
        <div class="chart-bar" style="height:140px">${barChart || '<p class="no-data" style="margin:auto">No data</p>'}</div>
      </div>
      <div class="card">
        <div class="card-title">Active Callers Today</div>
        <div class="table-wrap">
          <table><thead><tr><th>Name</th><th>Calls</th></tr></thead>
          <tbody>${callerRows || '<tr><td colspan="2" class="no-data">No calls today</td></tr>'}</tbody></table>
        </div>
      </div>
    </div>

    <div class="card">
      <div class="card-title">Lead Status Breakdown</div>
      <div class="table-wrap">
        <table><thead><tr><th>Status</th><th>Count</th><th>Share</th></tr></thead>
        <tbody>${breakdownRows}</tbody></table>
      </div>
    </div>`;
}

// ─── Leads ──────────────────────────────────────────────────────────────────
let leadsPage = 1;
let leadsFilters = {};

async function leads() {
  const canEdit = userLevel() >= 50;
  const canDelete = userLevel() >= 80;

  // Toolbar
  $('topbar-right').innerHTML = `
    ${canEdit ? '<button class="btn btn-primary btn-sm" id="add-lead-btn">+ Add Lead</button>' : ''}`;
  if (canEdit) $('add-lead-btn')?.addEventListener('click', () => openLeadForm());

  const content = $('content');
  content.innerHTML = `
    <div class="filter-bar">
      <input class="search-input" id="lead-search" placeholder="Search name, mobile…" value="${leadsFilters.q || ''}">
      <select id="lead-resp">
        <option value="">All Responses</option>
        <option value="NA">Not Called</option>
        <option value="Interested">Interested</option>
        <option value="Not Interested">Not Interested</option>
        <option value="Converted">Converted</option>
        <option value="Follow Up">Follow Up</option>
        <option value="DNC">DNC</option>
      </select>
      <button class="btn btn-ghost btn-sm" id="lead-filter-btn">Filter</button>
    </div>
    <div class="card">
      <div id="lead-table-wrap"><p style="color:var(--muted)">Loading…</p></div>
    </div>`;

  $('lead-filter-btn').addEventListener('click', () => {
    leadsFilters.q = $('lead-search').value;
    leadsFilters.response = $('lead-resp').value;
    leadsPage = 1;
    loadLeadsTable();
  });
  $('lead-search').addEventListener('keydown', e => {
    if (e.key === 'Enter') $('lead-filter-btn').click();
  });

  loadLeadsTable();
}

async function loadLeadsTable() {
  const params = new URLSearchParams({ page: leadsPage, per_page: 25, ...leadsFilters });
  const res = await get(`/leads?${params}`);
  const wrap = $('lead-table-wrap');
  if (!res?.success) { wrap.innerHTML = '<p class="no-data">Failed to load leads</p>'; return; }

  const { data: rows, meta } = res;

  const badge = r => {
    const map = { 'NA':'gray','Interested':'green','Converted':'green',
                  'Not Interested':'red','DNC':'red','Follow Up':'yellow' };
    const cls = map[r] || 'blue';
    return `<span class="badge badge-${cls}">${r || 'NA'}</span>`;
  };

  const trs = rows.map(r => `
    <tr>
      <td>${r.FullName}</td>
      <td>${r.Mobile}</td>
      <td>${r.City || '—'}</td>
      <td>${badge(r.LastResponse)}</td>
      <td>${r.IssuedUser || '—'}</td>
      <td>${r.RespCount}</td>
      <td>
        <button class="btn btn-ghost btn-sm" onclick="viewLead(${r.Table_id})">View</button>
      </td>
    </tr>`).join('');

  wrap.innerHTML = `
    <div class="table-wrap">
      <table>
        <thead><tr><th>Name</th><th>Mobile</th><th>City</th><th>Status</th><th>Assigned</th><th>Calls</th><th></th></tr></thead>
        <tbody>${trs || '<tr><td colspan="7" class="no-data">No leads found</td></tr>'}</tbody>
      </table>
    </div>
    <div class="pagination">
      <span>Showing ${rows.length} of ${fmt(meta.total)}</span>
      <div class="page-btns">
        <button class="btn btn-ghost btn-sm" ${leadsPage<=1?'disabled':''} onclick="leadsPage--;loadLeadsTable()">Prev</button>
        <span style="padding:0 8px;color:var(--muted)">${leadsPage}/${meta.last_page}</span>
        <button class="btn btn-ghost btn-sm" ${leadsPage>=meta.last_page?'disabled':''} onclick="leadsPage++;loadLeadsTable()">Next</button>
      </div>
    </div>`;
}

window.viewLead = async function(id) {
  const res = await get(`/leads/${id}`);
  if (!res?.success) { toast('Failed to load lead', 'error'); return; }
  const d = res.data;
  openModal(`Lead: ${d.FullName}`, `
    <div class="field"><label>Mobile</label><p>${d.Mobile}</p></div>
    <div class="field"><label>Alt Mobile</label><p>${d.AltMobile || '—'}</p></div>
    <div class="field"><label>Email</label><p>${d.Email || '—'}</p></div>
    <div class="field"><label>City / Locality</label><p>${[d.City, d.Locality].filter(Boolean).join(', ') || '—'}</p></div>
    <div class="field"><label>Profile / Experience</label><p>${d.Profile || '—'} ${d.Experience ? `(${d.Experience} yrs)` : ''}</p></div>
    <div class="field"><label>Last Response</label><p>${d.LastResponse || 'NA'}</p></div>
    <div class="field"><label>Last Remark</label><p>${d.LastRemark || '—'}</p></div>
    <div class="field"><label>Calls Made</label><p>${d.RespCount}</p></div>
    <div class="field"><label>Added</label><p>${d.AddStamp}</p></div>
  `, `<button class="btn btn-ghost" onclick="closeModal()">Close</button>
      <button class="btn btn-primary" onclick="viewLeadHistory(${id})">Call History</button>`);
};

window.viewLeadHistory = async function(id) {
  const res = await get(`/leads/${id}/history`);
  if (!res?.success) { toast('Failed to load history', 'error'); return; }
  const rows = res.data;
  const trs = rows.map(r => `
    <tr><td>${r.AddStamp}</td><td>${r.CallerName||r.Userid}</td>
    <td>${r.Response}</td><td>${r.Remark||'—'}</td></tr>`).join('');
  openModal('Call History', `
    <div class="table-wrap"><table>
      <thead><tr><th>Date</th><th>Caller</th><th>Response</th><th>Remark</th></tr></thead>
      <tbody>${trs || '<tr><td colspan="4" class="no-data">No history</td></tr>'}</tbody>
    </table></div>`);
};

function openLeadForm(lead = null) {
  openModal(lead ? 'Edit Lead' : 'Add Lead', `
    <form id="lead-form">
      <div class="field"><label>Full Name *</label><input name="full_name" value="${lead?.FullName||''}" required></div>
      <div class="field"><label>Mobile *</label><input name="mobile" value="${lead?.Mobile||''}" required></div>
      <div class="field"><label>Alt Mobile</label><input name="alt_mobile" value="${lead?.AltMobile||''}"></div>
      <div class="field"><label>Email</label><input type="email" name="email" value="${lead?.Email||''}"></div>
      <div class="field"><label>City</label><input name="city" value="${lead?.City||''}"></div>
      <div class="field"><label>Profile</label><input name="profile" value="${lead?.Profile||''}"></div>
      <div class="field"><label>Departments</label><input name="departments" value="${lead?.Departments||''}"></div>
    </form>`,
    `<button class="btn btn-ghost" onclick="closeModal()">Cancel</button>
     <button class="btn btn-primary" id="save-lead-btn">Save</button>`);

  $('save-lead-btn').addEventListener('click', async () => {
    const btn = $('save-lead-btn');
    const form = $('lead-form');
    const fd = Object.fromEntries(new FormData(form));
    setLoading(btn, true);
    const res = lead
      ? await put(`/leads/${lead.Table_id}`, fd)
      : await post('/leads', fd);
    setLoading(btn, false);
    if (res?.success) {
      toast(lead ? 'Lead updated' : 'Lead created');
      closeModal(); loadLeadsTable();
    } else {
      toast(res?.message || 'Error saving lead', 'error');
    }
  });
}

// ─── Users ──────────────────────────────────────────────────────────────────
let usersPage = 1;

async function users() {
  const canManage = userLevel() >= 80;
  $('topbar-right').innerHTML =
    canManage ? '<button class="btn btn-primary btn-sm" id="add-user-btn">+ Add User</button>' : '';
  if (canManage) $('add-user-btn')?.addEventListener('click', () => openUserForm());

  const content = $('content');
  content.innerHTML = `
    <div class="filter-bar">
      <input class="search-input" id="user-search" placeholder="Search name or ID…">
      <select id="user-status">
        <option value="">All Statuses</option>
        <option value="1">Active</option>
        <option value="0">Inactive</option>
      </select>
      <button class="btn btn-ghost btn-sm" id="user-filter-btn">Filter</button>
    </div>
    <div class="card"><div id="user-table-wrap"><p style="color:var(--muted)">Loading…</p></div></div>`;

  $('user-filter-btn').addEventListener('click', () => { usersPage = 1; loadUsersTable(); });
  loadUsersTable();
}

async function loadUsersTable() {
  const q = $('user-search')?.value || '';
  const status = $('user-status')?.value || '';
  const params = new URLSearchParams({ page: usersPage, per_page: 25, q, status });
  const res = await get(`/users?${params}`);
  const wrap = $('user-table-wrap');
  if (!res?.success) { wrap.innerHTML = '<p class="no-data">Failed to load users</p>'; return; }

  const { data: rows, meta } = res;
  const canManage = userLevel() >= 80;

  const trs = rows.map(r => `
    <tr>
      <td>${r.UserID}</td>
      <td>${r.FullName}</td>
      <td>${r.Designation || '—'}</td>
      <td>${r.Mobile || '—'}</td>
      <td><span class="badge badge-${r.UserStatus==1?'green':'red'}">${r.UserStatus==1?'Active':'Inactive'}</span></td>
      <td>${r.LastLogin || '—'}</td>
      <td>
        ${canManage ? `<button class="btn btn-ghost btn-sm" onclick="openUserForm(${JSON.stringify(r).replace(/"/g,'&quot;')})">Edit</button>` : ''}
      </td>
    </tr>`).join('');

  wrap.innerHTML = `
    <div class="table-wrap">
      <table>
        <thead><tr><th>ID</th><th>Name</th><th>Designation</th><th>Mobile</th><th>Status</th><th>Last Login</th><th></th></tr></thead>
        <tbody>${trs || '<tr><td colspan="7" class="no-data">No users found</td></tr>'}</tbody>
      </table>
    </div>
    <div class="pagination">
      <span>Showing ${rows.length} of ${fmt(meta.total)}</span>
      <div class="page-btns">
        <button class="btn btn-ghost btn-sm" ${usersPage<=1?'disabled':''} onclick="usersPage--;loadUsersTable()">Prev</button>
        <span style="padding:0 8px;color:var(--muted)">${usersPage}/${meta.last_page}</span>
        <button class="btn btn-ghost btn-sm" ${usersPage>=meta.last_page?'disabled':''} onclick="usersPage++;loadUsersTable()">Next</button>
      </div>
    </div>`;
}

window.openUserForm = function(user = null) {
  openModal(user ? 'Edit User' : 'Add User', `
    <form id="user-form">
      ${!user ? `<div class="field"><label>User ID *</label><input name="user_id" required></div>` : ''}
      <div class="field"><label>Full Name *</label><input name="name" value="${user?.FullName||''}" required></div>
      ${!user ? `<div class="field"><label>Password *</label><input type="password" name="password" required></div>` : ''}
      <div class="field"><label>Designation *</label>
        <select name="designation">
          <option ${user?.Designation==='Caller'?'selected':''}>Caller</option>
          <option ${user?.Designation==='Manager'?'selected':''}>Manager</option>
          <option ${user?.Designation==='Admin'?'selected':''}>Admin</option>
        </select>
      </div>
      <div class="field"><label>Mobile</label><input name="mobile" value="${user?.Mobile||''}"></div>
      <div class="field"><label>Email</label><input type="email" name="email" value="${user?.Email||''}"></div>
      <div class="field"><label>Departments</label><input name="departments" value="${user?.Departments||''}"></div>
      ${user ? `<div class="field"><label>Status</label>
        <select name="status"><option value="1" ${user.UserStatus==1?'selected':''}>Active</option>
        <option value="0" ${user.UserStatus==0?'selected':''}>Inactive</option></select></div>` : ''}
    </form>`,
    `<button class="btn btn-ghost" onclick="closeModal()">Cancel</button>
     <button class="btn btn-primary" id="save-user-btn">Save</button>`);

  $('save-user-btn').addEventListener('click', async () => {
    const btn = $('save-user-btn');
    const fd = Object.fromEntries(new FormData($('user-form')));
    setLoading(btn, true);
    const res = user
      ? await put(`/users/${user.UserID}`, fd)
      : await post('/users', fd);
    setLoading(btn, false);
    if (res?.success) { toast(user ? 'User updated' : 'User created'); closeModal(); loadUsersTable(); }
    else toast(res?.message || 'Error saving user', 'error');
  });
};

// ─── Reports ────────────────────────────────────────────────────────────────
async function reports() {
  const content = $('content');
  content.innerHTML = `
    <div class="filter-bar">
      <label style="color:var(--muted);font-size:12px">From</label>
      <input type="date" id="rpt-from" value="${firstOfMonth()}" style="padding:8px;background:var(--surface2);border:1px solid var(--border);border-radius:6px;color:var(--text)">
      <label style="color:var(--muted);font-size:12px">To</label>
      <input type="date" id="rpt-to" value="${today()}" style="padding:8px;background:var(--surface2);border:1px solid var(--border);border-radius:6px;color:var(--text)">
      <button class="btn btn-primary btn-sm" id="rpt-run">Run</button>
    </div>
    <div id="rpt-body"><p style="color:var(--muted)">Select a date range and click Run.</p></div>`;

  $('rpt-run').addEventListener('click', loadCallerReport);
  loadCallerReport();
}

async function loadCallerReport() {
  const from = $('rpt-from').value;
  const to   = $('rpt-to').value;
  const body = $('rpt-body');
  body.innerHTML = '<p style="color:var(--muted)">Loading…</p>';

  const [callerRes, leadRes] = await Promise.all([
    get(`/reports/callers?from=${from}&to=${to}`),
    get(`/reports/leads?from=${from}&to=${to}`),
  ]);

  const callerRows = (callerRes?.data?.rows || []).map(r => `
    <tr>
      <td>${r.name || r.user_id}</td>
      <td>${r.designation}</td>
      <td>${fmt(r.total_calls)}</td>
      <td>${fmt(r.unique_leads)}</td>
      <td>${fmtDur(r.avg_duration)}</td>
      <td>${fmt(r.conversions)}</td>
    </tr>`).join('');

  const funnelRows = (leadRes?.data?.funnel || []).map(r => `
    <tr><td>${r.stage || 'NA'}</td><td>${fmt(r.count)}</td></tr>`).join('');

  body.innerHTML = `
    <div class="section-head"><h2>Caller Performance</h2></div>
    <div class="card" style="margin-bottom:16px">
      <div class="table-wrap">
        <table>
          <thead><tr><th>Name</th><th>Designation</th><th>Total Calls</th><th>Unique Leads</th><th>Avg Duration</th><th>Conversions</th></tr></thead>
          <tbody>${callerRows || '<tr><td colspan="6" class="no-data">No data for this period</td></tr>'}</tbody>
        </table>
      </div>
    </div>
    <div class="section-head"><h2>Lead Pipeline</h2></div>
    <div class="card">
      <div class="table-wrap">
        <table>
          <thead><tr><th>Stage</th><th>Count</th></tr></thead>
          <tbody>${funnelRows || '<tr><td colspan="2" class="no-data">No data</td></tr>'}</tbody>
        </table>
      </div>
    </div>`;
}

// ─── Settings ───────────────────────────────────────────────────────────────
function settings() {
  const u = state.user;
  $('content').innerHTML = `
    <div style="max-width:440px">
      <div class="card" style="margin-bottom:16px">
        <div class="card-title">Profile</div>
        <p><strong>${u.name}</strong></p>
        <p style="color:var(--muted)">${u.designation} · ${u.company}</p>
        <p style="color:var(--muted)">${u.email || '—'}</p>
      </div>
      <div class="card">
        <div class="card-title">Change Password</div>
        <form id="pw-form">
          <div class="field"><label>Current Password</label><input type="password" name="current_password" required></div>
          <div class="field"><label>New Password</label><input type="password" name="new_password" required></div>
          <button type="submit" class="btn btn-primary" id="pw-btn">Update Password</button>
        </form>
      </div>
    </div>`;

  $('pw-form').addEventListener('submit', async e => {
    e.preventDefault();
    const btn = $('pw-btn');
    const fd = Object.fromEntries(new FormData($('pw-form')));
    setLoading(btn, true);
    const res = await post('/auth/change-password', fd);
    setLoading(btn, false);
    if (res?.success) { toast('Password updated'); $('pw-form').reset(); }
    else toast(res?.message || 'Error', 'error');
  });
}

// ── Utility ───────────────────────────────────────────────────────────────
function fmt(n)    { return Number(n || 0).toLocaleString(); }
function today()   { return new Date().toISOString().slice(0, 10); }
function firstOfMonth() { const d = new Date(); d.setDate(1); return d.toISOString().slice(0, 10); }
function fmtDur(s) {
  if (!s) return '—';
  const m = Math.floor(s / 60), sec = Math.round(s % 60);
  return m > 0 ? `${m}m ${sec}s` : `${sec}s`;
}
function userLevel() {
  const desig = (state.user?.designation || '').toLowerCase();
  if (desig.includes('superadmin')) return 100;
  if (desig.includes('admin'))      return 80;
  if (desig.includes('manager'))    return 50;
  return 10;
}

// ── Boot ──────────────────────────────────────────────────────────────────
if (state.token && state.user) showApp();
