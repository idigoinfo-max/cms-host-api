# Vibe Host: app phải lắng nghe cổng 3000; health GET / → 200
FROM php:8.2-fpm-bookworm

RUN apt-get update \
  && apt-get install -y --no-install-recommends nginx libzip-dev unzip \
  && docker-php-ext-install zip \
  && rm -rf /var/lib/apt/lists/* \
  && rm -f /etc/nginx/sites-enabled/default

COPY docker/nginx.conf /etc/nginx/sites-available/cms-host-api.conf
RUN ln -s /etc/nginx/sites-available/cms-host-api.conf /etc/nginx/sites-enabled/cms-host-api.conf

COPY docker/entrypoint.sh /entrypoint.sh
RUN chmod +x /entrypoint.sh

WORKDIR /app
COPY . /app

RUN find /app -type d -exec chmod 755 {} + \
  && find /app -type f -exec chmod 644 {} + \
  && chown -R www-data:www-data /app \
  && mkdir -p /data/cms-queue \
  && chown -R www-data:www-data /data/cms-queue

ENV CMS_HOST_STORAGE=/data/cms-queue

EXPOSE 3000
ENTRYPOINT ["/entrypoint.sh"]
