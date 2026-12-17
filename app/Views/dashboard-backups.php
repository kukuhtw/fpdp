<!doctype html>
<html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?= htmlspecialchars($title, ENT_QUOTES, 'UTF-8') ?></title><?= \App\Core\View::themeStylesheetTag() ?>
<style>
  .bk-table{width:100%;border-collapse:collapse;font-size:.9rem;}
  .bk-table th,.bk-table td{padding:9px 10px;border-bottom:1px solid var(--line);text-align:left;vertical-align:top;}
  .bk-table td.num,.bk-table th.num{text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap;}
  .bk-table code{font-size:.8rem;overflow-wrap:anywhere;}
  .bk-scroll{overflow-x:auto;}
  .bk-badge{display:inline-block;padding:2px 9px;border-radius:999px;font-size:.78rem;font-weight:700;background:#e6e4dc;color:var(--ink);}
  .bk-badge.ok{background:#e3efe9;}
  .bk-badge.bad{background:#f3dedc;color:#7a2b26;}
  .bk-actions{display:flex;flex-wrap:wrap;gap:6px;}
  .bk-actions button{padding:6px 11px;font-size:.82rem;}
  .bk-note{border-left:4px solid var(--accent);padding:2px 0 2px 14px;}
  .bk-note.warn{border-left-color:#a13d37;}
  .bk-note ul{margin:6px 0 0;padding-left:20px;}
</style>
</head>
<body>
<?php \App\Core\View::partial('topnav'); ?>
<main class="shell dashboard-shell">
  <section class="panel">
    <p class="eyebrow">Owner dashboard</p><h1>Backup database</h1>
    <p id="auth-summary" class="muted">Masuk untuk mengelola backup database.</p>
    <form id="login-form" class="stack" method="post">
      <label>Email<input name="email" type="email" autocomplete="email" required></label>
      <label>Password<input name="password" type="password" autocomplete="current-password" required></label>
      <button>Masuk</button>
    </form>
  </section>

  <section id="backups-content" class="hidden stack">
    <section class="kpi-row" id="kpi-row" aria-label="Ringkasan backup"></section>

    <section class="panel">
      <h2>Buat backup sekarang</h2>
      <p class="muted">Dump database MySQL dikompres lalu dienkripsi (AES-256-GCM) dan disimpan di server, di luar folder web. Proses bisa memakan waktu beberapa detik sampai menit tergantung ukuran database.</p>
      <p><button type="button" id="create-button">Buat backup</button> <span id="create-status" class="status muted" role="status"></span></p>
      <p id="settings-line" class="muted"></p>
    </section>

    <section class="panel">
      <h2>Daftar backup</h2>
      <div class="bk-scroll" id="backup-list"><p class="muted">Memuat…</p></div>
      <p class="muted"><strong>Verifikasi</strong> membuka dan mendekripsi seluruh file untuk memastikan backup utuh dan kuncinya masih cocok. Lakukan secara berkala, karena backup yang tidak pernah diuji belum bisa dianggap backup.</p>
    </section>

    <section class="panel">
      <h2>Keamanan data pribadi</h2>
      <div class="bk-note warn">
        <p>Backup berisi <strong>data pribadi</strong> (email, hash password, data pengunjung, pesanan, alamat pengiriman). Perlakukan setiap salinan seperti database aslinya.</p>
        <ul>
          <li>File terenkripsi. Tanpa <code>APP_KEY</code> (atau <code>BACKUP_ENCRYPTION_KEY</code> bila diisi) file tidak bisa dibuka. <strong>Simpan kunci itu terpisah dari backup</strong>; jika hilang, backup tidak bisa dipulihkan.</li>
          <li>Token login, token pengunjung, dan penghitung rate limit tidak ikut dibackup.</li>
          <li>Setiap pembuatan, unduhan, verifikasi, dan penghapusan backup tercatat di audit log.</li>
          <li>Backup di server yang sama dengan database belum melindungi dari kegagalan server. Unduh salinannya secara berkala ke penyimpanan lain yang terkontrol aksesnya, dan hapus salinan yang tidak lagi diperlukan.</li>
          <li>Pemulihan tidak dilakukan dari dashboard. Lihat <code>documentation/DASHBOARD-BACKUP.id.md</code>.</li>
        </ul>
      </div>
    </section>
  </section>
</main>
<script src="<?= \App\Core\View::assetUrl('dashboard-backups.js') ?>" defer></script>
</body></html>
