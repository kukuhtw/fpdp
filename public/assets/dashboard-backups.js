// Owner "Backup database" page: list, create, verify, download and delete
// MySQL backups. Everything from the API is rendered with textContent.
(() => {
  const tokenKey = 'fpdp_access_token';
  const loginForm = document.querySelector('#login-form');
  const authSummary = document.querySelector('#auth-summary');
  const content = document.querySelector('#backups-content');
  const kpiRow = document.querySelector('#kpi-row');
  const listHost = document.querySelector('#backup-list');
  const createButton = document.querySelector('#create-button');
  const createStatus = document.querySelector('#create-status');
  const settingsLine = document.querySelector('#settings-line');

  const token = () => sessionStorage.getItem(tokenKey);
  const api = async (path, options = {}) => {
    const headers = { ...(options.headers || {}) };
    if (token()) headers.Authorization = `Bearer ${token()}`;
    if (options.body) headers['Content-Type'] = 'application/json';
    const response = await fetch(path, { ...options, headers });
    if (options.raw && response.ok) return response;
    const payload = response.status === 204 ? null : await response.json().catch(() => null);
    if (!response.ok) throw new Error(payload?.error?.message || `Permintaan gagal (${response.status})`);
    return payload;
  };
  const el = (tag, className, text) => {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined && text !== null) node.textContent = text;
    return node;
  };
  const when = (iso) => (iso ? new Date(iso).toLocaleString('id-ID', { dateStyle: 'medium', timeStyle: 'short' }) : '-');
  const size = (bytes) => {
    if (bytes === null || bytes === undefined) return '-';
    const units = ['B', 'KB', 'MB', 'GB', 'TB'];
    let value = Number(bytes);
    let unit = 0;
    while (value >= 1024 && unit < units.length - 1) { value /= 1024; unit += 1; }
    return `${value.toLocaleString('id-ID', { maximumFractionDigits: unit === 0 ? 0 : 1 })} ${units[unit]}`;
  };
  const STATUS = { COMPLETED: ['Selesai', 'ok'], RUNNING: ['Berjalan', ''], FAILED: ['Gagal', 'bad'] };
  const SOURCE = { MANUAL: 'Manual', SCHEDULED: 'Terjadwal' };

  const kpi = (label, value, note) => {
    const tile = el('div', 'kpi-tile');
    tile.append(el('p', 'kpi-label', label), el('p', 'kpi-value', value));
    if (note) tile.append(el('p', 'kpi-delta', note));
    return tile;
  };

  const renderSummary = (data) => {
    const { summary, settings } = data;
    kpiRow.replaceChildren(
      kpi('Backup terakhir', summary.last_completed_at ? when(summary.last_completed_at) : 'Belum ada'),
      kpi('Backup tersimpan', String(summary.completed_count)),
      kpi('Total ukuran', size(summary.total_bytes)),
      kpi('Ruang disk kosong', summary.free_disk_bytes === null ? '-' : size(summary.free_disk_bytes)),
    );
    const parts = [
      settings.automatic ? `Backup otomatis tiap ${settings.interval_hours} jam` : 'Backup otomatis nonaktif',
      `disimpan ${settings.retention_days} hari (minimal ${settings.keep_at_least} terbaru dipertahankan)`,
      `enkripsi ${settings.encryption} dengan kunci dari ${settings.key_source}`,
    ];
    if (settings.excluded_tables.length) parts.push(`tidak termasuk tabel: ${settings.excluded_tables.join(', ')}`);
    settingsLine.textContent = `${parts.join(' · ')}.`;
    if (!settings.dumper_available) {
      createStatus.textContent = 'mysqldump tidak ditemukan di server ini; backup tidak dapat dibuat.';
      createStatus.className = 'status error';
      createButton.disabled = true;
    } else if (createButton.disabled && createStatus.className.includes('error')) {
      createButton.disabled = false;
      createStatus.textContent = '';
      createStatus.className = 'status muted';
    }
  };

  const download = async (backup, button) => {
    button.disabled = true;
    try {
      const response = await api(`/api/v1/me/backups/${encodeURIComponent(backup.id)}/download`, { raw: true });
      const blob = await response.blob();
      const url = URL.createObjectURL(blob);
      const link = document.createElement('a');
      link.href = url;
      link.download = backup.filename;
      document.body.append(link);
      link.click();
      link.remove();
      setTimeout(() => URL.revokeObjectURL(url), 10000);
    } catch (error) {
      window.alert(error.message);
    } finally {
      button.disabled = false;
    }
  };

  const verify = async (backup, button, resultCell) => {
    button.disabled = true;
    resultCell.textContent = 'Memeriksa…';
    try {
      const r = (await api(`/api/v1/me/backups/${encodeURIComponent(backup.id)}/verify`, { method: 'POST' })).data;
      resultCell.textContent = r.ok
        ? `Utuh · hash cocok · ${size(r.sql_bytes)} SQL`
        : `Bermasalah: ${r.error || (r.file_hash_matches ? 'isi tidak terbaca' : 'hash file tidak cocok')}`;
    } catch (error) {
      resultCell.textContent = error.message;
    } finally {
      button.disabled = false;
    }
  };

  const remove = async (backup, button) => {
    if (!window.confirm(`Hapus backup ${backup.filename}? Tindakan ini tidak bisa dibatalkan.`)) return;
    button.disabled = true;
    try {
      await api(`/api/v1/me/backups/${encodeURIComponent(backup.id)}`, { method: 'DELETE' });
      await load();
    } catch (error) {
      window.alert(error.message);
      button.disabled = false;
    }
  };

  const renderList = (backups) => {
    if (backups.length === 0) {
      listHost.replaceChildren(el('p', 'muted', 'Belum ada backup. Klik "Buat backup" untuk membuat yang pertama.'));
      return;
    }
    const table = el('table', 'bk-table');
    const head = el('tr');
    ['Waktu (mulai)', 'Sumber', 'Status', 'Ukuran', 'SHA-256', ''].forEach((label, index) => {
      head.append(el('th', index === 3 ? 'num' : '', label));
    });
    const thead = el('thead');
    thead.append(head);
    table.append(thead);
    const body = el('tbody');
    backups.forEach((backup) => {
      const row = el('tr');
      const [statusLabel, statusClass] = STATUS[backup.status] || [backup.status, ''];
      const statusCell = el('td');
      statusCell.append(el('span', `bk-badge ${statusClass}`.trim(), statusLabel));
      if (backup.error) statusCell.append(el('div', 'muted', backup.error));

      const timeCell = el('td');
      timeCell.append(el('div', '', when(backup.started_at)), el('code', 'muted', backup.filename));

      const hashCell = el('td');
      if (backup.sha256) hashCell.append(el('code', '', `${backup.sha256.slice(0, 16)}…`));
      hashCell.title = backup.sha256 || '';

      const actionCell = el('td');
      const actions = el('div', 'bk-actions');
      const resultLine = el('div', 'muted');
      if (backup.status === 'COMPLETED') {
        const dl = el('button', 'secondary', 'Unduh');
        dl.type = 'button';
        dl.addEventListener('click', () => download(backup, dl));
        const vf = el('button', 'secondary', 'Verifikasi');
        vf.type = 'button';
        vf.addEventListener('click', () => verify(backup, vf, resultLine));
        actions.append(dl, vf);
      }
      if (backup.status !== 'RUNNING') {
        const del = el('button', 'danger', 'Hapus');
        del.type = 'button';
        del.addEventListener('click', () => remove(backup, del));
        actions.append(del);
      }
      actionCell.append(actions, resultLine);

      row.append(timeCell, el('td', '', SOURCE[backup.source] || backup.source), statusCell, el('td', 'num', size(backup.size_bytes)), hashCell, actionCell);
      body.append(row);
    });
    table.append(body);
    listHost.replaceChildren(table);
  };

  const load = async () => {
    try {
      const result = await api('/api/v1/me/backups');
      renderSummary(result.data);
      renderList(result.data.backups);
    } catch (error) {
      listHost.replaceChildren(el('p', 'muted', error.message));
    }
  };

  const showOwnerNav = (visible) => {
    document.querySelectorAll('.owner-nav').forEach((node) => node.classList.toggle('hidden', !visible));
    document.querySelectorAll('.guest-nav').forEach((node) => node.classList.toggle('hidden', visible));
  };

  const verifySession = async () => {
    if (!token()) {
      authSummary.textContent = 'Masuk untuk mengelola backup database.';
      loginForm.classList.remove('hidden');
      content.classList.add('hidden');
      showOwnerNav(false);
      return;
    }
    try {
      const result = await api('/api/v1/me');
      authSummary.textContent = `Masuk sebagai ${result.data.user.email}.`;
      loginForm.classList.add('hidden');
      content.classList.remove('hidden');
      showOwnerNav(true);
      await load();
    } catch (_) {
      sessionStorage.removeItem(tokenKey);
      verifySession();
    }
  };

  createButton.addEventListener('click', async () => {
    createButton.disabled = true;
    createStatus.className = 'status muted';
    createStatus.textContent = 'Membuat backup… jangan tutup halaman ini.';
    try {
      const backup = (await api('/api/v1/me/backups', { method: 'POST' })).data;
      if (backup.status === 'COMPLETED') {
        createStatus.className = 'status success';
        createStatus.textContent = `Backup selesai (${size(backup.size_bytes)}).`;
      } else {
        createStatus.className = 'status error';
        createStatus.textContent = `Backup gagal: ${backup.error || 'sebab tidak diketahui'}`;
      }
    } catch (error) {
      createStatus.className = 'status error';
      createStatus.textContent = error.message;
    } finally {
      createButton.disabled = false;
      await load();
    }
  });

  loginForm.addEventListener('submit', async (event) => {
    event.preventDefault();
    try {
      const result = await api('/api/v1/auth/login', {
        method: 'POST',
        body: JSON.stringify({ email: loginForm.elements.email.value, password: loginForm.elements.password.value }),
      });
      sessionStorage.setItem(tokenKey, result.data.token.access_token);
      verifySession();
    } catch (error) {
      authSummary.textContent = error.message;
    }
  });

  verifySession();
})();
