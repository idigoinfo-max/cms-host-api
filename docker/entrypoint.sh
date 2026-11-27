#!/bin/sh
set -e

# Persistent storage (Vibe "Thư mục lưu trữ riêng")
if [ -n "${CMS_HOST_STORAGE:-}" ]; then
  mkdir -p "$CMS_HOST_STORAGE" 2>/dev/null || true
  chown -R www-data:www-data "$CMS_HOST_STORAGE" 2>/dev/null || true
  chmod -R u+rwX,g+rwX "$CMS_HOST_STORAGE" 2>/dev/null || true
fi

# Bảo đảm PHP-FPM đọc được mã nguồn
find /app -type d -exec chmod 755 {} + 2>/dev/null || true
find /app -type f -exec chmod 644 {} + 2>/dev/null || true
chown -R www-data:www-data /app 2>/dev/null || true

php-fpm -D
exec nginx -g 'daemon off;'
