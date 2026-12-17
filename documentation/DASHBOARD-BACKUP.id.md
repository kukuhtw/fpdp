# Backup database MySQL dari dashboard (Dokploy/Docker)

Dokumen ini khusus fitur **Backup DB** di dashboard. Untuk backup server VPS Ubuntu (database + `storage/` + `.env` lewat cron) lihat [BACKUP-RESTORE.id.md](BACKUP-RESTORE.id.md).

Dashboard owner punya halaman **Backup DB** (`/dashboard/backups`) untuk membuat, memverifikasi, mengunduh, dan menghapus backup database MySQL. Dokumen ini menjelaskan cara kerjanya, pengaturannya di Dokploy, dan cara **memulihkan** backup. Pemulihan sengaja tidak tersedia di dashboard, karena menimpa data yang sedang berjalan harus menjadi keputusan operator.

## Cara kerja

- Backup = `mysqldump` → gzip → enkripsi AES-256-GCM. File disimpan di `storage/backups/` (volume `fpdp_storage`), di luar folder web, dengan izin hanya-pemilik. Nama file dibuat server (`fpdp-YYYYMMDD-HHMMSS-xxxxxxxx.sql.gz.enc`).
- Hanya owner yang sudah login (termasuk 2FA bila aktif) yang bisa mengakses. Pembuatan, unduhan, verifikasi, dan penghapusan masuk ke audit log (`backup.*`). Pembuatan dan unduhan dibatasi lajunya.
- **Backup otomatis:** service `scheduler` menjalankan `scripts/backup-database.php` tiap 15 menit. Skrip itu hanya membuat backup bila sudah jatuh tempo (`BACKUP_INTERVAL_HOURS`, default 24 jam). Backup terjadwal yang gagal baru dicoba lagi setelah 1 jam.
- **Retensi:** backup lebih tua dari `BACKUP_RETENTION_DAYS` (default 14) dihapus otomatis, tetapi `BACKUP_KEEP_MIN` (default 3) backup selesai terbaru selalu dipertahankan.
- **Yang tidak ikut dibackup:** tabel `auth_tokens`, `visitor_tokens`, `rate_limits` (kredensial/data sementara; tidak berguna setelah pemulihan). Setelah restore, semua orang harus login lagi. Ubah lewat `BACKUP_EXCLUDE_TABLES`.

## Pengaturan (Dokploy → Environment)

| Variabel | Default | Fungsi |
|---|---|---|
| `BACKUP_AUTO` | `true` | Backup terjadwal otomatis |
| `BACKUP_INTERVAL_HOURS` | `24` | Jarak antar backup otomatis |
| `BACKUP_RETENTION_DAYS` | `14` | Lama backup disimpan |
| `BACKUP_KEEP_MIN` | `3` | Jumlah backup terbaru yang tidak pernah dihapus retensi |
| `BACKUP_ENCRYPTION_KEY` | kosong | Kunci enkripsi terpisah (min. 32 karakter). Bila kosong, dipakai `APP_KEY` |
| `BACKUP_EXCLUDE_TABLES` | `auth_tokens,visitor_tokens,rate_limits` | Tabel yang dilewati |
| `BACKUP_DB_TLS` | `false` | `true` bila koneksi `mysqldump` ke database memakai TLS |
| `BACKUP_DIRECTORY` | `storage/backups` | Lokasi file (harus di volume persisten) |

Deploy ulang aplikasi setelah mengubah kode. Migrasi `0067_create_database_backups.sql` berjalan otomatis (`RUN_MIGRATIONS=true`).

## Kunci enkripsi: wajib dijaga

Tanpa kunci, backup tidak bisa dibuka oleh siapa pun, termasuk Anda.

- Simpan salinan `APP_KEY` / `BACKUP_ENCRYPTION_KEY` di tempat terpisah dari backup (misalnya password manager). Menyimpan keduanya di tempat yang sama menghilangkan manfaat enkripsi.
- Mengganti `APP_KEY` (atau `BACKUP_ENCRYPTION_KEY`) membuat backup lama tidak terbaca dengan kunci baru. Simpan kunci lama selama backup lama masih diperlukan. Memakai `BACKUP_ENCRYPTION_KEY` terpisah memudahkan, karena `APP_KEY` mengenkripsi data lain juga.

## Data pribadi: hal yang perlu Anda atur sendiri

Backup berisi data pribadi (email, hash password, data pengunjung, pesanan, alamat pengiriman). Fitur ini mengenkripsi file, membatasi akses, dan mencatat audit, tetapi hal berikut ada di tangan operator:

1. **Salinan di luar server.** Backup di volume yang sama dengan database tidak melindungi dari kerusakan server atau volume. Unduh backup berkala ke penyimpanan lain dengan akses terkontrol, atau aktifkan backup volume dari Dokploy ke S3 untuk `fpdp_storage`.
2. **Hapus salinan yang tidak perlu.** File hasil unduhan dan file hasil dekripsi tidak otomatis terhapus. Hapus setelah dipakai.
3. **Uji pemulihan** secara berkala di lingkungan terpisah. Tombol *Verifikasi* membuktikan file utuh dan kuncinya cocok, tetapi bukan pengganti uji restore sungguhan.
4. **Kebijakan retensi.** Sesuaikan `BACKUP_RETENTION_DAYS` dengan kebijakan retensi data organisasi Anda. Backup menyimpan data yang mungkin sudah dihapus dari database aktif.

## Memulihkan backup

Lakukan dari terminal server (Dokploy → service `app` → Terminal) atau dari mesin Anda setelah mengunduh file.

1. **Hentikan penulisan.** Hentikan service `app`, `federation-worker`, dan `scheduler` agar tidak ada data baru selama restore.
2. **Dekripsi** (butuh `APP_KEY`/`BACKUP_ENCRYPTION_KEY` yang sama dengan saat backup dibuat):
   ```bash
   php scripts/decrypt-backup.php storage/backups/fpdp-20261217-020000-ab12cd34.sql.gz.enc /tmp/restore.sql.gz
   ```
   Skrip menolak menimpa file yang sudah ada dan menggagalkan dekripsi bila file diubah atau terpotong.
3. **Backup kondisi saat ini** lebih dulu (buat satu backup lagi) agar restore bisa dibatalkan.
4. **Restore:**
   ```bash
   gunzip -c /tmp/restore.sql.gz | mysql -h db -u fpdp -p fpdp
   ```
   Dump dibuat dengan `--single-transaction`; tabel yang ada akan ditimpa (`DROP TABLE IF EXISTS` ada di dalam dump).
5. **Hapus file sementara:** `shred -u /tmp/restore.sql.gz` (atau `rm`).
6. Jalankan kembali service. Owner perlu login ulang, karena token sesi tidak ikut dibackup.

## Pemecahan masalah

- **"mysqldump tidak ditemukan":** image harus dibangun dari `Dockerfile` repo ini (sudah memasang `default-mysql-client`).
- **Backup gagal dengan pesan dari mysqldump:** pesan itu tampil di kolom Status. Penyebab umum: kredensial `DB_*` salah, atau TLS (`BACKUP_DB_TLS`).
- **Status "Interrupted before completion":** proses backup terhenti (container restart). Cukup buat ulang.
- **Dashboard tidak bisa mengunduh backup buatan scheduler:** pastikan service `scheduler` memakai volume `fpdp_storage` yang sama dengan `app`. Skrip menyerahkan kepemilikan file ke `www-data` saat berjalan sebagai root.
