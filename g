#!/usr/bin/env bash
# PHP Graph Tool — unified CLI
#
#   ./g                      list configured projects
#   ./g list                 list configured projects
#   ./g run  <project>       generate graph + open browser
#   ./g serve <project>      start dev server (browser re-scan)
#   ./g watch <project>      watch PHP files + auto-regenerate
#   ./g help                 show this help
#
#   PORT=9000 ./g serve atx  override default port (8080)

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

# ── shared helpers ────────────────────────────────────────────

_load_env() {
  [ -f "$SCRIPT_DIR/.env" ] || { echo "Error: no .env file — copy .env.example to .env"; exit 1; }
  set -a; source "$SCRIPT_DIR/.env" 2>/dev/null; set +a
}

list_projects() {
  if [ ! -f "$SCRIPT_DIR/.env" ]; then
    echo "  (no .env file — copy .env.example to .env)"
    return
  fi
  grep -v '^#' "$SCRIPT_DIR/.env" | grep '_PATH=' | while IFS='=' read -r key val; do
    local name="${key%_PATH}"
    name=$(echo "$name" | tr '[:upper:]' '[:lower:]')
    printf '  %-15s %s\n' "$name" "$val"
  done
}

resolve_project() {
  local key
  key=$(echo "$1" | tr '[:lower:]' '[:upper:]')
  _load_env
  local path_var="${key}_PATH"
  local output_var="${key}_OUTPUT"
  local path="${!path_var}"
  local output="${!output_var}"
  if [ -z "$path" ]; then
    echo "Error: project '$1' not found in .env" >&2
    echo "" >&2; list_projects >&2; exit 1
  fi
  echo "${path}|${output:-./output}"
}

# ── subcommands ───────────────────────────────────────────────

cmd_list() {
  echo "Projects:"
  list_projects
  echo ""
  echo "Usage: ./g <run|serve|watch> <project>"
}

cmd_run() {
  if [ -z "$1" ]; then
    echo "Usage: ./g run <project>  OR  ./g run --path=<dir>"
    echo ""; list_projects; exit 1
  fi
  if [[ "$1" == --* ]]; then
    php "$SCRIPT_DIR/analyze.php" "$@"; exit $?
  fi
  local RESULT
  RESULT=$(resolve_project "$1") || exit 1
  shift
  local PROJECT_PATH="${RESULT%%|*}"
  local OUTPUT_PATH="${RESULT##*|}"
  php "$SCRIPT_DIR/analyze.php" --path="$PROJECT_PATH" --output="$OUTPUT_PATH" "$@"
  echo ""
  echo "Opening graph..."
  open "$OUTPUT_PATH/graph.html"
}

cmd_serve() {
  if [ -z "$1" ]; then
    echo "Usage: ./g serve <project>"
    echo ""; list_projects; exit 1
  fi
  local RESULT
  RESULT=$(resolve_project "$1") || exit 1
  local PROJECT_PATH="${RESULT%%|*}"
  local OUTPUT_PATH="${RESULT##*|}"
  [[ "$OUTPUT_PATH" != /* ]] && OUTPUT_PATH="$SCRIPT_DIR/$OUTPUT_PATH"
  if [ ! -f "$OUTPUT_PATH/graph.html" ]; then
    echo "graph.html not found — running analysis first..."
    php "$SCRIPT_DIR/analyze.php" --path="$PROJECT_PATH" --output="$OUTPUT_PATH"
    echo ""
  fi
  export PHP_PROJECT_PATH="$PROJECT_PATH"
  export PHP_OUTPUT_PATH="$OUTPUT_PATH"
  export PHP_SCRIPT_DIR="$SCRIPT_DIR"
  local PORT="${PORT:-8080}"
  echo "PHP Graph Tool  →  http://localhost:$PORT"
  echo "Project : $PROJECT_PATH"
  echo "Output  : $OUTPUT_PATH"
  echo ""
  open "http://localhost:$PORT" 2>/dev/null || true
  php -S "localhost:$PORT" "$SCRIPT_DIR/serve.php"
}

cmd_watch() {
  if [ -z "$1" ]; then
    echo "Usage: ./g watch <project>  OR  ./g watch --path=<dir>"
    echo ""; list_projects; exit 1
  fi
  local PROJECT_PATH="" OUTPUT_PATH="$SCRIPT_DIR/output" EXTRA_ARGS=""
  if [[ "$1" != --* ]]; then
    local RESULT
    RESULT=$(resolve_project "$1") || exit 1
    PROJECT_PATH="${RESULT%%|*}"
    OUTPUT_PATH="${RESULT##*|}"
    shift
  fi
  for arg in "$@"; do
    case $arg in
      --path=*)          PROJECT_PATH="${arg#*=}" ;;
      --output=*)        OUTPUT_PATH="${arg#*=}" ;;
      --include-facades) EXTRA_ARGS="$EXTRA_ARGS --include-facades" ;;
    esac
  done
  if [ -z "$PROJECT_PATH" ]; then
    echo "Usage: ./g watch <project>  OR  ./g watch --path=<dir>"
    echo ""; list_projects; exit 1
  fi
  local FSWATCH=/opt/homebrew/bin/fswatch
  [ -x "$FSWATCH" ] || FSWATCH=$(which fswatch 2>/dev/null)
  if [ -z "$FSWATCH" ] || [ ! -x "$FSWATCH" ]; then
    echo "Error: fswatch not found. Install: brew install fswatch"; exit 1
  fi
  _run_analysis() {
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
  _run_analysis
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
      _run_analysis
    done
}

cmd_help() {
  echo "PHP Graph Tool"
  echo ""
  echo "Usage: ./g <command> [project]"
  echo ""
  echo "Commands:"
  printf '  %-25s %s\n' "list"              "Show configured projects"
  printf '  %-25s %s\n' "run   <project>"   "Generate graph + open browser"
  printf '  %-25s %s\n' "serve <project>"   "Start dev server with re-scan"
  printf '  %-25s %s\n' "watch <project>"   "Watch PHP files + auto-regenerate"
  echo ""
  echo "Options (run / watch):"
  printf '  %-25s %s\n' "--include-facades" "Include Laravel facade calls"
  echo ""
  echo "Environment:"
  printf '  %-25s %s\n' "PORT=9000 ./g serve atx" "Override default port (8080)"
  echo ""
  echo "Projects:"
  list_projects
}

# ── entry point ───────────────────────────────────────────────

CMD="${1:-list}"
shift 2>/dev/null || true

case "$CMD" in
  list|-l)          cmd_list ;;
  run|-r)           cmd_run "$@" ;;
  serve|-s)         cmd_serve "$@" ;;
  watch|-w)         cmd_watch "$@" ;;
  help|-h|--help)   cmd_help ;;
  --path=*)         cmd_run "$CMD" "$@" ;;
  *)
    echo "Unknown command: '$CMD'"
    echo "Run './g help' for usage."
    exit 1
    ;;
esac
