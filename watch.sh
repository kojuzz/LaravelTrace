#!/bin/bash
# ./watch.sh atx           → watch named project
# ./watch.sh --path=...    → direct mode
# Requires: /opt/homebrew/bin/fswatch

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_PATH=""
OUTPUT_PATH="$SCRIPT_DIR/output"
EXTRA_ARGS=""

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

# Named project (first arg has no --)
if [ -n "$1" ] && [[ "$1" != --* ]]; then
  RESULT=$(resolve "$1")
  if [ $? -ne 0 ]; then
    echo "Error: project '$1' not found in .env"
    echo ""; list_projects; exit 1
  fi
  PROJECT_PATH="${RESULT%%|*}"
  OUTPUT_PATH="${RESULT##*|}"
  shift
fi

for arg in "$@"; do
  case $arg in
    --path=*)           PROJECT_PATH="${arg#*=}" ;;
    --output=*)         OUTPUT_PATH="${arg#*=}" ;;
    --include-facades)  EXTRA_ARGS="$EXTRA_ARGS --include-facades" ;;
  esac
done

if [ -z "$PROJECT_PATH" ]; then
  echo "Usage: ./watch.sh <project>  OR  ./watch.sh --path=<dir>"
  echo ""; list_projects; exit 1
fi

FSWATCH=/opt/homebrew/bin/fswatch
if [ ! -x "$FSWATCH" ]; then
  FSWATCH=$(which fswatch 2>/dev/null)
fi
if [ -z "$FSWATCH" ] || [ ! -x "$FSWATCH" ]; then
  echo "Error: fswatch not found. Install: brew install fswatch"
  exit 1
fi

run_analysis() {
  php "$SCRIPT_DIR/analyze.php" --path="$PROJECT_PATH" --output="$OUTPUT_PATH"$EXTRA_ARGS
  echo "  --> $OUTPUT_PATH/graph.html updated"
  echo ""
}

echo "========================================="
echo " PHP Call Graph Watcher"
echo "========================================="
echo " Project : $PROJECT_PATH"
echo " Output  : $OUTPUT_PATH"
echo " Press Ctrl+C to stop"
echo "========================================="
echo ""

run_analysis
echo "Opening graph..."
open "$OUTPUT_PATH/graph.html"

echo "Watching for changes in app/ and routes/ ..."
echo ""

"$FSWATCH" -r --event=Updated --event=Created \
        --include='\.php$' --exclude='/vendor/' \
        "$PROJECT_PATH/app" "$PROJECT_PATH/routes" \
| while read -r _; do
    sleep 0.3
    echo "Change detected — regenerating..."
    run_analysis
  done
