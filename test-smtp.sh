#!/bin/sh
# Send a real OpenCart SMTP message to Mailpit.
# Usage: test-smtp.sh <image> [--expect-reject]
set -eu

IMAGE="${1:?image tag required}"
EXPECT_REJECT=0

if [ "${2:-}" = "--expect-reject" ]; then
	EXPECT_REJECT=1
fi

SCRIPT_DIR=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
MAILPIT="mailpit-$$"

cleanup() {
	docker rm -f "$MAILPIT" >/dev/null 2>&1 || true
}
trap cleanup EXIT

docker run -d --name "$MAILPIT" --network host axllent/mailpit >/dev/null

ready=0
i=0
while [ "$i" -lt 30 ]; do
	if wget -q -O- http://127.0.0.1:8025/api/v1/info >/dev/null 2>&1 \
		|| curl -fsS http://127.0.0.1:8025/api/v1/info >/dev/null 2>&1; then
		ready=1
		break
	fi
	i=$((i + 1))
	sleep 1
done

if [ "$ready" -ne 1 ]; then
	echo "Mailpit did not become ready" >&2
	docker logs "$MAILPIT" >&2 || true
	exit 1
fi

curl -fsS -X DELETE http://127.0.0.1:8025/api/v1/messages >/dev/null || true

set +e
docker run --rm --network host \
	--entrypoint php \
	-e SERVER_NAME=opencart.local \
	-e SMTP_HOSTNAME=127.0.0.1 \
	-e SMTP_PORT=1025 \
	-e MAILPIT_URL=http://127.0.0.1:8025 \
	-e EXPECT_REJECT="$EXPECT_REJECT" \
	-v "$SCRIPT_DIR/test-smtp.php:/tmp/test-smtp.php:ro" \
	"$IMAGE" /tmp/test-smtp.php
status=$?
set -e

echo "----- Mailpit log -----"
docker logs "$MAILPIT" || true

if [ "$status" -ne 0 ]; then
	exit "$status"
fi
