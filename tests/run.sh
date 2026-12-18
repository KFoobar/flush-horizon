set -eu

directory=$(mktemp -d)
socket="$directory/redis.sock"
redis-server --port 0 --unixsocket "$socket" --unixsocketperm 700 \
    --dir "$directory" --save '' --appendonly no \
    --rename-command FLUSHALL '' --rename-command FLUSHDB '' --rename-command KEYS '' \
    >"$directory/redis.log" 2>&1 &
server=$!

cleanup() {
    kill "$server" 2>/dev/null || true
    wait "$server" 2>/dev/null || true
    rm -f "$socket" "$directory/redis.log"
    rmdir "$directory"
}
trap cleanup EXIT
trap 'exit 1' HUP INT TERM

attempt=0
while [ ! -S "$socket" ]; do
    if ! kill -0 "$server" 2>/dev/null || [ "$attempt" -ge 100 ]; then
        cat "$directory/redis.log" >&2
        exit 1
    fi
    attempt=$((attempt + 1))
    sleep 0.05
done

export FLUSH_HORIZON_TEST_SOCKET="$socket"
for driver in phpredis predis; do
    echo "Testing $driver"
    FLUSH_HORIZON_TEST_DRIVER="$driver" "${PHP_BINARY:-php}" vendor/bin/phpunit \
        --no-configuration --bootstrap vendor/autoload.php tests
done
