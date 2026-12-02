# Integrasi Superapps YFI — Control Stock Tooling

Untuk: tim Superapps (@tanny). Status: **draf untuk disepakati**.

Sistem Control Stock Tooling tersambung ke Superapps lewat dua jalur:

| Jalur | Fungsi | Siapa yang memanggil |
|---|---|---|
| **Pintu** (SSO) | Karyawan klik card → langsung masuk ke web Control Stock | Browser karyawan |
| **Jendela** (API ringkasan) | Superapps menampilkan angka ringkasan dashboard di dalam Superapps | Server Superapps |

Keduanya hanya berfungsi dari jaringan kantor: web Control Stock menolak IP di luar kantor,
dan Superapps sendiri juga dibatasi ke jaringan kantor.

---

## 1. Pintu — SSO

Mengikuti *Panduan Menyambungkan Sistem ke Superapps YFI (SSO)* tanpa perubahan format.

| Item | Nilai |
|---|---|
| URL tujuan card | `<APP_URL>/sso#tiket=<tiket>` |
| Format tiket | `base64url("<nik>|<exp>") . "." . hex(HMAC-SHA256(B, SSO_SECRET))` |
| Masa berlaku | `exp` = sekarang + 60 detik; ditolak bila > 120 detik ke depan |
| Sekali pakai | Ya (tanda tangan dicatat di cache sampai kedaluwarsa) |
| Pembatas | 10 percobaan / menit / IP |
| Kunci | `SSO_SECRET`, minimal 32 karakter, khusus sistem ini, dev ≠ produksi |

Akun dicocokkan lewat kolom `nik` yang sama persis dengan NIK di Superapps. NIK yang tidak
terdaftar atau akunnya tidak aktif ditolak; akun tidak pernah dibuat otomatis. Saat ini hanya
admin yang memiliki NIK.

## 2. Jendela — API ringkasan dashboard

```
GET <APP_URL>/api/v1/superapps/dashboard
X-Superapps-Key: <SUPERAPPS_API_KEY>
```

`Authorization: Bearer <SUPERAPPS_API_KEY>` juga diterima.

Pengaman:

1. **Kunci API khusus** `SUPERAPPS_API_KEY` (minimal 32 karakter, berbeda dari `SSO_SECRET`).
2. **Filter IP server Superapps** `SUPERAPPS_ALLOWED_IPS`. *Mohon kirimkan IP publik server Superapps.*
3. **Hanya angka agregat**: tidak ada nama orang, NIK, atau isi laporan.
4. **Maksimal 60 permintaan / menit**; permintaan ditolak dicatat di log beserta IP-nya.

Saran: panggil dari server Superapps, simpan hasilnya di cache selama 1–5 menit. Kunci API
tidak boleh sampai ke browser.

### Contoh respons `200`

```json
{
  "data": {
    "total_items": 37,
    "stock": { "order": 6, "secure": 31, "empty": 2, "shortage_qty": 14 },
    "life": { "tracked": 20, "red": 3, "yellow": 5, "urgent": 1 },
    "damage_reports": { "today": 2, "this_month": 18, "needs_review": 1 },
    "generated_at": "2026-12-02T09:30:00+07:00",
    "app_url": "https://control-stock.example.co.id"
  }
}
```

| Field | Arti |
|---|---|
| `total_items` | Jumlah item tooling di master |
| `stock.order` / `stock.secure` | Item dengan stok di bawah / di atas Min Stock |
| `stock.empty` | Item dengan stok 0 |
| `stock.shortage_qty` | Total pcs kekurangan menuju Min Stock |
| `life.tracked` | Tool yang life time-nya sudah dilacak |
| `life.red` / `life.yellow` | Tool dengan pemakaian life ≥ 80% / 50–79% |
| `life.urgent` | Tool life ≥ 80% **dan** stok ORDER |
| `damage_reports.today` / `this_month` | Jumlah laporan kerusakan |
| `damage_reports.needs_review` | Laporan yang menunggu tinjauan admin |
| `app_url` | Alamat web Control Stock (card → `app_url/sso#tiket=...`) |

### Respons gagal

| Kode | Arti |
|---|---|
| `401` | Kunci kosong / salah |
| `403` | IP bukan server Superapps |
| `429` | Lebih dari 60 permintaan / menit |
| `503` | Kunci API belum dikonfigurasi di sistem Control Stock |

## 3. Yang kami butuhkan dari tim Superapps

- [ ] `SSO_SECRET` dikirim lewat pesan pribadi (atau kami yang membuat dan mengirimkan).
- [ ] IP publik server Superapps (untuk `SUPERAPPS_ALLOWED_IPS`).
- [ ] Persetujuan isi JSON di atas: angka mana yang ingin ditampilkan.
- [ ] Kode sistem di Superapps (untuk nama `SSO_SECRET_<KODE>`).
