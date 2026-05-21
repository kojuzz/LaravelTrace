<?php

namespace GraphTool;

/**
 * Scans JS/Vue/JSX/TS/TSX files for HTTP calls and maps them to Route nodes.
 *
 * Supported patterns:
 *   - jQuery  $.ajax({ url: '/path', method: 'POST' })
 *   - fetch() fetch('/path', { method: 'POST' })
 *   - Axios   axios.get('/path')  axios.post('/path', data)
 *   - Inertia router.post(route('name'))  router.get('/path')
 *   - Inertia useForm form.post(route('name'))  form.put(route('name'))
 *
 * Supported frameworks: plain jQuery/ES modules, Vue 3 SFCs, React JSX, TypeScript.
 */
class JsCallScanner
{
    /** @var array<string, array> */
    public array $jsNodes = [];
    /** @var array<string, array> */
    public array $jsEdges = [];

    private string $projectPath;
    /** @var array<string, array>  routeId => routeNode (with 'label' like "POST /api/path") */
    private array $routeNodes;
    /** @var array<string, string>  'route.name' => routeNodeId */
    private array $namedRoutes;

    /** Directories to scan, relative to project root */
    private const SCAN_DIRS = [
        'resources/assets/internal-js',
        'resources/assets/js',
        'resources/js',
    ];

    private const EXTENSIONS = ['js', 'vue', 'jsx', 'ts', 'tsx'];

    public function __construct(string $projectPath, array $routeNodes, array $namedRoutes = [])
    {
        $this->projectPath = $projectPath;
        $this->routeNodes  = $routeNodes;
        $this->namedRoutes = $namedRoutes;
    }

    public function scan(): void
    {
        foreach (self::SCAN_DIRS as $relDir) {
            $absDir = $this->projectPath . '/' . $relDir;
            if (!is_dir($absDir)) continue;

            $iter = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($absDir));
            foreach ($iter as $file) {
                if (!($file instanceof \SplFileInfo)) continue;
                $ext = strtolower($file->getExtension());
                if (!in_array($ext, self::EXTENSIONS, true)) continue;
                $this->scanFile($file->getPathname());
            }
        }
    }

    // ─── File scanning ────────────────────────────────────────────────────────

    private function scanFile(string $filePath): void
    {
        $content = file_get_contents($filePath);
        if ($content === false) return;

        $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));

        // Vue SFC: extract <script> / <script setup> block
        if ($ext === 'vue') {
            if (!preg_match('/<script[^>]*>([\s\S]*?)<\/script>/i', $content, $sm)) return;
            $scriptContent = $sm[1];
        } else {
            $scriptContent = $content;
        }

        $filename = pathinfo($filePath, PATHINFO_FILENAME);
        $lines    = explode("\n", $scriptContent);
        $nLines   = count($lines);

        // ── Import parsing ────────────────────────────────────────────────────
        $parsed       = $this->parseImports($scriptContent);
        $importMap    = $parsed['importMap'];  // [localName => 'JS::file::fn']
        $nsMap        = $parsed['nsMap'];      // [alias => 'JS::file']
        $importPattern = !empty($importMap)
            ? '/\b(' . implode('|', array_map('preg_quote', array_keys($importMap))) . ')\s*\(/'
            : null;

        $currentFn  = '(module)';
        $braceDepth = 0;
        // Stack entries: [fnName, depthAtDeclaration]
        $fnStack = [];

        for ($i = 0; $i < $nLines; $i++) {
            $line = $lines[$i];

            // ── Function context tracking ──────────────────────────────────
            // Detect function declarations (before updating depth)
            if (preg_match('/(?:async\s+)?function\s+(\w+)\s*\(/', $line, $fm)) {
                $fnStack[] = [$fm[1], $braceDepth];
                $currentFn  = $fm[1];
            } elseif (preg_match('/(?:const|let|var)\s+(\w+)\s*=\s*(?:async\s*)?(?:function|\()/', $line, $fm)) {
                $fnStack[] = [$fm[1], $braceDepth];
                $currentFn  = $fm[1];
            } elseif (preg_match('/^\s{0,4}(\w+)\s*(?::\s*(?:async\s+)?function|\s*\([\s\S]*?\)\s*(?:=>|\{))/', $line, $fm)
                && !in_array($fm[1], ['if', 'for', 'while', 'switch', 'catch', 'return'], true)
            ) {
                $fnStack[] = [$fm[1], $braceDepth];
                $currentFn  = $fm[1];
            }

            // Update brace depth
            $braceDepth += substr_count($line, '{') - substr_count($line, '}');

            // Pop function contexts that have closed
            while (!empty($fnStack) && $braceDepth <= end($fnStack)[1]) {
                array_pop($fnStack);
                $currentFn = empty($fnStack) ? '(module)' : end($fnStack)[0];
            }

            // ── HTTP call extraction ───────────────────────────────────────
            $calls = $this->extractCalls($line, $lines, $i, $nLines);
            foreach ($calls as $call) {
                $this->recordCall($filename, $currentFn, $call['method'], $call['url'], $call['urlType']);
            }

            // ── JS function call extraction (import dependencies) ──────────
            if ($importPattern !== null && preg_match_all($importPattern, $line, $fc)) {
                foreach ($fc[1] as $calledName) {
                    $this->recordFnCall($filename, $currentFn, $importMap[$calledName], $calledName);
                }
            }
            foreach ($nsMap as $alias => $targetFile) {
                if (preg_match_all('/\b' . preg_quote($alias, '/') . '\.(\w+)\s*\(/', $line, $nc)) {
                    foreach ($nc[1] as $methodName) {
                        if (in_array($methodName, ['length', 'prototype', 'constructor'], true)) continue;
                        $this->recordFnCall($filename, $currentFn, $targetFile . '::' . $methodName, $alias . '.' . $methodName);
                    }
                }
            }
        }
    }

    // ─── Pattern extraction ───────────────────────────────────────────────────

    /**
     * @return array<array{method: string, url: string, urlType: string}>
     */
    private function extractCalls(string $line, array $lines, int $idx, int $nLines): array
    {
        $calls = [];

        // ── Pattern 1: jQuery $.ajax({ url: '...', method/type: '...' })
        // Also handles url: `template` patterns
        if (preg_match('/\burl\s*:\s*([\'"`])(.+?)\1/', $line, $m)) {
            // Skip if this looks like a Cytoscape/CSS url (common false positive)
            if (!preg_match('/background|content|src\s*=/', $line)) {
                $httpMethod = 'GET';
                $start = max(0, $idx - 5);
                $end   = min($nLines - 1, $idx + 5);
                for ($j = $start; $j <= $end; $j++) {
                    if (preg_match('/\b(?:method|type)\s*:\s*[\'"](\w+)[\'"]/i', $lines[$j], $mm)) {
                        $httpMethod = strtoupper($mm[1]);
                        break;
                    }
                }
                $calls[] = [
                    'method'  => $httpMethod,
                    'url'     => $m[2],
                    'urlType' => $m[1] === '`' ? 'template' : 'literal',
                ];
            }
        }

        // ── Pattern 2: fetch('url') or fetch(`url`)
        if (preg_match('/\bfetch\s*\(\s*([\'"`])(.+?)\1/', $line, $m)) {
            $httpMethod = 'GET';
            $end = min($nLines - 1, $idx + 5);
            for ($j = $idx; $j <= $end; $j++) {
                if (preg_match('/\bmethod\s*:\s*[\'"](\w+)[\'"]/i', $lines[$j], $mm)) {
                    $httpMethod = strtoupper($mm[1]);
                    break;
                }
            }
            $calls[] = [
                'method'  => $httpMethod,
                'url'     => $m[2],
                'urlType' => $m[1] === '`' ? 'template' : 'literal',
            ];
        }

        // ── Pattern 3: axios.get/post/put/delete/patch('url')
        if (preg_match('/\baxios\.(get|post|put|delete|patch)\s*\(\s*([\'"`])(.+?)\2/', $line, $m)) {
            $calls[] = [
                'method'  => strtoupper($m[1]),
                'url'     => $m[3],
                'urlType' => $m[2] === '`' ? 'template' : 'literal',
            ];
        }

        // ── Pattern 4: Inertia router.verb(route('name')) — named route
        if (preg_match('/\brouter\.(get|post|put|delete|patch)\s*\(\s*route\s*\([\'"]([^\'"]+)[\'"]\)/', $line, $m)) {
            $calls[] = [
                'method'  => strtoupper($m[1]),
                'url'     => 'route:' . $m[2],
                'urlType' => 'named',
            ];
        }
        // ── Pattern 4b: Inertia router.verb('/direct/path')
        elseif (preg_match('/\brouter\.(get|post|put|delete|patch)\s*\(\s*([\'"`])(.+?)\2/', $line, $m)) {
            $calls[] = [
                'method'  => strtoupper($m[1]),
                'url'     => $m[3],
                'urlType' => $m[2] === '`' ? 'template' : 'literal',
            ];
        }

        // ── Pattern 5: Inertia useForm — form.post/put/delete(route('name'))
        // Only when NOT already matched as router.*
        if (!str_contains($line, 'router.') && preg_match('/\b\w+\.(post|put|delete|get)\s*\(\s*route\s*\([\'"]([^\'"]+)[\'"]\)/', $line, $m)) {
            $calls[] = [
                'method'  => strtoupper($m[1]),
                'url'     => 'route:' . $m[2],
                'urlType' => 'named',
            ];
        }

        return $calls;
    }

    // ─── Node/edge recording ──────────────────────────────────────────────────

    private function recordCall(string $filename, string $fnName, string $httpMethod, string $url, string $urlType): void
    {
        $nodeId = 'JS::' . $filename . '::' . $fnName;
        $label  = $fnName === '(module)' ? $filename : $fnName;

        // Register JS node (deduplicated)
        if (!isset($this->jsNodes[$nodeId])) {
            $this->jsNodes[$nodeId] = [
                'id'    => $nodeId,
                'label' => $label,
                'class' => $filename,
                'layer' => 'JS',
            ];
        }

        // Resolve route target
        $routeTarget = null;
        $urlNorm     = $url;

        if ($urlType === 'named') {
            $routeName = substr($url, 6); // strip 'route:' prefix
            $routeTarget = $this->namedRoutes[$routeName] ?? null;
        } else {
            // Normalize template literal vars: ${expr} → {param}
            $urlNorm = preg_replace('/\$\{[^}]+\}/', '{param}', $url);
            // Strip query string
            $urlNorm = preg_replace('/\?.*$/', '', $urlNorm);
            // Strip leading slash
            $urlNorm = ltrim($urlNorm, '/');
            $routeTarget = $this->matchRoute($httpMethod, $urlNorm);
        }

        if ($routeTarget === null) {
            // Fallback: External node for unresolved calls
            $extLabel = $httpMethod . ' ' . $urlNorm;
            $extId    = 'External::unresolved::' . preg_replace('/[^a-zA-Z0-9_\-]/', '_', substr($extLabel, 0, 60));
            if (!isset($this->jsNodes[$extId])) {
                $this->jsNodes[$extId] = [
                    'id'    => $extId,
                    'label' => $extLabel,
                    'class' => 'Unresolved',
                    'layer' => 'External',
                ];
            }
            $routeTarget = $extId;
        }

        // Register edge (deduplicated by node pair; increment weight for repeated calls)
        $edgeKey = $nodeId . '→' . $routeTarget;
        if (isset($this->jsEdges[$edgeKey])) {
            $this->jsEdges[$edgeKey]['weight']++;
        } else {
            $this->jsEdges[$edgeKey] = [
                'source' => $nodeId,
                'target' => $routeTarget,
                'label'  => $httpMethod . ' ' . ($urlType === 'named' ? ltrim($urlNorm, '/') : $urlNorm),
                'type'   => 'js-call',
                'weight' => 1,
            ];
        }
    }

    // ─── Route matching ───────────────────────────────────────────────────────

    /**
     * Match a normalized URL against Route nodes.
     * Returns route node ID, or null if no adequate match found.
     *
     * Strategy:
     *   1. Exact match after normalizing both URL and route path ({param} placeholders).
     *   2. Best-prefix match (at least 2 leading segments must match).
     */
    private function matchRoute(string $httpMethod, string $urlNorm): ?string
    {
        // Normalize the incoming URL: collapse all {…} variants to {p}
        $urlNormStr = preg_replace('/\{[^}]+\}/', '{p}', $urlNorm);

        $bestMatch = null;
        $bestScore = 0;

        foreach ($this->routeNodes as $routeId => $routeNode) {
            $label = $routeNode['label']; // e.g. "POST /api/modules/get-data/{id}/{type}/{record}"
            if (!preg_match('/^([A-Z]+)\s+\/(.*)$/', $label, $lm)) continue;

            $routeMethod = $lm[1];
            $routePath   = $lm[2];

            // Method must match (ignore ANY)
            if ($routeMethod !== $httpMethod && $routeMethod !== 'ANY') continue;

            // Normalize route path: {param}, {param?} → {p}
            $routeNormStr = ltrim(preg_replace('/\{[^}?]+\??\}/', '{p}', $routePath), '/');

            // ── Exact match ────────────────────────────────────────────────
            if ($routeNormStr === $urlNormStr) {
                return $routeId;
            }

            // ── Prefix / segment match ─────────────────────────────────────
            $urlSegs   = array_values(array_filter(explode('/', $urlNormStr)));
            $routeSegs = array_values(array_filter(explode('/', $routeNormStr)));

            $score  = 0;
            $minLen = min(count($urlSegs), count($routeSegs));

            for ($i = 0; $i < $minLen; $i++) {
                $us = preg_replace('/\{[^}]+\}/', '{p}', $urlSegs[$i]);
                $rs = $routeSegs[$i];
                if ($us === $rs) {
                    $score++;
                } else {
                    break;
                }
            }

            // Score must account for at least half the URL's segments
            $threshold = max(2, (int) ceil(count($urlSegs) / 2));
            if ($score >= $threshold && $score > $bestScore) {
                $bestScore = $score;
                $bestMatch = $routeId;
            }
        }

        return $bestMatch;
    }

    // ─── Import parsing ───────────────────────────────────────────────────────

    /**
     * Parse ES6 import declarations and return two maps:
     *   importMap: [localName => 'JS::file::exportedName']  (named + default imports)
     *   nsMap:     [alias     => 'JS::file']                (namespace: import * as X)
     *
     * Only LOCAL imports (path starts with ./ ../ or @/) are tracked.
     * npm packages (e.g. 'vue', 'axios') are ignored.
     *
     * @return array{importMap: array<string,string>, nsMap: array<string,string>}
     */
    private function parseImports(string $content): array
    {
        $importMap = [];
        $nsMap     = [];

        $isLocal = static fn(string $p): bool =>
            str_starts_with($p, './') || str_starts_with($p, '../') || str_starts_with($p, '@/');

        $resolveFile = static function (string $path): string {
            $base = basename($path);
            foreach (['.js', '.vue', '.ts', '.jsx', '.tsx'] as $ext) {
                if (str_ends_with($base, $ext)) {
                    return substr($base, 0, -strlen($ext));
                }
            }
            return $base;
        };

        // ── Pattern 1: import { foo, bar as baz } from './path'
        preg_match_all(
            '/import\s*\{([^}]+)\}\s*from\s*[\'"]([^\'"]+)[\'"]/',
            $content, $ms, PREG_SET_ORDER
        );
        foreach ($ms as $m) {
            if (!$isLocal($m[2])) continue;
            $file       = $resolveFile($m[2]);
            $specifiers = preg_split('/\s*,\s*/', trim($m[1]));
            foreach ($specifiers as $spec) {
                $spec = trim($spec);
                if ($spec === '') continue;
                if (preg_match('/(\w+)\s+as\s+(\w+)/', $spec, $as)) {
                    // import { original as alias } → alias maps to original
                    $importMap[$as[2]] = "JS::{$file}::{$as[1]}";
                } else {
                    $importMap[$spec] = "JS::{$file}::{$spec}";
                }
            }
        }

        // ── Pattern 2: import * as X from './path'
        preg_match_all(
            '/import\s*\*\s*as\s+(\w+)\s+from\s*[\'"]([^\'"]+)[\'"]/',
            $content, $ms, PREG_SET_ORDER
        );
        foreach ($ms as $m) {
            if (!$isLocal($m[2])) continue;
            $nsMap[$m[1]] = 'JS::' . $resolveFile($m[2]);
        }

        // ── Pattern 3: import DefaultName from './path'  (no braces, no *)
        preg_match_all(
            '/import\s+([A-Za-z_$][\w$]*)\s+from\s*[\'"]([^\'"]+)[\'"]/',
            $content, $ms, PREG_SET_ORDER
        );
        foreach ($ms as $m) {
            if (!$isLocal($m[2])) continue;
            // Only if not already captured as named import
            if (!isset($importMap[$m[1]])) {
                $importMap[$m[1]] = 'JS::' . $resolveFile($m[2]) . '::(default)';
            }
        }

        return ['importMap' => $importMap, 'nsMap' => $nsMap];
    }

    // ─── JS→JS function call recording ───────────────────────────────────────

    /**
     * Record a JS→JS import-based function call edge.
     * Creates source/target nodes if they don't exist yet.
     */
    private function recordFnCall(string $filename, string $fnName, string $targetNodeId, string $label): void
    {
        $srcNodeId = 'JS::' . $filename . '::' . $fnName;

        if (!isset($this->jsNodes[$srcNodeId])) {
            $this->jsNodes[$srcNodeId] = [
                'id'    => $srcNodeId,
                'label' => $fnName === '(module)' ? $filename : $fnName,
                'class' => $filename,
                'layer' => 'JS',
            ];
        }

        // Target node may not yet exist if it has no HTTP calls of its own
        if (!isset($this->jsNodes[$targetNodeId])) {
            $parts = explode('::', $targetNodeId);
            $this->jsNodes[$targetNodeId] = [
                'id'    => $targetNodeId,
                'label' => isset($parts[2]) ? $parts[2] : $targetNodeId,
                'class' => $parts[1] ?? '',
                'layer' => 'JS',
            ];
        }

        $edgeKey = $srcNodeId . '→' . $targetNodeId;
        if (isset($this->jsEdges[$edgeKey])) {
            $this->jsEdges[$edgeKey]['weight']++;
        } else {
            $this->jsEdges[$edgeKey] = [
                'source' => $srcNodeId,
                'target' => $targetNodeId,
                'label'  => $label,
                'type'   => 'js-fn-call',
                'weight' => 1,
            ];
        }
    }
}
