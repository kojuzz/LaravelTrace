# php-graph-tool

PHP static analysis tool that generates interactive call graphs for Laravel projects.

## Requirements

- PHP 8.1+
- [Composer](https://getcomposer.org/)
- [fswatch](https://github.com/emcrisostomo/fswatch) (for watch mode only)

## Installation

```bash
git clone <repo-url> php-graph-tool
cd php-graph-tool
composer install
```

## Quick Start

```bash
php analyze.php --path=/path/to/your/laravel-project --output=./output
open ./output/graph.html
```

## Named Projects (optional)

Copy `.env.example` to `.env` and add your project paths for short commands:

```bash
cp .env.example .env
# then edit .env
```

```env
MYAPP_PATH=/path/to/your/laravel-project
MYAPP_OUTPUT=./output-myapp
```

Then run:

```bash
# List configured projects
./run.sh

# Generate graph + open in browser
./run.sh myapp

# Watch for file changes and auto-regenerate
./watch.sh myapp
```

## Watch Mode

`watch.sh` uses [fswatch](https://github.com/emcrisostomo/fswatch) to detect changes in `app/` and `routes/`. Regenerates all output files automatically on every save.

```bash
# Install fswatch (macOS)
brew install fswatch

# Start watching
./watch.sh myapp
```

Reload the browser tab after each regeneration, or run `live-server` alongside for auto-refresh:

```bash
npm install -g live-server
live-server ./output-myapp --open=graph.html
```

## Output Files

All files are written to the `--output` directory.

| File | Description |
|---|---|
| `graph.html` | Interactive call graph (self-contained, no server needed) |
| `class_nodes.csv` | One row per class: Id, Label, Layer, Namespace |
| `class_edges.csv` | Class-to-class call edges: Source, Target, Label, Type, Weight |
| `method_nodes.csv` | One row per method + Route nodes |
| `method_edges.csv` | Method call edges + Route→Controller edges |

## graph.html Features

- **Class View / Method View** — toggle between class-level and method-level graph
- **Layer legend** — click to show/hide individual layers (Controller, Service, Repository, etc.)
- **Node details** — click a node to see its layer, connections, and neighbors
- **Search** — filter nodes by name; press Esc to clear
- **Re-layout / Fit / Zoom** — layout controls in the top bar

## Detected Layers

| Layer | Source |
|---|---|
| Route | `routes/*.php` |
| Controller | `Http/Controllers/` |
| Service | `Services/` |
| Repository | `Repositories/` |
| Model | `Models/` |
| Policy | `Policies/` |
| Notification | `Notifications/` |
| Command | `Console/Commands/` |
| Middleware | `Http/Middleware/` |
| External | Referenced classes not found in `app/` |

## CLI Reference

### analyze.php

```
php analyze.php --path=<dir> [--output=<dir>] [--include-facades] [--help]

  --path=<dir>         Laravel project root (required)
  --output=<dir>       Output directory (default: ./output)
  --include-facades    Include DB, Auth, Gate, Cache… as graph nodes
  --help               Show usage
```

### run.sh

```
./run.sh                  List configured projects
./run.sh <project>        Generate graph + open in browser
./run.sh --path=<dir>     Direct mode (same flags as analyze.php)
```

### watch.sh

```
./watch.sh <project>           Watch named project
./watch.sh --path=<dir>        Direct mode
```
