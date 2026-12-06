# Deploy Portum ke Railway (branch `dev`)

Panduan singkat. Railway tidak minta kartu: akun baru dapat trial $5 untuk 30 hari,
setelah itu paket gratis memberi kredit $1/bulan. **Ini deploy untuk demo** — bukan
untuk pemakaian bank selamanya (lihat catatan bank di bawah).

## 0. Sebelum deploy — WAJIB di laptop dulu

Di laptop (Laragon), di branch `dev` setelah PR ini di-merge:

```powershell
composer update
git add composer.lock
git commit -m "chore: update composer.lock untuk Railway (ext-pdo_mysql)"
git push
```

Kenapa: PR ini menambah `ext-pdo_mysql` di `composer.json` (supaya Railway memasang
driver MySQL). Kalau lock belum diperbarui, build di Railway gagal karena lock dan
`composer.json` tidak cocok.

## 1. Buat project di Railway

1. Daftar di railway.com (tidak perlu kartu) dan sambungkan akun GitHub.
2. New Project → **Deploy from GitHub repo** → pilih `alifamarsya/portum`.
3. Di service yang terbentuk, atur **Branch: `dev`** (Settings → Source) — push ke
   branch lain tidak akan men-deploy ulang website ini.
4. Tambah database: di kanvas project, **New → Database → MySQL**.

## 2. App service (website)

Di service aplikasi, isi **Variables** (Raw Editor):

```
APP_NAME="Portal Umum & Aset"
APP_ENV=production
APP_DEBUG=false
APP_KEY=base64:...              <- hasil `php artisan key:generate --show` di laptop, jangan commit kuncinya
APP_URL=https://${{RAILWAY_PUBLIC_DOMAIN}}
DB_CONNECTION=mysql
DB_URL=${{MySQL.MYSQL_URL}}
QUEUE_CONNECTION=database
SESSION_DRIVER=database
CACHE_STORE=database
LOG_CHANNEL=stderr
MAIL_MAILER=log
```

Lalu di **Settings → Deploy**:

- **Pre-Deploy Command:** `chmod +x ./railway/init-app.sh && sh ./railway/init-app.sh`
  (menjalankan migrasi, `storage:link`, dan cache ulang — tanpa `route:cache`
  karena `routes/web.php` memakai closure route).
- **Build Command:** biarkan bawaan Railway (composer install). **Jangan isi
  `npm run build`** — Portum memakai Tailwind lewat CDN, tidak butuh build frontend.
- **Healthcheck Path:** `/up`
- **Networking → Generate Domain** untuk alamat website-nya.

Railway otomatis mendeteksi Laravel dan menjalankannya via php-fpm + Caddy.

## 3. Worker service (antrean)

Buat service baru dari repo yang sama, beri nama mis. `worker`:

- **Custom Start Command:** `chmod +x ./railway/run-worker.sh && sh ./railway/run-worker.sh`
- Isi **Variables** yang sama seperti App service (terutama `APP_KEY` dan `DB_URL`).
- **Jangan** beri domain publik — worker tidak melayani web.

## 4. Supaya lampiran tidak hilang tiap deploy

Pasang **Volume** di App service (paket gratis menyediakan 1 volume 0,5 GB):

- **Mount Path:** `/app/storage/app/public`

Tanpa volume, file lampiran yang diunggah hilang setiap kali ada deploy ulang.

## 5. Yang TIDAK jalan di paket gratis

Paket gratis hanya muat **3 service**: App + MySQL + Worker. Jadi **tidak ada Cron
service** — scheduler Laravel tidak jalan. Akibatnya:

- Alur tiket (buat → verifikasi → disposisi Kadiv → kerjakan → selesai) tetap jalan.
- Yang tidak jalan otomatis: cek SLA, auto-close tiket, pengingat jatuh tempo,
  ETL Data Warehouse, verifikasi rantai hash malam hari.

Kalau suatu saat butuh scheduler, tambahkan Cron service (butuh paket berbayar).

## 6. Setelah deploy pertama

- Buat akun admin pertama lewat console Railway (`railway run php artisan tinker`),
  **jangan** `db:seed` (data dummy + password tebakan).
- Uji login + buat 1 tiket percobaan + cek lampiran bisa dibuka dan diunduh.
- Push ke `dev` akan men-deploy ulang otomatis.

## Catatan bank

Aplikasi dan data tinggal di server Railway (luar), bukan di server bank — perlu
persetujuan mentor/IT bank sebelum dipakai untuk data asli. Kalau harus di server
bank, tetap pakai cara zip-flashdisk (`DEPLOY_LARAVEL_CLOUD.md` memuat caranya).
