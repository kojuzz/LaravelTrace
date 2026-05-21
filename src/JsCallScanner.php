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
}
