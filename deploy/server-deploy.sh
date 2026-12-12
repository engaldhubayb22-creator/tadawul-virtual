#!/usr/bin/env bash
# Runs on the server, called by .github/workflows/deploy.yml after the code
# has been copied to /opt/tadawul-virtual. Safe to run again at any time.
#
#   PUBLIC_HOST=<ip or domain> bash deploy/server-deploy.sh
set -euo pipefail

cd "$(dirname "$0")/.."
ENV_FILE=deploy/.env
COMPOSE=(docker compose -f deploy/docker-compose.yml --env-file "$ENV_FILE")
export DEBIAN_FRONTEND=noninteractive

# A new server may still be running its own first-boot package updates,
# so wait for the package lock instead of failing.
if ! command -v docker >/dev/null || ! docker compose version >/dev/null 2>&1; then
  echo "==> Installing Docker"
  apt-get -o DPkg::Lock::Timeout=600 update -q
  apt-get -o DPkg::Lock::Timeout=600 install -y -q docker.io docker-compose-v2 docker-buildx
  systemctl enable --now docker
fi

# Image builds need more memory than a small server has free.
if [ "$(swapon --noheadings | wc -l)" -eq 0 ] && [ ! -e /swapfile ]; then
  echo "==> Adding 2 GB of swap"
  fallocate -l 2G /swapfile
  chmod 600 /swapfile
  mkswap /swapfile >/dev/null
  swapon /swapfile
  echo '/swapfile none swap sw 0 0' >> /etc/fstab
fi

# Secrets are generated once on the server and never leave it.
if [ ! -f "$ENV_FILE" ]; then
  echo "==> Creating $ENV_FILE"
  umask 077
  cat > "$ENV_FILE" <<ENV
POSTGRES_PASSWORD=$(openssl rand -hex 24)
APP_KEY=base64:$(openssl rand -base64 32)
APP_URL=http://${PUBLIC_HOST:-localhost}
HTTP_PORT=80
BOT_INTERVAL_MS=1000
ENV
fi

# The server's health before anything is built, so a stuck deploy still tells us why.
echo "==> Server health"
uptime || true
free -m | sed -n 1,3p || true
df -h / | tail -1 || true
docker ps --format '{{.Names}}: {{.Status}}' 2>/dev/null || true
timeout 60 "${COMPOSE[@]}" exec -T postgres psql -U tadawul -d tadawul -At -c "
  SELECT 'database ' || pg_size_pretty(pg_database_size('tadawul'));
  SELECT 'table ' || relname || ' ' || pg_size_pretty(pg_total_relation_size(oid)) || ', about ' || reltuples::bigint || ' rows'
    FROM pg_class WHERE relkind = 'r' AND relnamespace = 'public'::regnamespace ORDER BY pg_total_relation_size(oid) DESC LIMIT 6;
  SELECT 'query ' || state || ' ' || (now() - query_start) || ' ' || left(query, 90) FROM pg_stat_activity
    WHERE state <> 'idle' AND pid <> pg_backend_pid() ORDER BY query_start LIMIT 8;" 2>&1 || true
# Queries left running for many minutes belong to requests long gone; they only burn the processor.
timeout 30 "${COMPOSE[@]}" exec -T postgres psql -U tadawul -d tadawul -At -c "
  WITH old AS MATERIALIZED (
    SELECT pid, now() - query_start AS age FROM pg_stat_activity
    WHERE state = 'active' AND now() - query_start > interval '5 minutes' AND pid <> pg_backend_pid())
  SELECT 'stopped a query running for ' || age FROM old WHERE pg_terminate_backend(pid);" 2>&1 || true
timeout 20 "${COMPOSE[@]}" exec -T redis sh -c "redis-cli info memory | grep -E 'used_memory_human|used_memory_rss_human'; redis-cli dbsize" 2>&1 || true
timeout 20 "${COMPOSE[@]}" logs --tail 4 engine bot 2>&1 | cut -c1-260 || true

echo "==> Building and starting"
"${COMPOSE[@]}" up -d --build --remove-orphans

port=$(grep -E '^HTTP_PORT=' "$ENV_FILE" | cut -d= -f2)
port=${port:-80}
echo "==> Waiting for the site on port $port"
for _ in $(seq 1 30); do
  if curl -fsS -o /dev/null "http://localhost:$port/"; then
    "${COMPOSE[@]}" ps
    docker image prune -f >/dev/null
    # Free the memory held by commands the engine finished with long ago.
    timeout 300 "${COMPOSE[@]}" exec -T api php artisan queue:trim || true
    timeout 60 "${COMPOSE[@]}" exec -T redis redis-cli memory purge || true
    # One-time: move the market onto the real Saudi companies and their
    # history. The engine must not be running while the books are emptied.
    if "${COMPOSE[@]}" exec -T api php artisan market:real-history --pending >/dev/null 2>&1; then
      echo "==> Loading the real market history (once)"
      "${COMPOSE[@]}" stop engine bot feed scheduler
      "${COMPOSE[@]}" exec -T postgres psql -U tadawul -d tadawul -At -c "
        SELECT 'session ' || pid || ' ' || state || ' since ' || (now() - xact_start) || ' ' || left(query, 100)
        FROM pg_stat_activity WHERE xact_start IS NOT NULL AND pid <> pg_backend_pid() ORDER BY xact_start LIMIT 10;" || true
      timeout 900 "${COMPOSE[@]}" exec -T api php -d memory_limit=1G artisan market:real-history || echo "==> The history load failed; the old market is untouched"
      "${COMPOSE[@]}" exec -T postgres psql -U tadawul -d tadawul -c "VACUUM ANALYZE candles, daily_stats, positions, companies" || true
      "${COMPOSE[@]}" start engine feed bot scheduler
    fi
    # A look at the market after each deploy: is the engine running, and which days exist.
    sleep 20
    echo "==> Engine and bot, last lines"
    "${COMPOSE[@]}" logs --tail 12 engine bot scheduler 2>&1 | cut -c1-300 || true
    echo "==> Market state"
    "${COMPOSE[@]}" exec -T postgres psql -U tadawul -d tadawul -At -c "
      SELECT 'last trade ' || max(executed_at) FROM trades;
      SELECT 'day ' || trade_date || ': ' || count(*) || ' companies, ' || count(close) || ' closed' FROM daily_stats GROUP BY trade_date ORDER BY trade_date DESC LIMIT 4;
      SELECT 'setting ' || key || ' = ' || value FROM settings WHERE key LIKE 'day_roll%';
      SELECT 'running ' || (now() - query_start) || ' ' || left(query, 80) FROM pg_stat_activity WHERE state <> 'idle' AND now() - query_start > interval '5 seconds';" || true
    echo "==> Site is up"
    exit 0
  fi
  sleep 5
done

echo "==> Site did not answer. Service state and recent logs:"
"${COMPOSE[@]}" ps -a
"${COMPOSE[@]}" logs --tail 60
exit 1
