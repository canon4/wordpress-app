#!/bin/sh
set -e

# El volumen de uploads puede montarse con dueño root en el primer arranque
chown -R www-data:www-data /var/www/html/wp-content/uploads

# Migraciones de datos (categorías de productos, etc.).
# Se lanzan al arrancar y NO en CI, porque CI no tiene acceso a la base de datos.
# Corren en segundo plano y nunca bloquean el arranque: si fallan, solo se registra.
# Los logs salen por el stdout del contenedor, visibles con `docker logs`.
if [ "${AMZ_MIGRATE:-on}" != "off" ] && [ -f /var/www/html/scripts/migrate.php ]; then
    ( su -s /bin/sh www-data -c "php /var/www/html/scripts/migrate.php --apply" >> /proc/1/fd/1 2>&1 || echo "[amz-migrate] fallo no bloqueante" >> /proc/1/fd/1 ) &
fi

exec "$@"
