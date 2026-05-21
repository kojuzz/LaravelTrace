#!/usr/bin/env php
<?php

require_once __DIR__ . '/vendor/autoload.php';

use PhpParser\ParserFactory;
use PhpParser\NodeTraverser;
use GraphTool\CallGraphVisitor;
use GraphTool\HtmlGenerator;
use GraphTool\JsCallScanner;

// ─── CLI Arguments ────────────────────────────────────────────────────────────
$options = getopt('', ['path:', 'output:', 'include-facades', 'include-js', 'no-js', 'help']);

if (isset($options['help']) || !isset($options['path'])) {
    echo <<<USAGE
PHP Call Graph Generator — Gephi CSV Exporter

Usage:
  php analyze.php --path=/path/to/laravel-project [options]

Options:
  --path=<dir>        Path to Laravel project root (required)
  --output=<dir>      Output directory (default: ./output)
  --include-facades   Include Laravel facades (DB, Auth, Gate…) as nodes
  --include-js        Force-enable JS frontend analysis
  --no-js             Disable JS frontend analysis
  --help              Show this help

Output files (in --output directory):
  class_nodes.csv     Class-level nodes  (Id, Label, Layer, Namespace)
  class_edges.csv     Class-level edges  (Source, Target, Type, Weight)
  method_nodes.csv    Method-level nodes (Id, Label, Class, Layer)  ← includes Route nodes
  method_edges.csv    Method-level edges (Source, Target, Type, Weight)

Example:
  php analyze.php --path=/projects/my-laravel-app --output=./output
  php analyze.php --path=/projects/my-laravel-app --output=./output --include-facades

USAGE;
    exit(0);
}

$projectPath    = rtrim($options['path'], '/');
$outputDir      = rtrim($options['output'] ?? './output', '/');
$includeFacades = isset($options['include-facades']);
$includeJs      = !isset($options['no-js'])
               && (isset($options['include-js']) || is_dir($projectPath . '/resources'));

if (!is_dir($projectPath)) {
    echo "Error: path '$projectPath' does not exist.\n";
    exit(1);
}

if (!is_dir($outputDir)) {
    mkdir($outputDir, 0755, true);
}

echo "Project : $projectPath\n";
echo "Output  : $outputDir\n";
echo "Facades : " . ($includeFacades ? 'included' : 'excluded') . "\n";
echo "JS scan : " . ($includeJs ? 'enabled' : 'disabled') . "\n\n";

// ─── PHP File Analysis ────────────────────────────────────────────────────────
$parser    = (new ParserFactory())->createForHostVersion();
$visitor   = new CallGraphVisitor($includeFacades);
$traverser = new NodeTraverser();
$traverser->addVisitor($visitor);

$appPath = $projectPath . '/app';
if (!is_dir($appPath)) {
    $appPath = $projectPath;
}

$files     = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($appPath));
$fileCount = 0;
$errors    = [];

foreach ($files as $file) {
    if (!($file instanceof SplFileInfo) || $file->getExtension() !== 'php') continue;

    $code = file_get_contents($file->getPathname());
    if ($code === false) continue;

    $visitor->setFilePath($file->getPathname());

    try {
        $ast = $parser->parse($code);
        if ($ast !== null) {
            $traverser->traverse($ast);
        }
    } catch (\PhpParser\Error $e) {
        $errors[] = $file->getPathname() . ': ' . $e->getMessage();
    }

    $fileCount++;
}

echo "PHP files parsed : $fileCount\n";

if ($errors) {
    echo "Parse errors     : " . count($errors) . "\n";
    foreach ($errors as $err) {
        echo "  - $err\n";
    }
}

// ─── Route Analysis ───────────────────────────────────────────────────────────
$routeNodes  = [];
$routeEdges  = [];
$namedRoutes = [];  // 'route.name' => $routeId
$routeCount  = 0;

$routesPath = $projectPath . '/routes';
if (is_dir($routesPath)) {
    foreach (glob($routesPath . '/*.php') ?: [] as $routeFile) {
        $routeFileName = basename($routeFile, '.php');

        $portal = match (true) {
            str_contains($routeFileName, 'parent') => 'PARENT',
            str_contains($routeFileName, 'child')  => 'CHILD',
            str_contains($routeFileName, 'admin')  => 'ADMIN',
            str_contains($routeFileName, 'api')    => 'API',
            str_contains($routeFileName, 'auth')   => 'AUTH',
            default                                => strtoupper($routeFileName),
        };

        // Laravel automatically prefixes api.php routes with "api/"
        $implicitPrefix = ($routeFileName === 'api') ? 'api' : '';

        $content = file_get_contents($routeFile);
        if ($content === false) continue;

        // ── Build a map of group prefix ranges ──────────────────────────────
        // Finds Route::group(['prefix'=>'xxx'], function() { ... }) blocks and
        // records [prefix, start_offset, end_offset] so we can prepend prefixes.
        $groupRanges = [];
        $gpat = '/Route::group\s*\(\s*\[[^\]]*[\'"]prefix[\'"]\s*=>\s*[\'"]([^\'"]+)[\'"]/i';
        if (preg_match_all($gpat, $content, $gm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($gm as $g) {
                $pfx      = trim($g[1][0], '/');
                $searchFrom = $g[0][1] + strlen($g[0][0]);
                // Find the opening { of the closure
                $bracePos = strpos($content, '{', $searchFrom);
                if ($bracePos === false) continue;
                // Walk to the matching closing }
                $depth = 1;
                $pos   = $bracePos + 1;
                $len   = strlen($content);
                while ($pos < $len && $depth > 0) {
                    if ($content[$pos] === '{') $depth++;
                    elseif ($content[$pos] === '}') $depth--;
                    $pos++;
                }
                $groupRanges[] = ['prefix' => $pfx, 'start' => $bracePos, 'end' => $pos];
            }
        }

        // For a match offset, build the full path prefix from all enclosing groups.
        $getPrefixAt = function (int $offset) use ($groupRanges): string {
            $parts = [];
            foreach ($groupRanges as $g) {
                if ($offset > $g['start'] && $offset < $g['end']) {
                    $parts[] = $g['prefix'];
                }
            }
            // Sort outer→inner is already in declaration order for non-nested;
            // for nested groups the order is preserved, which is correct.
            return implode('/', $parts);
        };

        // Match: Route::get('path', [Controller::class, 'method'])
        $patternA = '/Route::(get|post|put|patch|delete|any)\s*\(\s*[\'"]([^\'"]+)[\'"]\s*,\s*\[(\w+)::class\s*,\s*[\'"](\w+)[\'"]\s*\]/i';
        // Match: Route::get('path', $var.'\Controller@method') or Route::get('path','Ns\Controller@method')
        $patternB = '/Route::(get|post|put|patch|delete|any)\s*\(\s*[\'"]([^\'"]+)[\'"]\s*,[^)]*[\\\\](\w+)@(\w+)/i';

        foreach ([$patternA, $patternB] as $pattern) {
        preg_match_all($pattern, $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        foreach ($matches as $m) {
            $httpMethod       = strtoupper($m[1][0]);
            $path             = $m[2][0];
            $controllerShort  = $m[3][0];
            $controllerMethod = $m[4][0];
            $matchOffset      = $m[0][1];
            $matchEnd         = $matchOffset + strlen($m[0][0]);

            // Build full path including implicit file prefix + group prefixes
            $groupPrefix = $getPrefixAt($matchOffset);
            $relPath     = $groupPrefix !== '' ? $groupPrefix . '/' . ltrim($path, '/') : ltrim($path, '/');
            $fullPath    = $implicitPrefix !== '' ? $implicitPrefix . '/' . $relPath : $relPath;

            // Build a clean route ID
            $cleanPath = preg_replace('/[{}]/', '', $fullPath);
            $cleanPath = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $cleanPath);
            $cleanPath = trim($cleanPath, '_');
            $routeId   = "{$portal}_{$httpMethod}_{$cleanPath}";

            $routeNodes[$routeId] = [
                'id'    => $routeId,
                'label' => "{$httpMethod} /{$fullPath}",
                'class' => '',
                'layer' => 'Route',
            ];

            $target  = "{$controllerShort}::{$controllerMethod}";
            $edgeKey = "{$routeId}→{$target}";
            $routeEdges[$edgeKey] = [
                'source' => $routeId,
                'target' => $target,
                'label'  => $controllerMethod,
                'type'   => 'Directed',
                'weight' => 1,
            ];

            // Capture ->name('route.name') if present within 300 chars after the match
            $lookAhead = substr($content, $matchEnd, 300);
            if (preg_match('/->name\s*\([\'"]([^\'"]+)[\'"]\)/', $lookAhead, $nm)) {
                $namedRoutes[$nm[1]] = $routeId;
            }

            $routeCount++;
        }
        } // end foreach patterns
    }
}

echo "Routes parsed    : $routeCount\n";
echo "Named routes     : " . count($namedRoutes) . "\n\n";

// ─── Export CSV ───────────────────────────────────────────────────────────────
function writeCsv(string $filePath, array $headers, array $rows): int
{
    $fp = fopen($filePath, 'w');
    if ($fp === false) {
        echo "Error: cannot write to $filePath\n";
        return 0;
    }
    fputcsv($fp, $headers);
    foreach ($rows as $row) {
        fputcsv($fp, array_values($row));
    }
    fclose($fp);
    return count($rows);
}

// ─── JS Frontend Analysis ────────────────────────────────────────────────────
$jsNodes = [];
$jsEdges = [];

if ($includeJs) {
    $jsScanner = new JsCallScanner($projectPath, $routeNodes, $namedRoutes);
    $jsScanner->scan();
    $jsNodes = $jsScanner->jsNodes;
    $jsEdges = $jsScanner->jsEdges;
    echo "JS call nodes    : " . count($jsNodes) . "\n";
    echo "JS call edges    : " . count($jsEdges) . "\n\n";
}

$methodNodes = array_merge($visitor->methodNodes, $routeNodes, $jsNodes);
$methodEdges = array_merge($visitor->methodEdges, $routeEdges, $jsEdges);

$cn = writeCsv("$outputDir/class_nodes.csv",  ['Id', 'Label', 'Layer', 'Namespace'],      $visitor->classNodes);
$ce = writeCsv("$outputDir/class_edges.csv",  ['Source', 'Target', 'Label', 'Type', 'Weight'],  $visitor->classEdges);
$mn = writeCsv("$outputDir/method_nodes.csv", ['Id', 'Label', 'Class', 'Layer'],                   $methodNodes);
$me = writeCsv("$outputDir/method_edges.csv", ['Source', 'Target', 'Label', 'Type', 'Weight'],  $methodEdges);

echo "Saved to: $outputDir\n";
echo "  class_nodes.csv  : $cn nodes\n";
echo "  class_edges.csv  : $ce edges\n";
echo "  method_nodes.csv : $mn nodes\n";
echo "  method_edges.csv : $me edges\n";

$html = HtmlGenerator::generate($projectPath, $visitor->classNodes, $visitor->classEdges, $methodNodes, $methodEdges);
file_put_contents("$outputDir/graph.html", $html);
echo "  graph.html       : generated\n";
