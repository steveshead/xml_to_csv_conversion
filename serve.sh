#!/usr/bin/env bash
# Starts the drag-and-drop XML to CSV web interface.
#
#   ./serve.sh                 # http://localhost:8080, this machine only
#   PORT=9000 ./serve.sh       # use a different port
#   HOST=0.0.0.0 APP_PASSWORD=secret ./serve.sh
#                              # let others on the network reach it, with a password
#                              # (or PUBLIC_ACCESS=true instead of a password to allow anyone)
#   MAX_UPLOAD=2G ./serve.sh   # raise the per-file upload limit (default 1G)

cd "$(dirname "$0")/web" || exit 1

HOST="${HOST:-127.0.0.1}"
PORT="${PORT:-8080}"
MAX_UPLOAD="${MAX_UPLOAD:-1G}"

echo "XML to CSV converter running at http://${HOST/0.0.0.0/localhost}:${PORT}  (Ctrl+C to stop)"
exec php \
  -d upload_max_filesize="$MAX_UPLOAD" \
  -d post_max_size="$MAX_UPLOAD" \
  -d max_execution_time=0 \
  -d max_input_time=-1 \
  -d memory_limit=512M \
  -S "${HOST}:${PORT}"
