#!/bin/bash
# Dijalankan Railway sebagai Pre-Deploy Command di App service:
#   chmod +x ./railway/init-app.sh && sh ./railway/init-app.sh
# Berhenti kalau ada perintah yang gagal (set -e).

set -e

# Migrasi database (aman diulang tiap deploy)
php artisan migrate --force

# Symlink public/storage agar lampiran yang ditautkan via Storage::url()
# (mis. lampiran custom field di detail mutasi) bisa dibuka lewat browser
php artisan storage:link

# Bersihkan cache lama, lalu cache ulang konfigurasi & tampilan
php artisan optimize:clear
php artisan config:cache
php artisan view:cache

# SENGAJA TIDAK ADA route:cache — routes/web.php memakai closure route
# (mis. /admin/custom-fields dan /kategori-tiket), dan route:cache gagal
# kalau ada closure route. Tanpa route:cache aplikasi tetap jalan normal.
