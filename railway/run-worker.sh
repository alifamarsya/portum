#!/bin/bash
# Dijalankan sebagai Custom Start Command di Worker service:
#   chmod +x ./railway/run-worker.sh && sh ./railway/run-worker.sh
# Memproses antrean (notifikasi + job). Tanpa worker, notifikasi yang
# memakai ShouldQueue tidak akan terkirim.

php artisan queue:work --sleep=3 --tries=3 --max-time=3600
