#!/usr/bin/env bash
# ./serve.sh atx        → start server for project 'atx' on localhost:8080
# PORT=9000 ./serve.sh atx  → use a different port

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

resolve() {
  local name
  name=$(echo "$1" | tr '[:lower:]' '[:upper:]')
  if [ ! -f "$SCRIPT_DIR/.env" ]; then echo "Error: no .env file — copy .env.example to .env"; exit 1; fi
  set -a; source "$SCRIPT_DIR/.env" 2>/dev/null; set +a
  local path_var="${name}_PATH"
  local output_var="${name}_OUTPUT"
  local path="${!path_var}"
  local output="${!output_var}"
  if [ -z "$path" ]; then exit 1; fi
  echo "${path}|${output:-./output}"
}

list_projects() {
  echo "Available projects:"
  if [ ! -f "$SCRIPT_DIR/.env" ]; then
    echo "  (no .env file — copy .env.example to .env)"
    return
  fi
  grep -v '^#' "$SCRIPT_DIR/.env" | grep '_PATH=' | while IFS='=' read -r key val; do
    name="${key%_PATH}"
    name=$(echo "$name" | tr '[:upper:]' '[:lower:]')
    printf '  %-15s %s\n' "$name" "$val"
  done
}

if [ -z "$1" ]; then
  list_projects
  echo ""
  echo "Usage: ./serve.sh <project>"
  exit 0
fi

RESULT=$(resolve "$1")
if [ $? -ne 0 ]; then
  echo "Error: project '$1' not found in .env"
  echo ""; list_projects; exit 1
fi

PROJECT_PATH="${RESULT%%|*}"
OUTPUT_PATH="${RESULT##*|}"

# Convert relative path to absolute
if [[ "$OUTPUT_PATH" != /* ]]; then
  OUTPUT_PATH="$SCRIPT_DIR/$OUTPUT_PATH"
fi

export PHP_PROJECT_PATH="$PROJECT_PATH"
export PHP_OUTPUT_PATH="$OUTPUT_PATH"
export PHP_SCRIPT_DIR="$SCRIPT_DIR"

PORT="${PORT:-8080}"
echo "PHP Graph Tool  →  http://localhost:$PORT"
echo "Project : $PROJECT_PATH"
echo "Output  : $OUTPUT_PATH"
echo ""
open "http://localhost:$PORT" 2>/dev/null || true

php -S "localhost:$PORT" "$SCRIPT_DIR/serve.php"
