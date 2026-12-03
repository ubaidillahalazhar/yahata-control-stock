# Panduan Deploy — Hosting Sementara (Render + Neon)

Tujuan: PIC bisa mencoba aplikasi dari WiFi kantor, sementara pengembangan tetap berjalan di laptop.
Hosting ini **sementara**; setelah PT membeli domain, cukup ganti `APP_URL` + DNS (lihat Tahap 9).

Kerjakan **berurutan**. Setiap tahap punya bagian *Cek berhasil*; jangan lanjut sebelum lolos.

---

## Gambaran besar

```
 Laptop (development)                GitHub (kode)                    Render (server web)
 ───────────────────   git push ──►  branch main  ── auto deploy ──►  Docker: PHP + Apache
 php artisan serve                     │                                │  filter IP kantor
                                       │ GitHub Actions (01:00 WIB)     │
                                       ▼                                ▼
                               backup harian .dump  ◄── pg_dump ──  Neon (PostgreSQL)

 PIC di WiFi kantor ──► https://<app>.onrender.com   (IP publik kantor = diizinkan)
 HP data seluler    ──► halaman "Hanya bisa dibuka dari jaringan kantor"
 Superapps          ──► /sso#tiket=...  (pintu)   +   /api/v1/superapps/dashboard (jendela)
```

| Komponen | Peran | Kenapa ini |
|---|---|---|
| **GitHub** | Menyimpan kode, sumber deploy, menjalankan backup | Sudah dipakai |
| **Render** (gratis) | Menjalankan aplikasi | Deploy otomatis dari GitHub, HTTPS gratis |
| **Neon** (gratis) | Database PostgreSQL | Tidak kedaluwarsa (Postgres gratis Render dihapus setelah 30+14 hari) |
| **Docker** | "Resep" server: PHP 8.3, ekstensi, Apache | Server selalu sama persis di mana pun dijalankan |

Batasan paket gratis yang perlu diketahui PIC/mentor:

- Render tidur setelah 15 menit tanpa pengunjung → pembukaan pertama bisa lambat (puluhan detik).
- Neon tidur setelah 5 menit tanpa query → bangun otomatis saat dibutuhkan.
- Neon gratis: 1 GB, tanpa backup otomatis yang bisa diandalkan → kita backup sendiri (Tahap 7).

---

## Tahap 1 — Siapkan repo GitHub

**1.1 Jadikan repo PRIVAT (wajib sebelum ada data asli).**
Saat ini repo publik, sehingga siapa pun bisa melihat kodenya, termasuk `database/database.sqlite`,
`tests/Fixtures/yahata_tools.xlsx`, dan password contoh di `AdminUserSeeder.php`.
Backup harian juga sengaja **menolak berjalan** selama repo publik.

GitHub → repo → **Settings** → **General** → paling bawah *Danger Zone* → **Change visibility** → **Private**.
Ilhan tetap bisa mengakses bila ia terdaftar sebagai *collaborator* (Settings → Collaborators).

**1.2 Gabungkan branch deploy ke `main`.**
Render men-deploy dari `main`. Push branch `ubai/deploy-superapps`, buat Pull Request, review, merge.

- `git push` **tidak** membuat Pull Request. Buka PR manual: GitHub → tab **Pull requests** → **New pull request**
  → *base:* `main`, *compare:* `ubai/deploy-superapps` → **Create pull request**.
- `Everything up-to-date` saat push = commit itu sudah ada di GitHub; tidak ada yang baru untuk dikirim.
- Jika `main` sudah maju (PR orang lain di-merge), gabungkan dulu `main` ke branch Anda
  (`git merge main`) dan selesaikan bentrok di laptop, baru push lagi — supaya PR bisa di-merge bersih.

**Cek berhasil:** buka repo dari jendela *incognito* → harus muncul 404.

> **Belajar:** repo privat ≠ aman sepenuhnya. Rahasia (password, kunci) tetap **tidak boleh** masuk git,
> karena itulah `.env` ada di `.gitignore`. Semua rahasia produksi diisi di dashboard Render.

---

## Tahap 2 — Database Neon

1. Daftar di <https://neon.com> (bisa pakai akun GitHub).
2. **Create project**: nama `yahata-control-stock`, region **AWS Asia Pacific (Singapore)**
   (terdekat dengan Indonesia dan dengan Render Singapore), versi Postgres terbaru.
3. Buka **Connect** → pilih database `neondb` → **matikan "Connection pooling"** → salin connection string.
   Bentuknya:

   ```
   postgresql://neondb_owner:xxxxx@ep-nama-acak-123456.ap-southeast-1.aws.neon.tech/neondb?sslmode=require
   ```

   Tidak boleh ada kata `-pooler` di nama host. Simpan di tempat aman (password manager), jangan di chat grup.

**Cek berhasil:** dari laptop (PowerShell), di folder proyek:

```powershell
$env:DB_URL = "postgresql://...neon.tech/neondb?sslmode=require"
php artisan db:show
Remove-Item Env:DB_URL
```

Harus muncul info `PostgreSQL` + host `...neon.tech`.

> **Belajar:** `DB_URL` menggantikan `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, dan `DB_PASSWORD`
> sekaligus. `sslmode=require` = koneksi terenkripsi, wajib untuk database di internet.
> `$env:DB_URL` hanya berlaku di jendela PowerShell itu, dan `Remove-Item` menghapusnya lagi
> agar laptop kembali memakai database lokal.

---

## Tahap 3 — Siapkan isi database (tabel + admin pertama)

Masih dari laptop, ke database Neon:

```powershell
$env:DB_URL = "postgresql://...neon.tech/neondb?sslmode=require"
php artisan migrate --force
php artisan admin:create --name="Nama Admin" --email=admin@yahata.co.id --nik=NIK_ASLI
Remove-Item Env:DB_URL
```

- `migrate` membuat semua tabel (Render juga menjalankannya otomatis setiap deploy; aman diulang).
- `admin:create` meminta password secara tersembunyi. `--nik` = NIK asli di Superapps (boleh dikosongkan dulu).
- **Jangan** jalankan `php artisan db:seed` atau `migrate --seed` ke Neon: seeder membuat akun admin
  dengan password yang tertulis di repo.
- Data master tooling diisi nanti lewat web: menu **Sinkronisasi Excel → Import Master**.

**Cek berhasil:** dashboard Neon → **Tables** → ada tabel `users`, `tools_inventory`, `cache`, `sessions`, dll.

---

## Tahap 4 — Buat kunci-kunci rahasia

Jalankan di laptop, simpan hasilnya di password manager:

```powershell
php artisan key:generate --show                 # → APP_KEY  (base64:....)  ← WAJIB sekarang
php -r "echo bin2hex(random_bytes(32));"        # → SSO_SECRET (64 karakter)       ← nanti (Tahap 8)
php -r "echo bin2hex(random_bytes(32));"        # → SUPERAPPS_API_KEY (harus beda) ← nanti (Tahap 8)
```

> **Deploy pertama cukup `APP_KEY`.** Aplikasi Superapps belum dibuat (nanti proyek terpisah).
> Selama `SSO_SECRET` dan `SUPERAPPS_API_KEY` kosong, halaman `/sso` menolak semua tiket dan
> API `/api/v1/...` menjawab `503` — aman, dan aplikasi tooling tetap berjalan normal.

| Kunci | Fungsi | Jika bocor |
|---|---|---|
| `APP_KEY` | Enkripsi cookie & sesi login | Ganti → semua orang ter-logout |
| `SSO_SECRET` | Memeriksa tiket Superapps | Orang bisa masuk sebagai NIK mana pun → ganti di kedua sisi |
| `SUPERAPPS_API_KEY` | Kunci "jendela" dashboard | Orang bisa membaca angka ringkasan → ganti di kedua sisi |

`SSO_SECRET` harus sama dengan yang disimpan tim Superapps. Sepakati siapa yang membuat, lalu
kirim lewat pesan pribadi dan hapus pesannya. Kunci dev (laptop) dan kunci server harus berbeda.

---

## Tahap 5 — Deploy ke Render

1. Daftar di <https://render.com> dengan akun GitHub, beri akses ke repo `yahata-control-stock`.
2. **New → Blueprint** → pilih repo → Render membaca [`render.yaml`](../render.yaml).
3. Render meminta nilai variabel bertanda `sync: false`:

   | Variabel | Isi |
   |---|---|
   | `APP_KEY` | dari Tahap 4 |
   | `APP_URL` | `https://yahata-control-stock.onrender.com` (sesuai nama service; cek setelah dibuat) |
   | `DB_URL` | connection string Neon dari Tahap 2 |
   | `SSO_SECRET` | **kosongkan** (diisi di Tahap 8) |
   | `SUPERAPPS_API_KEY` | **kosongkan** (diisi di Tahap 8) |
   | `SUPERAPPS_ALLOWED_IPS` | **kosongkan** (diisi di Tahap 8) |

4. **Apply** → tunggu build (5–10 menit pertama kali). Ikuti tab **Logs**.

**Cek berhasil:**

- Log diakhiri `Yahata Control Stock siap di port ...`.
- `https://<app>.onrender.com/up` → halaman hijau "Application up" (dari mana saja; tidak terkena filter IP).

> **Belajar — apa yang terjadi saat build?** Lihat [`Dockerfile`](../Dockerfile):
> tahap 1 memakai Node untuk `npm run build` (React → `public/build`); tahap 2 memakai PHP 8.3 + Apache,
> memasang ekstensi (`pdo_pgsql`, `gd`, `zip`, ...), lalu `composer install`.
> Saat server menyala, [`docker/start.sh`](../docker/start.sh) menyesuaikan port, membuat cache config,
> menjalankan `migrate`, lalu menyalakan Apache.
>
> Setiap `git push` ke `main` = deploy otomatis. Itu sebabnya development tetap di branch lain
> dan hanya kode yang sudah siap yang di-merge ke `main`.

---

## Tahap 6 — Uji filter jaringan kantor

| Uji | Cara | Hasil yang benar |
|---|---|---|
| A. Dari WiFi kantor | Buka `https://<app>.onrender.com` | Halaman login |
| B. Dari HP data seluler | Matikan WiFi, buka alamat yang sama | Halaman tolakan + IP HP Anda |
| C. Pemalsuan IP | Dari luar kantor: `curl -H "X-Forwarded-For: 103.75.54.228" https://<app>.onrender.com/login` | Tetap ditolak (403) |
| D. Health check | `https://<app>.onrender.com/up` dari mana saja | "Application up" |

Jika uji A **ditolak**: baca IP yang tampil di halaman tolakan. Itulah IP publik kantor yang sebenarnya.
Render → service → **Environment** → ubah `OFFICE_ALLOWED_IPS` → **Save** (Render restart otomatis).

> **Belajar — kenapa uji C penting?** Render berada di depan aplikasi sebagai *proxy*, jadi aplikasi
> menerima IP asli dari header `X-Forwarded-For` (`TRUSTED_PROXIES=*`). Penyerang bisa mengisi header itu
> sendiri, tetapi proxy Render selalu menambahkan IP asli di **ujung kanan**, dan Laravel membaca
> dari kanan. Uji C membuktikan pemalsuan itu tidak berhasil.

### Pengaturan jaringan kantor

| Variabel | Fungsi |
|---|---|
| `OFFICE_IP_RESTRICTION` | `true` = filter aktif. **Sakelar darurat:** `false` bila semua terkunci |
| `OFFICE_ALLOWED_IPS` | IP publik kantor; lebih dari satu → pisahkan koma; rentang → CIDR (`203.0.113.0/29`) |
| `TRUSTED_PROXIES` | `*` di Render. Kosongkan bila aplikasi diakses langsung tanpa proxy |

**Jika IP kantor berganti** (ISP, router restart): semua orang melihat halaman tolakan.
1. Seseorang di kantor membuka web → membaca IP baru di halaman tolakan → kirim ke admin.
2. Admin mengganti `OFFICE_ALLOWED_IPS` di Render → Save → tunggu ±1 menit.
3. Bila sering terjadi: minta **IP statis** ke ISP (wajib saat produksi).

Catatan: filter IP berarti "dari jaringan internet kantor", bukan "WiFi tertentu". WiFi tamu yang
memakai jalur internet yang sama juga lolos filter, jadi **login tetap pengaman utama**.

---

## Tahap 7 — Backup & restore

### 7.1 Backup otomatis harian (GitHub Actions)

1. Pastikan repo sudah **privat** (Tahap 1). Workflow sengaja gagal bila repo publik.
2. GitHub → repo → **Settings → Secrets and variables → Actions → New repository secret**:
   - Name: `NEON_DATABASE_URL`
   - Value: connection string Neon dari Tahap 2 (direct, bukan `-pooler`)
3. Tab **Actions** → **Backup database harian** → **Run workflow** (uji pertama manual).

**Cek berhasil:** run berwarna hijau; di bagian bawah halaman run ada artifact `yahata-YYYYMMDD-HHMM.dump`;
log langkah "Periksa file backup" menampilkan daftar tabel. Setelah itu backup berjalan sendiri
setiap 01:00 WIB dan disimpan 90 hari.

### 7.2 Backup manual mingguan (admin)

Setiap Senin: Actions → run backup terbaru → unduh artifact → simpan di OneDrive / server kantor.
Ini cadangan di luar GitHub. Ekspor Excel di menu Audit Log / Control Stock juga berguna sebagai arsip
yang mudah dibaca manusia.

### 7.3 Uji restore (wajib sekali di awal)

Backup yang belum pernah dicoba belum tentu bisa dipakai. Pulihkan ke database **lokal** di laptop:

```powershell
# file .dump hasil unduhan artifact (zip) diekstrak dulu
createdb -U postgres yahata_restore_test
pg_restore -U postgres -d yahata_restore_test --no-owner --no-privileges yahata-20261203-0100.dump
psql -U postgres -d yahata_restore_test -c "select count(*) from damage_reports;"
```

Jumlah baris harus sama dengan di web. Setelah selesai: `dropdb -U postgres yahata_restore_test`.

**Restore ke Neon** (jika data rusak/hilang): buat branch/database baru di Neon, `pg_restore` ke sana
memakai connection string-nya, cek isinya, lalu ganti `DB_URL` di Render ke database baru.
Jangan menimpa database yang sedang dipakai sebelum yakin hasil restore benar.

> Pengembangan lanjutan (disepakati): enkripsi file backup dengan kata sandi.

---

## Tahap 8 — Superapps (DILEWATI DULU)

> Kerjakan tahap ini **setelah aplikasi Superapps (proyek terpisah) siap**. Sisi tooling sudah
> menyediakan "colokannya"; di sini kita hanya mengisi kunci dan menguji sambungannya.

1. Isi `SSO_SECRET` dan `SUPERAPPS_API_KEY` di Render (Tahap 4).
2. Kirim [`docs/SUPERAPPS.md`](SUPERAPPS.md) ke tim Superapps; minta IP server Superapps → `SUPERAPPS_ALLOWED_IPS`.
3. Pastikan akun admin punya `nik` yang sama persis dengan Superapps (menu **Pengaturan Akun**).

**Uji SSO tanpa Superapps** (di laptop, `.env` lokal berisi `SSO_SECRET` dev):

```powershell
php artisan sso:tiket 90011
# → buka URL yang dicetak dalam 60 detik → langsung masuk sebagai akun dengan NIK 90011
```

**Uji jendela:**

```powershell
curl.exe -H "X-Superapps-Key: <SUPERAPPS_API_KEY>" https://<app>.onrender.com/api/v1/superapps/dashboard
```

Tanpa kunci → `401`. Semua `/api/v1/*` sekarang wajib kunci (tidak publik lagi).

---

## Tahap 9 — Nanti: pindah ke domain PT

Saat PT membeli domain (mis. `control-stock.yahata.co.id`):

1. Render → service → **Settings → Custom Domains** → tambah subdomain → ikuti instruksi DNS (CNAME).
2. Ganti `APP_URL` ke `https://control-stock.yahata.co.id`.
3. **Cetak ulang label QR** (QR berisi `APP_URL`).
4. Beri tahu tim Superapps alamat baru untuk card.
5. Bila pindah ke server/VPS sendiri: `Dockerfile` yang sama bisa dipakai; data dipindah dengan
   backup Tahap 7 (`pg_dump` → `pg_restore`).

---

## Rutinitas update aplikasi

```
laptop: kerjakan di branch → test → push branch → Pull Request → merge ke main
        └─► Render otomatis build & deploy (±5 menit) → migrate otomatis
```

- Migrasi yang **menghapus** kolom/tabel: backup manual dulu (Actions → Run workflow) sebelum merge.
- Deploy gagal → Render tetap menjalankan versi lama; cek tab **Logs**.
- Variabel `.env` produksi hanya diubah di Render → **Environment**, bukan di git.

## Pemecahan masalah

| Gejala | Penyebab umum | Solusi |
|---|---|---|
| Semua orang melihat halaman tolakan | IP kantor berganti | Tahap 6 "Jika IP kantor berganti", atau sakelar darurat |
| Halaman tolakan menampilkan IP `10.x.x.x` yang berganti-ganti | Itu IP internal Render, bukan IP pengunjung; `OFFICE_CLIENT_IP_HEADER` belum diisi | Environment Render: `OFFICE_CLIENT_IP_HEADER=CF-Connecting-IP`. **Jangan** memasukkan IP `10.x` ke `OFFICE_ALLOWED_IPS` |
| Error 500 setelah deploy | Variabel kurang (`APP_KEY`, `DB_URL`) | Render → Logs; lengkapi Environment |
| Pembukaan pertama sangat lambat | Render/Neon sedang tidur | Normal di paket gratis; tunggu |
| Login SSO: "tiket tidak sah" | `SSO_SECRET` beda / jam server salah / tiket dipakai ulang | Samakan kunci; buka lagi dari Superapps |
| Login SSO: "NIK belum terdaftar" | Kolom `nik` akun kosong/beda | Isi NIK di Pengaturan Akun |
| Halaman tampil tanpa CSS | Asset build gagal | Render → Logs bagian `npm run build` |
| Backup gagal "Repo ini PUBLIK" | Repo belum privat | Tahap 1.1 |
| Dari laptop: `Endpoint ID is not specified` | PHP XAMPP memakai libpq lama (11.x, belum mendukung SNI) | Khusus laptop: password ditulis `endpoint%3D<ep-id>%24<password>` (lihat di bawah). Render tidak perlu |
| Password database ikut terkirim ke chat/file | Bocor | Neon → **Roles** → `neondb_owner` → **Reset password**, lalu perbarui `DB_URL` di Render |

**Connection string khusus laptop (libpq lama).** Tempel string asli hanya di terminal:

```powershell
$asli = 'CONNECTION_STRING_ASLI_DARI_NEON'
$u = [uri]$asli
$ep = $u.Host.Split('.')[0] -replace '-pooler$', ''
$user, $pw = $u.UserInfo.Split(':', 2)
$env:DB_URL = "postgresql://${user}:endpoint%3D$ep%24$pw@$($u.Host)$($u.PathAndQuery)"
"Endpoint ID: $ep"
php artisan db:show
Remove-Item Env:DB_URL, Variable:asli, Variable:pw
```

Endpoint ID = bagian host sebelum titik pertama, tanpa `-pooler` (mis. `ep-nama-acak-123456`).
