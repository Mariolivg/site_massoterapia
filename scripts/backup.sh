#!/bin/sh
# Cópia de segurança do banco. Rode no seu computador (fora do container):
#   sh scripts/backup.sh
set -e
mkdir -p backups
ARQ="backups/massoterapia-$(date +%Y-%m-%d-%H%M).sql"
docker compose exec -T banco sh -c 'mysqldump --no-tablespaces -uroot -p"$MYSQL_ROOT_PASSWORD" --databases site_massoterapia' > "$ARQ"
echo "Backup criado: $ARQ"
