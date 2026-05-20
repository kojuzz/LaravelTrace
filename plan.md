# php-graph-tool — PHP Call Graph Generator

## Setup Location
`/Users/sawdaniel/workspace/tools/php-graph-tool/`

## Goal
Standalone tool (separate from any Laravel project) that:
- Accepts `--path=` to any Laravel project
- Uses nikic/php-parser for AST-based static analysis
- Exports 4 CSVs + 1 interactive HTML graph (no Gephi needed)
- Includes Route → Controller → Service → Repository → Model chain

---

## Files

| File | Purpose |
|---|---|
| `composer.json` | nikic/php-parser ^5.0 dependency |
| `analyze.php` | CLI entry point — parses project, exports CSVs + graph.html |
| `watch.sh` | File watcher — auto-regenerates on PHP file change |
| `src/CallGraphVisitor.php` | Core AST visitor — extracts nodes & edges |
| `src/HtmlGenerator.php` | Generates interactive Cytoscape.js HTML graph |

---

## Flow

```
PHP project files (app/, routes/)
        │
        ▼
  analyze.php
  ├─ RecursiveIteratorIterator scans app/**/*.php
  ├─ CallGraphVisitor (nikic/php-parser AST)
  │   ├─ Class nodes  → classNodes[]
  │   ├─ Method nodes → methodNodes[]
  │   └─ Call edges   → classEdges[], methodEdges[]
  ├─ Route parser (regex on routes/*.php)
  │   ├─ Route nodes  → routeNodes[]
  │   └─ Route edges  → routeEdges[]
  ├─ writeCsv() → class_nodes.csv, class_edges.csv
  │             → method_nodes.csv, method_edges.csv
  └─ HtmlGenerator::generate() → graph.html
```

---

## One-time Run

```bash
cd /Users/sawdaniel/workspace/tools/php-graph-tool

php analyze.php \
  --path=/path/to/laravel-project \
  --output=./output

# Then open
open ./output/graph.html
```

---

## Output Files (in `--output` dir)

| File | Columns | Contents |
|---|---|---|
| `class_nodes.csv` | Id, Label, Layer, Namespace | One row per class |
| `class_edges.csv` | Source, Target, Label, Type, Weight | Class-to-class call edges |
| `method_nodes.csv` | Id, Label, Class, Layer | One row per method + Route nodes |
| `method_edges.csv` | Source, Target, Label, Type, Weight | Method call edges + Route→Controller edges |
| `graph.html` | — | Interactive Cytoscape.js graph (self-contained) |

---

## graph.html Features

| Feature | How |
|---|---|
| Class View / Method View | Toggle button in top bar |
| Layer toggle | Click layer in left legend (hide/show) |
| Node click | Shows layer, id, neighbor count, connected nodes |
| Search | Type in search box — Esc to clear |
| Re-layout / Fit / Zoom | Buttons in top bar |

---

## Layer Values

| Layer | Detected from |
|---|---|
| `Route` | Parsed from `routes/*.php` |
| `Controller` | `Http/Controllers/` |
| `Service` | `Services/` |
| `Repository` | `Repositories/` |
| `Model` | `Models/` |
| `Policy` | `Policies/` |
| `Notification` | `Notifications/` |
| `Command` | `Console/Commands/` |
| `Middleware` | `Http/Middleware/` |
| `External` | Referenced classes not found in `app/` |

---

## How Analysis Works

### Property Resolution (two patterns handled)

**Pattern A — typed property (Services):**
```php
protected ChecklistAssignmentRepository $assignmentRepository;
```
→ `$this->assignmentRepository` → `ChecklistAssignmentRepository`

**Pattern B — untyped property + constructor injection (Controllers):**
```php
protected $checklist_assignment_service;

public function __construct(ChecklistAssignmentService $checklist_assignment_service) {
    $this->checklist_assignment_service = $checklist_assignment_service;
}
```
→ Visitor tracks constructor param type → body assignment → resolves property to class

### Edge Detection
- `$this->prop->method()` → resolve prop type → `CallerClass::callerMethod → CalleeClass::calleeMethod`
- `StaticClass::method()` → direct static call (facades skipped unless `--include-facades`)

### Route Nodes
Regex parses `routes/*.php` for `Route::verb('path', [Controller::class, 'method'])`:
- Node ID: `PARENT_GET_checklist-assignment` (portal prefix from filename)
- Edge: `PARENT_GET_checklist-assignment → ChecklistAssignmentController::getAllChecklistAssignments`

---

## Auto-watch (realtime update)

Requires fswatch: `/opt/homebrew/bin/fswatch` (already installed)

Run `watch.sh` in a terminal and keep it open. Every time a `.php` file in `app/` or `routes/` is saved, CSVs and `graph.html` are regenerated automatically. Reload the browser tab to see changes.

### All Projects

```bash
cd /Users/sawdaniel/workspace/tools/php-graph-tool

# ── atx-2026-regportal ────────────────────────────────────────────────────────
./watch.sh \
  --path=/Users/sawdaniel/workspace/employment/occamlab/projects/atx-2026-regportal \
  --output=./output-atx
```

### Optional: browser auto-reload

```bash
# Install once
npm install -g live-server

# Run alongside watch.sh (separate terminal)
live-server ./output-checklist --open=graph.html
# or
live-server ./output-atx --open=graph.html
```

---

## Browser Refresh Behavior

| Setup | When File Changes | Browser Action | Experience |
|---|---|---|---|
| **watch.sh alone** | `graph.html` regenerates in 0.5s | Manual F5 refresh needed | Watch terminal shows success, manually reload tab |
| **watch.sh + live-server** | `graph.html` regenerates → live-server detects change → sends signal | **Auto-refresh** (no action needed) | Watch terminal shows success, browser auto-reloads |

**Recommendation:**  
Use `live-server` for smooth development workflow — changes appear in browser automatically. Use `watch.sh` alone if you prefer manual control or can't run an extra terminal.

---

## CLI Reference

```
php analyze.php --path=<dir> [--output=<dir>] [--include-facades] [--help]

  --path=<dir>         Laravel project root (required)
  --output=<dir>       Output directory (default: ./output)
  --include-facades    Include DB, Auth, Gate, Cache… as graph nodes
  --help               Show usage
```
