#!/bin/bash
# ./run.sh atx         → generate + open browser
# ./run.sh             → list projects
# ./run.sh --path=...  → direct mode

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

resolve() {
  local name
  name=$(echo "$1" | tr '[:lower:]' '[:upper:]')
  if [ ! -f "$SCRIPT_DIR/.env" ]; then exit 1; fi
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
  echo "Usage: ./run.sh <project>"
  exit 0
fi

if [[ "$1" == --* ]]; then
  php "$SCRIPT_DIR/analyze.php" "$@"
  exit $?
fi

RESULT=$(resolve "$1")
if [ $? -ne 0 ]; then
  echo "Error: project '$1' not found in .env"
  echo ""; list_projects; exit 1
fi

shift
PROJECT_PATH="${RESULT%%|*}"
OUTPUT_PATH="${RESULT##*|}"

php "$SCRIPT_DIR/analyze.php" --path="$PROJECT_PATH" --output="$OUTPUT_PATH" "$@"
echo ""
echo "Opening graph..."
open "$OUTPUT_PATH/graph.html"
