#!/bin/bash
# PHP Call Graph Watcher — auto-regenerates graph.html on PHP file changes
# Requires: brew install fswatch

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_PATH=""
OUTPUT_PATH="$SCRIPT_DIR/output"
EXTRA_ARGS=""

for arg in "$@"; do
  case $arg in
    --path=*)            PROJECT_PATH="${arg#*=}" ;;
    --output=*)          OUTPUT_PATH="${arg#*=}" ;;
    --include-facades)   EXTRA_ARGS="$EXTRA_ARGS --include-facades" ;;
  esac
done

if [ -z "$PROJECT_PATH" ]; then
  echo "Usage: ./watch.sh --path=/path/to/project [--output=./output] [--include-facades]"
  exit 1
fi

if ! command -v fswatch &>/dev/null; then
  echo "Error: fswatch not found."
  echo "Install with: brew install fswatch"
  exit 1
fi

run_analysis() {
  php "$SCRIPT_DIR/analyze.php" --path="$PROJECT_PATH" --output="$OUTPUT_PATH"$EXTRA_ARGS
  echo "  --> open $OUTPUT_PATH/graph.html to see the updated graph"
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

echo "Watching for changes in app/ and routes/ ..."
echo ""

fswatch -r --event=Updated --event=Created \
        --include='\.php$' --exclude='/vendor/' \
        "$PROJECT_PATH/app" "$PROJECT_PATH/routes" \
| while read -r _; do
    sleep 0.3   # debounce
    echo "Change detected — regenerating..."
    run_analysis
  done
