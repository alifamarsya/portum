# Deploy Portum ke Laravel Cloud (branch `dev`)

Panduan singkat. Kode di branch ini sudah disiapkan; langkah di dashboard tetap harus dilakukan manual.

## 0. Sebelum deploy — WAJIB di laptop dulu

Di laptop (Laragon), di branch ini:

```powershell
composer update league/flysystem-aws-s3-v3 aws/aws-sdk-php
git add composer.lock
git commit -m "chore: update composer.lock untuk package Cloud"
git push
```

Kenapa: `composer.json` di branch ini sudah berisi 2 package baru, tapi `composer.lock`
belum ikut berubah (tidak bisa dibuat di mesin ini, tanpa PHP). Kalau lock belum
diperbarui, build di Cloud gagal karena `composer install` menolak lock yang tidak cocok
dengan `composer.json`.

## 1. Buat aplikasi di Cloud

1. Buka cloud.laravel.com → buat aplikasi baru → sambungkan repo GitHub `alifamarsya/portum`.
2. **Branch: `dev`** (bukan `main`). Push ke branch lain tidak akan men-deploy ulang website ini.
3. Region: pilih yang terdekat (Singapore).
4. Paket: Starter ($5/bulan + pemakaian, 31 hari pertama gratis).

## 2. Perintah build & deploy

- Build command: biarkan bawaan Cloud.
- Deploy command: `php artisan migrate --force`
- JANGAN pakai: `db:seed` (data dummy + password tebakan), `storage:link`,
  `queue:restart`, `optimize:clear` (dilarang Cloud).

## 3. Pasang resource (satu region dengan aplikasi)

1. **Database MySQL** — Cloud mengisi sendiri `DB_HOST`, `DB_USERNAME`, `DB_PASSWORD`,
   `DB_DATABASE`. Database baru ini kosong; tabel dibuat oleh `migrate --force`.
   Data dari Laragon tidak ikut pindah.
2. **Bucket (Object Storage)** — PENTING: saat memasang bucket, beri nama disk **`public`**.
   Cloud akan menggantikan disk `public` lokal dengan bucket ini, jadi semua lampiran
   (tiket, disposisi, mutasi, disposal) tersimpan di bucket dan tidak hilang saat
   deploy ulang. Kalau namanya bukan `public`, file tetap tersimpan di disk lokal
   Cloud dan hilang tiap deploy. Cloud mengisi `FILESYSTEM_DISK` + kredensial `AWS_*`.
3. **Managed Queue** — untuk notifikasi & job antrean (pakai SQS di belakang layar;
   package `aws/aws-sdk-php` sudah ditambahkan di branch ini). Pastikan
   `QUEUE_CONNECTION=sqs` di environment variables.

## 4. Environment variables

- `APP_KEY`: dibuat otomatis oleh Cloud.
- `APP_URL`: diisi Cloud (atau domain sendiri).
- `DB_*`, `FILESYSTEM_DISK`, `AWS_*`, `SQS_*`: diisi otomatis dari resource yang dipasang.
- Scheduler (pengingat jatuh tempo, ETL DW, cek SLA, verifikasi hash) jalan otomatis
  di Cloud — tidak perlu cron.

## 5. Setelah deploy pertama

- Buat akun admin pertama lewat console Cloud (`php artisan tinker`), jangan via seeder.
- Uji login + buat 1 tiket percobaan + cek lampiran bisa dibuka dan diunduh.
- Push ke `dev` akan men-deploy ulang otomatis (bisa dimatikan di Settings > Deployments
  kalau mau deploy manual saja).

## Catatan bank

Aplikasi dan data tinggal di server Laravel (luar), bukan di server bank — perlu
persetujuan mentor/IT bank sebelum dipakai untuk data asli. Kalau harus di server
bank, tetap pakai cara zip-flashdisk.
