# php-graph-tool

PHP static analysis tool that generates interactive call graphs for Laravel projects.
Also scans JS/Vue/JSX/TypeScript frontend files to trace HTTP calls through to Route and Controller nodes.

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
# One-time: generate graph.html and open browser
./g run atx

# Dev server with live re-scan button
./g serve atx

# Watch for PHP file changes and auto-regenerate
./g watch atx

# List configured projects
./g list
```

Or without a named project:
```bash
php analyze.php --path=/path/to/your-laravel-project --output=./output
open ./output/graph.html
```

## Named Projects (optional)

Copy `.env.example` to `.env` and add your project paths:

```bash
cp .env.example .env
```

```env
MYAPP_PATH=/path/to/your-laravel-project
MYAPP_OUTPUT=./output-myapp
```

Convention: `{NAME}_PATH` / `{NAME}_OUTPUT` (uppercase in `.env`, lowercase on CLI).

## CLI Reference — `./g`

```
./g                          List configured projects
./g list                     Same
./g run  <project>           Generate graph.html + open browser
./g serve <project>          Start dev server (auto-generates if missing)
./g watch <project>          Watch PHP files + auto-regenerate on change
./g help                     Full usage

PORT=9000 ./g serve atx      Override default port (8080)
```

Old scripts (`run.sh`, `serve.sh`, `watch.sh`) still work as thin wrappers.

## Graph Views

All four views share the same data — switchable from the toolbar.

### Frontend View
Traces the **JS → HTTP → Route → Controller** chain.
- Sidebar lists all JS functions grouped by source file
- Click a function → 2-hop ego-graph: JS node → Route node(s) → Controller node(s)
- Dashed purple edges (JS→Route), solid edges (Route→Controller)
- Detail panel shows filename, HTTP method + URL, matched route, controller targets
- Controller targets are clickable → jumps to Function View for that method

### Function View (default)
PHP method-level call graph with a searchable sidebar.
- Sidebar lists all PHP methods: `methodName (ClassName)`
- Click → 1-hop ego-graph: selected node + direct callers (sky blue) + callees (amber)
- Detail panel shows callers/callees, each clickable to navigate the graph

### Method View
Full PHP method-level call graph (all nodes at once).
- Layer toggle in sidebar (show/hide layers)
- Click node → right panel with neighbors

### Class View
Full class-level call graph (fewer nodes, broader picture).

### Shared features
- Search bar — live filter, auto-fit on single match, Esc to clear
- Fit / Zoom +/- buttons
- Re-layout button (Cose physics)
- ↻ Re-scan button (requires `./g serve`)

## JS Frontend Analysis

Automatically enabled when a `resources/` directory is found in the project.
Disable with `--no-js`; force-enable with `--include-js`.

### Scanned directories

| Directory | Typical contents |
|---|---|
| `resources/assets/internal-js/` | jQuery `$.ajax`, custom ES modules |
| `resources/assets/js/` | Template JS |
| `resources/js/` | Vue 3 SFCs, React JSX, Inertia.js pages |

### Detected patterns

| Pattern | Example |
|---|---|
| jQuery `$.ajax({ url, method })` | `$.ajax({ url: '/api/...', method: 'POST' })` |
| `fetch(url, { method })` | `fetch('/api/check-email', { method: 'POST' })` |
| `axios.get/post/put/delete(url)` | `axios.post('/api/path', data)` |
| Inertia `router.verb(route('name'))` | `router.put(route('profile.update'), data)` |
| Inertia `useForm` | `form.post(route('register'))` |
| ES6 import call | `import { foo } from './bar'; foo(arg)` — JS→JS edge |

### URL matching
- Template literal vars (`${id}`) normalized to `{param}` before matching
- Named routes (`route('name')`) resolved via Laravel `->name()` declarations
- Unmatched URLs → `External` layer node (no error)

### Edge colors in Frontend View

| Color | Meaning |
|---|---|
| Dashed purple | JS function → Route (API call) |
| Dashed teal | JS function → JS function (import + call) |
| Solid blue | Route → Controller |

## Output Files

All files written to the `--output` directory.

| File | Description |
|---|---|
| `graph.html` | Interactive call graph (self-contained, no server needed for viewing) |
| `class_nodes.csv` | One row per class: Id, Label, Layer, Namespace |
| `class_edges.csv` | Class-to-class call edges: Source, Target, Label, Type, Weight |
| `method_nodes.csv` | One row per method + Route + JS nodes |
| `method_edges.csv` | Method call edges + Route→Controller + JS→Route edges |

## Dev Server + Watch Mode

```bash
# Start dev server (serves graph.html + /rescan endpoint)
./g serve atx

# Watch PHP files in a second terminal
./g watch atx
```

The ↻ Re-scan button in graph.html calls POST `/rescan`, triggers `analyze.php`, and reloads the page.
Selected function and filter query are preserved across re-scans via `sessionStorage`.

### Auto-reload (optional)
```bash
npm install -g live-server
live-server ./output-atx2026 --open=graph.html
```

## Detected Layers

| Layer | Source | Color |
|---|---|---|
| Route | `routes/*.php` | Green |
| Controller | `Http/Controllers/` | Blue |
| Service | `Services/` | Orange |
| Repository | `Repositories/` | Pink |
| Model | `Models/` | Purple |
| Policy | `Policies/` | Cyan |
| Middleware | `Http/Middleware/` | Stone |
| Command | `Console/Commands/` | Amber |
| Notification | `Notifications/` | Indigo |
| JS | `resources/` JS/Vue/JSX/TS files | Lime green |
| External | Referenced classes / unmatched JS URLs | Gray |

## analyze.php — raw CLI

```
php analyze.php --path=<dir> [options]

  --path=<dir>         Laravel project root (required)
  --output=<dir>       Output directory (default: ./output)
  --include-facades    Include DB, Auth, Gate, Cache… as graph nodes
  --include-js         Force-enable JS frontend analysis
  --no-js              Disable JS frontend analysis
  --help               Show usage
```
