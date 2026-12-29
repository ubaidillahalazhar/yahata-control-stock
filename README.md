# Yahata Tools Control Stock Dashboard

**Production Department Control Stock Tool — PT. Yahata Fastener Indonesia**

Digitalisasi sheet `control stock` pada `yahata tools (1).xlsx` menjadi aplikasi web:
dashboard stok, transaksi IN/OUT, form kerusakan via QR Code, pelacakan **Life Time** tooling
(per station, aktif setelah penggantian), import **Production Report** dari sistem produksi,
sinkronisasi master Excel, Stock Opname bulanan, akun Admin/PIC dengan persetujuan, notifikasi
admin, dan audit log seluruh mutasi stok. Tampilan responsif (PC & HP), bisa dibuka lewat SSO Superapps
dan ditampilkan di dalam **YOS (Yahata Operations System)** sebagai modul TOOLING.

**Versi online (sementara):** https://yahata-control-stock.onrender.com (hanya dari jaringan kantor).

| Layer    | Teknologi |
|----------|-----------|
| Backend  | Laravel 13 (otomatis Laravel 12 bila PHP 8.2), Inertia.js v2, `maatwebsite/excel` 3.1 |
| Frontend | React 19, Tailwind CSS 4, Lucide Icons, `qrcode.react` |
| Database | PostgreSQL (default) — kompatibel MySQL 8; test memakai SQLite in-memory |

---

## 1. Persyaratan

- PHP **8.3+** (8.2 masih bisa → Composer memilih Laravel 12) dengan ekstensi:
  `pdo_pgsql` (atau `pdo_mysql`), `gd`, `zip`, `xml`, `mbstring`, `fileinfo`
  *(XAMPP/Laragon: aktifkan `extension=gd` dan `extension=zip` di `php.ini`)*
- Composer 2
- Node.js **20.19+** atau **22.12+** (syarat Vite 7)
- PostgreSQL 14+ (atau MySQL 8)

## 2. Instalasi

```bash
composer install
cp .env.example .env          # Windows: copy .env.example .env
php artisan key:generate

# Buat database "yahata_tools" lalu sesuaikan DB_* di .env
php artisan migrate --seed       # tabel + 2 akun admin (Mas Sigit & Pak Apri, lihat AdminUserSeeder)
                                 # master tooling diisi lewat web: Sinkronisasi Excel → Import Master

npm install
npm run build                 # atau `npm run dev` saat development

php artisan serve --host=0.0.0.0 --port=8000
```

Buka `http://localhost:8000` lalu login sebagai admin. Mode development (server + Vite sekaligus): `composer dev`.

> Password akun admin bawaan ada di `database/seeders/AdminUserSeeder.php`. Ganti segera setelah login pertama
> (ikon kunci di sidebar → Ganti password).

### Akses dari jaringan pabrik (QR Code)

1. Isi `APP_URL` di `.env` dengan IP server di jaringan pabrik, mis. `APP_URL=http://192.168.1.10:8000`.
2. Jalankan server dengan `--host=0.0.0.0` dan izinkan port 8000 di firewall.
3. Buka menu **Label QR Code** → cetak → tempel di mesin/rak.
   - QR per item → `/damage-reports/create?tool_id=12` (item langsung terpilih)
   - QR per mesin & rak → `/damage-reports/create?machine=BF-01%20CBP-136&rack=D6` (daftar item difilter)

Rencana pemakaian: PC station (monitor + scanner USB 2D) di ruang tooling; operator login dengan akunnya sendiri
dan membuat laporan saat mengambil tool baru. Akses lewat HP (kamera + HTTPS) menyusul.

Import master juga bisa dari terminal:
`php artisan tooling:import "path/yahata tools (1).xlsx" [--sync-stock --pic="Nama"]`

---

## 3. Akun & hak akses

| Peran | Login | Akses |
|-------|-------|-------|
| **Admin** | Email + password | Semua menu: dashboard, transaksi, sinkronisasi Excel, audit log, label QR, pengaturan akun, notifikasi |
| **PIC Mesin** | Username + PIN | Portal PIC (`/pic/dashboard`): Form Kerusakan, riwayat laporan sendiri, Pemakaian Life Time, cek stok & QR |

- PIC mendaftar sendiri di `/register` (username + PIN); akun berstatus **pending** sampai disetujui admin.
  Status akun: `pending` / `active` / `rejected` / `disabled` (`app/Enums/UserStatus.php`).
- Admin di **Pengaturan Akun** (`/accounts`): tambah, edit, setujui/tolak, nonaktifkan, reset PIN/password, hapus.
- PIC dapat mengganti PIN sendiri; username hanya bisa diubah admin.
- Kolom `users.nik` (opsional, unik) disiapkan untuk SSO Superapps YFI — wajib untuk admin, kosong untuk PIC.
- Middleware: `auth` + `account.usable` (akun aktif) untuk semua halaman, `admin` untuk menu khusus admin.

---

## 4. Modul

Pengelompokan menu sidebar admin (`resources/js/Layouts/AppLayout.jsx`):

| Grup | Menu |
|------|------|
| Monitoring | Dashboard Stok, Tabel Control Stock, Life Time Tool, Audit Log Stok |
| Stok Masuk | Transaksi IN, Riwayat Transaksi IN |
| Kerusakan | Form Kerusakan (QR), Riwayat Kerusakan |
| Data & Label | Sinkronisasi Excel, Excel Belum Lengkap (badge jumlah baris), Label QR Code |
| Pengaturan | Pengaturan Akun (badge akun menunggu persetujuan) |

| Modul | Halaman | Keterangan |
|-------|---------|------------|
| Live Stock Dashboard | `/` | KPI (Total, ORDER, SECURE, Excel Belum Lengkap), pencarian + filter, status stok & status Life berdampingan, indikator "X dari Y tool dilacak" |
| Detail item | `/tools/{id}` | Breakdown 5 bulan (forecast vs actual), rantai rumus A–E, station & siklus life, aktivasi manual, histori transaksi & kerusakan, QR |
| Transaksi IN (Penerimaan Barang) | `/transactions/in`, `/transactions/{id}` | Tanggal terima, Supplier/Vendor, No. PO/Surat Jalan, qty, catatan + preview stok sesudah; slip siap cetak. `/transactions/create` diarahkan ke sini |
| Riwayat Transaksi IN | `/transactions/in/history` | Filter otomatis, rekap penerimaan, **export Excel** (`/transactions/in/history/export`) |
| Form Kerusakan (QR) | `/damage-reports/create` | Operator, shift, qty, shot count, alasan, tindakan, pilih station (tool multi-station). `REPLACE_NEW` memotong stok + menutup siklus life |
| Riwayat Kerusakan & slip | `/damage-reports`, `/damage-reports/{id}` | Filter, ringkasan per alasan, isi count tertunda, tinjau selisih negatif (admin), slip siap cetak, **export Excel** sesuai filter (`/damage-reports/export`) |
| Pemakaian Life Time (Day) | `/tool-usages` | Menu **Life Time Tool**. Input manual, batal/koreksi (PIC: milik sendiri ≤ 24 jam), riwayat per batch import, filter Day start–end |
| Sinkronisasi Excel | `/sync` | (1) Import master + template, export control stock · (2) Import Production Report · (3) Stock Opname bulanan |
| Excel Belum Lengkap | `/import-issues` | Baris master yang ditahan karena kolom wajib kosong |
| Label QR | `/qr-labels` | Label per item / per mesin+rak, siap cetak |
| Audit Log | `/audit-log` | Filter otomatis (tanggal, jenis, PIC, item), ringkasan per jenis, export Excel |
| Pengaturan Akun | `/accounts` | Kelola akun Admin & PIC, persetujuan registrasi |
| Notifikasi admin | lonceng di header | Registrasi PIC baru, laporan kerusakan, count tertunda > 24 jam, selisih perlu ditinjau. Polling ±10 dtk (tab aktif) / 60 dtk (tab di belakang) |
| REST API | `/api/v1/tools`, `/api/v1/tools/summary`, `/api/v1/tools/{id}` | Read-only, memakai `ToolingResource` yang sama. **Wajib kunci** `X-Superapps-Key` |
| Superapps — pintu | `/sso#tiket=...` | SSO dari Superapps YFI, akun dicocokkan lewat `users.nik` (lihat `docs/SUPERAPPS.md`). Nonaktif selama `SSO_SECRET` kosong |
| SSO ditolak | `/sso/ditolak` | NIK belum terdaftar/tidak aktif: sesi lama di browser diputus, hanya tampil peringatan + tautan registrasi (tidak pernah menampilkan dashboard akun lain) |
| Mode tertanam (YOS) | `/sso?embed=1` | Tampil di iframe YOS tanpa sidebar, logo, akun & tombol Keluar sendiri. Klik fitur lain → Control Stock penuh terbuka di tab utama. Hanya origin di `EMBED_ALLOWED_ORIGINS` yang boleh menanam (CSP `frame-ancestors`) |
| Superapps — jendela | `/api/v1/superapps/dashboard` | Angka ringkasan dashboard untuk Superapps (kunci API + filter IP + throttle). Nonaktif (503) selama `SUPERAPPS_API_KEY` kosong |

---

## 5. Life Time tooling

Service utama: `ToolLifeService`, `ShotCountService`, `ToolStationService`, `UsageImportService`, `ProductionUsageService`, `ProductionCycle`.

**Aktivasi.** Life sebuah tool/station baru dilacak setelah **diaktifkan**: lewat laporan kerusakan `REPLACE_NEW`
(life mulai 0 pada jam penggantian) atau tombol *Aktifkan manual* oleh admin. Sebelum aktif statusnya
"Belum dilacak": tidak ada %, tidak ada ORDER life, pemakaian tidak dicatat (input manual ditolak, baris import dilewati).

**Warna & status (tetap, tidak bisa diatur):** hijau < 50%, kuning 50–79%, merah ≥ 80% = **Status Life ORDER**.
Ambang ada di `ToolLifeService` dan `resources/js/lib/life.js` — keduanya harus sama.

**Jenis log pemakaian** (`tool_usage_logs`, tidak pernah dihapus — hanya dibatalkan):

| Tipe | Arti |
|------|------|
| `USAGE` | Pemakaian (manual / Production Report); mengurangi sisa life |
| `RESET` | Ganti tool — siklus baru per station; **tidak** mengubah stok |
| `ADJUST` | Selisih positif shot count laporan vs sistem; masuk actual bulanan, tidak masuk life berjalan |

**Shot count.** Laporan `REPLACE_NEW` menyimpan snapshot life sistem dan selisih terhadap counter mesin.
Selisih positif → `ADJUST`; selisih negatif → ditandai "perlu ditinjau" (data tidak diubah). Count boleh menyusul;
bila tertunda > 24 jam muncul peringatan + notifikasi admin. Konfirmasi diminta bila selisih > 10%.

**Multi-station.** Station diambil dari kolom **Step** master (mis. `4# 5# 6#`; tanpa `N#` = 1 station "Utama").
Life, aktivasi, dan siklus dihitung per station; status tool = station terburuk; stok tetap satu angka.
Admin bisa tambah/ubah/hapus station di detail tool (hapus ditolak bila sudah punya histori).

**Import Production Report** (Sinkronisasi → kartu 2): upload export `.xls` sistem produksi apa adanya.
- Yang dibaca: Machine, Date, Time, Q'ty (Pcs), Operator, Part No. Baris tanpa Machine / Q'ty dilewati; J/O No. dan Comment tidak dipakai.
- **Per cycle:** Q'ty naik terus dalam satu cycle; setiap kali turun, cycle baru dimulai. Yang dihitung hanya angka akhir tiap cycle.
- **Pengecualian per jam:** GR-01, GR-02, SL-01, SL-02 — setiap Q'ty dihitung.
- Cycle yang lewat tengah malam dibagi per hari. Dua angka di jam yang sama diurutkan dari kecil ke besar.
- Berlaku untuk semua tool master dengan mesin + Part No. sama. Nama mesin yang berbeda dipetakan di `UsageImportService::MACHINE_ALIASES`.
- Angka per jam disimpan sekali per mesin + part (`machine_readings`) dan dihapus otomatis setelah 3 bulan. Dipakai untuk menghitung ulang saat laporan ganti tool terlambat (isian *Waktu penggantian* di form kerusakan) atau life baru diaktifkan.
- Upload ulang tidak dobel: per mesin, angka pada rentang jam file diganti isi file. Koreksi admin tidak ditimpa, hanya ditandai "perlu dicek".
- Mesin/part di master berubah: riwayat lama tetap; data baru mengikuti master terbaru.
- Tiap upload jadi batch "Batch N Production Report" yang bisa dibatalkan utuh.
- Forecast Excel (kolom M–Q) = **rencana**; pemakaian = **actual**. Actual hanya ditampilkan berdampingan dan tidak memengaruhi Min Stock / Status Stok.

---

## 6. Rumus Excel → `app/Services/ToolingCalculatorService.php`

Seluruh rumus dihitung terpusat di service ini dan diekspos lewat `app/Http/Resources/ToolingResource.php`.

| # | Kolom | Excel | Implementasi |
|---|-------|-------|--------------|
| 1 | R `forecast_avg` | `ROUND(AVERAGEIF(M3:Q3,">0"),0)` | rata-rata bulan ke-1..5 yang > 0, dibulatkan 0 desimal; semua 0 → 0 |
| 2 | S..W `monthly_need` | `ROUND(M3/$L3,2)` | `excelRound(qty / life_time, 2)` |
| 3 | X..AB `monthly_balance` | `ROUND(K3-S3,2)`, lalu `ROUND(X3-T3,2)` … | kumulatif: `excelRound(sisa bulan lalu - need, 2)` |
| 4 | AC `tooling_need_a` | `ROUND(R3/L3,2)` | `excelRound(avg / life_time, 2)` |
| 5 | AD `safety_stock_lead_time_b` | `ROUNDUP((AC3/20)*AN3,0)` | `excelRoundUp((A / 20) * lead_time)` |
| 6 | AE `safety_stock_fluct_c` | `AC3*20%` | `A * 0.2` |
| 7 | AF `safety_stock_add_d` | `IF(L3<=400000,"1","0")` | `life_time <= 400000 ? 1 : 0` |
| 8 | AG `min_stock_e` | `ROUNDUP(AC3+AF3,0)` | `excelRoundUp(A + D)` |
| 9 | AH `max_total_stand_by` | `ROUNDUP(AD3+AE3+AF3,0)` | `excelRoundUp(B + C + D)` |
| 10 | AI `status_info` | `IF(K3>=AG3,"SECURE","ORDER")` | `stock >= E` |
| 11 | AJ..AM | `AG*L`, `AH*L`, `IF(AJ>=R,…)` | `est_prod_qty_*`, `koreksi_*` |

`excelRound` / `excelRoundUp` meniru Excel: half-away-from-zero dan presisi 15 digit signifikan,
sehingga noise floating point (mis. `1.0000000000000002`) tidak membuat ROUNDUP melompat.

**Terverifikasi:** `tests/Unit/ToolingCalculatorServiceTest.php` membandingkan hasil service dengan
nilai cache Excel asli untuk 37 baris × 14 kolom kalkulasi (`tests/Fixtures/control_stock_expected.json`). Hasilnya 0 selisih.

### Keputusan & catatan data

- **Import master ketat**: kolom wajib C–Q (mesin, step, tools name, **Yes Name**, part name, tools name YES, rak, part no,
  stok, life time, forecast). Baris tidak lengkap tidak masuk tabel utama, tetapi ditahan di **Excel Belum Lengkap**.
  Item lama dengan baris baru yang tidak lengkap tetap memakai data lama ("Update Excel ditahan"). Kosong ≠ 0.
- **Forecast** kosong atau 0 di kelima bulan → baris ditahan (Min Stock & status tidak bisa dihitung), kedua format.
- **Baris tanpa Tools Name dan Tools Name YES** diabaikan; jumlahnya ditulis di peringatan hasil import.
- **Tools Name YES dobel** → semua baris dengan nama itu ditahan, disertai nomor baris pasangannya.
- **Format baru (Des 2026, "CONTROL STOCK TOOLING")**: kolom dicari dari nama header. Yes Name tidak ada, Rack Location
  boleh kosong ("Rak belum diisi"), Step dari kode `N#` di Tools Name; bila berbeda dari Tools Name YES baris ditahan.
  Supplier & Price ikut tersimpan; Beginning Book dan IN/OUT per tanggal masuk `tool_monthly_records` (rekap per bulan,
  **tidak mengubah stok**). PR/PO belum diimpor. File ber-password ditolak. Sel error Excel (`#REF!`, `#N/A`) di kolom wajib / forecast ditahan (kedua format).
- **AF**: header Excel menulis `< 500.000`, tetapi rumus aktual `<= 400000`. Yang dipakai rumus aktual.
- **Forecast teks** (`'0'` di kolom M/Q) di-cast ke angka. **Step / nama** di-trim (data mentah berisi trailing space).
- **Semua forecast 0** → Excel `#DIV/0!`, sistem `0`. **Life Time 0** ditolak saat import.
- **Tanggal bulan forecast** di baris 2 tertulis Nov-2026, Des-2026, **Jan-2026**… Sistem menaikkan tahunnya agar kronologis (Jan-2027 dst.) dan memberi peringatan saat import.
- **Re-import master tidak menimpa stok** item yang sudah ada (stok dikelola transaksi/opname). Centang opsi *Samakan Current Stock* bila memang ingin; selisihnya tercatat sebagai `OPNAME_ADJUST`. Item baru: stok kolom K menjadi stok awal dan tercatat di audit log.
- **Opname** menyetel stok = fisik; selisih dihitung terhadap stok sistem saat upload. Jika ada mutasi setelah template diunduh, item tersebut diberi tanda di preview.
- **REPLACE_NEW ditolak bila stok sistem kurang** (stok tidak pernah negatif). Operator diminta menghubungi admin.

---

## 7. Integritas stok (anti race condition)

Semua perubahan `current_stock` melewati `app/Services/StockMutationService.php`:

```
DB::transaction(attempts: 3)
  └─ SELECT … FOR UPDATE (lockForUpdate)  ← baris tool dikunci
     ├─ validasi stok tidak negatif
     ├─ UPDATE tools_inventory.current_stock
     └─ INSERT stock_transactions (qty_change, stock_before, stock_after, reference_no, pic_name, notes)
```

Dipakai oleh IN/OUT, `DAMAGE_REPLACEMENT` (`DamageReportService`), `OPNAME_ADJUST` (`StockOpnameService`,
lock berurutan per ID untuk menghindari deadlock), dan sinkronisasi stok saat import master.

---

## 8. Struktur project

```
app/
├── Enums/                 TransactionType, DamageReason, DamageAction, UsageType, UsageSource,
│                          UserStatus, ImportIssueStatus
├── Exceptions/            InsufficientStockException
├── Exports/               ControlStockExport, MasterToolingTemplateExport, StockOpnameTemplateExport (+Sheets/), AuditLogExport
├── Http/
│   ├── Controllers/       Auth, Account, Dashboard, Tool, ToolStation, ToolUsage, UsageImport, StockTransaction,
│   │                      DamageReport, ExcelSync, StockOpname, ImportIssue, AuditLog, QrLabel, Notification, Sso,
│   │                      Api/ToolingApi, Api/SuperappsDashboard
│   ├── Middleware/        HandleInertiaRequests, EnsureAccountIsUsable, EnsureUserIsAdmin,
│   │                      RestrictToOfficeNetwork, UseClientIpHeader, AllowEmbedding, AuthenticateSuperapps
│   ├── Requests/          Form Request + pesan validasi Bahasa Indonesia
│   └── Resources/         ToolingResource, StockTransactionResource, DamageReportResource, ToolUsageLogResource
├── Imports/               ControlStockSheetImport, ToolingMasterImport, ProductionReportImport, StockOpnameImport (+Sheet)
├── Models/                User, ToolsInventory, ToolStation, ToolUsageLog, UsageImportBatch, StockTransaction,
│                          DamageReport, ToolImportIssue
├── Notifications/         AdminAlert, PicRegistered, DamageReportSubmitted, DamageReportNeedsReview, DamageCountOverdue
└── Services/              ToolingCalculatorService, StockMutationService, DamageReportService, ShotCountService,
                           ToolLifeService, ToolStationService, UsageImportService, UsageAnomalyService,
                           ToolingMasterSyncService, StockOpnameService, DashboardSummaryService
database/migrations/       tools_inventory, damage_reports, stock_transactions, users (role/status/PIN),
                           tool_usage_logs, tool_import_issues, notifications, usage_import_batches, tool_stations
database/seeders/          DatabaseSeeder (hanya memanggil AdminUserSeeder), AdminUserSeeder
resources/js/
├── Components/            ui, StatusBadge, KpiCard, LifeBar, StationPanel, UsageForm, UsageLogTable, UsageImportReview,
│                          DamageShotCount, ShotCountCompare, AdminNotifications, PinInput, ToolCombobox, ...
├── Layouts/               AppLayout (sidebar admin), PicLayout (portal PIC), MobileLayout (form QR)
├── Pages/                 Auth/{Login,Register,ChangePin,Sso,SsoRejected}, Accounts, Dashboard, Tools/Show,
│                          Transactions/{InCreate,InHistory,Show},
│                          DamageReports/{Create,Index,Show}, ToolUsages, Sync, ImportIssues, AuditLog, QrLabels,
│                          Pic/{Dashboard,Tool}
└── lib/                   format, urls, storage, life, shotCount, usageAnomaly, adminFeed, embed
tests/                     Unit (rumus vs Excel), Feature (stok, akun, notifikasi, import, life, shot count, multi-station)
```

## 9. Testing

```bash
php vendor/bin/phpunit  # memakai SQLite in-memory (lihat phpunit.xml); test feature otomatis login sebagai admin
```

## 10. Deploy, jaringan kantor & Superapps

Panduan langkah demi langkah: **[`docs/DEPLOY.md`](docs/DEPLOY.md)**.
Spesifikasi untuk tim Superapps: **[`docs/SUPERAPPS.md`](docs/SUPERAPPS.md)**.

Hosting **sementara** (sampai PT membeli domain): Render (Docker, gratis) + Neon (PostgreSQL, gratis),
backup harian lewat GitHub Actions (`.github/workflows/db-backup.yml`, simpan 90 hari).

| File | Fungsi |
|------|--------|
| `Dockerfile`, `docker/start.sh` | Image server: build React → PHP 8.3 + Apache; saat start: cache config, `migrate`, Apache |
| `render.yaml` | Blueprint Render (variabel non-rahasia; rahasia diisi di dashboard) |
| `config/office.php`, `RestrictToOfficeNetwork` | Hanya IP jaringan kantor yang boleh membuka halaman web |
| `config/services.php` | `SSO_SECRET`, `SUPERAPPS_API_KEY`, `SUPERAPPS_ALLOWED_IPS`, `EMBED_ALLOWED_ORIGINS` |
| `UseClientIpHeader` | Membaca IP asli pengunjung dari `CF-Connecting-IP` (Render ada di belakang Cloudflare) |
| `AllowEmbedding` | Header CSP `frame-ancestors`: hanya `'self'` + `EMBED_ALLOWED_ORIGINS` yang boleh menampilkan sistem ini di iframe |

Variabel `.env` baru:

```dotenv
# Jaringan kantor (default mati agar development tidak terkunci)
OFFICE_IP_RESTRICTION=false        # server: true. Darurat (semua terkunci): false
OFFICE_ALLOWED_IPS=103.75.54.228,180.252.136.79   # IP publik kantor; koma untuk >1; CIDR didukung
TRUSTED_PROXIES=                   # di belakang proxy (Render): *
OFFICE_CLIENT_IP_HEADER=           # Render (lewat Cloudflare): CF-Connecting-IP

# Superapps
SSO_SECRET=                        # min. 32 karakter; dev ≠ produksi; jangan di git
SUPERAPPS_API_KEY=                 # min. 32 karakter; beda dari SSO_SECRET
SUPERAPPS_ALLOWED_IPS=             # IP server Superapps (kosong = belum dibatasi)

# Mode tertanam di YOS (iframe)
EMBED_ALLOWED_ORIGINS=             # alamat YOS/Superapps yang boleh menanam halaman ini; koma untuk >1
SESSION_SAME_SITE=                 # "none" selama YOS & sistem ini beda domain; hapus setelah satu domain PT

# Hosting: sesi & cache di database (disk Render gratis tidak permanen)
SESSION_DRIVER=database
CACHE_STORE=database
```

Perintah baru:

```bash
php artisan admin:create --name="Nama" --email=admin@yahata.co.id --nik=90011   # admin aman (password tersembunyi)
php artisan sso:tiket 90011                                                     # uji SSO tanpa Superapps
```

> `AdminUserSeeder` berisi password contoh — **hanya untuk laptop development**, jangan dijalankan ke server online.

### Setelah merge ke `main`: pastikan Render ikut ter-update

`render.yaml` memakai `autoDeploy: true`, tetapi pernah terjadi kode sudah di `main` namun Render masih
menjalankan versi lama. Setelah setiap merge:

1. Buka dashboard Render → service `yahata-control-stock` → tab **Events**, tunggu deploy commit terbaru selesai (*Live*).
2. Jika tidak ada deploy baru: **Manual Deploy → Deploy latest commit**.
3. Cek langsung di versi online, sebaiknya lewat halaman/route yang hanya ada di kode baru
   (contoh: `curl -I https://yahata-control-stock.onrender.com/sso/ditolak` → harus `200`, bukan `404`).
4. Migration berjalan otomatis saat container start (`docker/start.sh`); cek log Render bila ada error migrasi.

## 11. Alur kerja tim (Git & GitHub)

1. **Selalu ambil versi terbaru sebelum mulai kerja:** `git checkout main && git pull`.
2. **Satu fitur = satu branch**, nama dengan awalan pembuat: `ubai/<nama-fitur>`, `ilhan/<nama-fitur>`.
   Jangan commit langsung ke `main`.
3. Sebelum push: `php vendor/bin/phpunit` dan `npm run build` harus lolos.
4. Buka **Pull Request** ke `main`, minta satu anggota lain mengecek, lalu merge.
   Bila ada konflik, merge `main` ke branch fitur dan selesaikan di sana.
5. Setelah merge: hapus branch fitur di GitHub & lokal, lalu cek deploy Render (lihat atas).
6. Pesan commit dalam Bahasa Indonesia, singkat, menjelaskan *apa* yang berubah. Commit hanya atas nama pembuatnya sendiri.
7. **Jangan pernah force-push ke `main`** kecuali disepakati bersama (riwayat semua anggota ikut berubah).
   Setelah force-push, semua anggota wajib `git fetch && git reset --hard origin/main` di `main`
   agar commit lama tidak ter-push kembali.
8. **Jangan commit rahasia**: `.env`, `SSO_SECRET`, `SUPERAPPS_API_KEY`, password database Neon. Rahasia hanya diisi
   di dashboard Render dan dikirim lewat pesan pribadi. Bila bocor: ganti nilainya (lihat `docs/DEPLOY.md`).
9. Migration baru boleh, **migration lama jangan diubah** (sudah dijalankan di database online).
   Kolom baru dibuat `nullable` atau dengan nilai default agar data lama tetap valid.
10. Setiap ada menu/route/variabel `.env` baru, **perbarui README ini** di PR yang sama.

## 12. Rencana berikutnya

**Segera**
- Pastikan `EMBED_ALLOWED_ORIGINS` (alamat YOS) dan `SESSION_SAME_SITE=none` sudah terisi di Render agar mode tertanam berjalan di YOS online.
- Isi `SUPERAPPS_ALLOWED_IPS` setelah tim Superapps memberi IP servernya.
- Uji di HP para PIC: Form Kerusakan, Riwayat Kerusakan, Pemakaian Life Time (tampilan responsif).
- Ganti password akun admin bawaan di server online bila belum.

**Berikutnya**
- Fase 3: UX PC station ruang tooling (scanner USB, layar setelah kirim laporan, auto-logout saat idle).
- Fase 4: input count dari HP (kamera + HTTPS).
- Fase 5: aplikasi Superapps YFI (proyek terpisah) — sisi tooling (SSO `/sso`, `/sso/ditolak`, mode tertanam, API ringkasan) sudah siap, tinggal mengisi kunci.
- Ditunda: aturan life untuk Regrind/Repair, ORDER berdasarkan lead time, peringatan mesin yang belum diimport, tampilan per mesin.
- Enkripsi file backup database dengan kata sandi.
- IP statis dari ISP kantor + domain/subdomain PT untuk produksi (lihat `docs/DEPLOY.md` Tahap 9).
