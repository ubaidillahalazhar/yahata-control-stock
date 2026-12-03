#!/bin/sh
# Dijalankan setiap kali server (container) menyala.
set -e

# Render memberi nomor port lewat variabel PORT; Apache harus mendengarkan port itu.
PORT="${PORT:-8080}"
sed -i "s/^Listen .*/Listen ${PORT}/" /etc/apache2/ports.conf
sed -i "s/<VirtualHost \*:[0-9]*>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/000-default.conf

# Folder storage wajib ada (disk Render gratis selalu mulai kosong).
mkdir -p storage/app/private storage/app/public storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs
chown -R www-data:www-data storage bootstrap/cache

# Simpan konfigurasi/route/view dalam cache → lebih cepat.
php artisan config:cache
php artisan route:cache
php artisan view:cache

# Tambah tabel/kolom baru bila ada migrasi baru (aman diulang; tidak menghapus data).
php artisan migrate --force

echo "Yahata Control Stock siap di port ${PORT}"
exec apache2-foreground
