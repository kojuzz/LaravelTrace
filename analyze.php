#!/usr/bin/env php
<?php

require_once __DIR__ . '/vendor/autoload.php';

use PhpParser\ParserFactory;
use PhpParser\NodeTraverser;
use GraphTool\CallGraphVisitor;
use GraphTool\HtmlGenerator;

// ─── CLI Arguments ────────────────────────────────────────────────────────────
$options = getopt('', ['path:', 'output:', 'include-facades', 'help']);

if (isset($options['help']) || !isset($options['path'])) {
    echo <<<USAGE
PHP Call Graph Generator — Gephi CSV Exporter

Usage:
  php analyze.php --path=/path/to/laravel-project [options]

Options:
  --path=<dir>        Path to Laravel project root (required)
  --output=<dir>      Output directory (default: ./output)
  --include-facades   Include Laravel facades (DB, Auth, Gate…) as nodes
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

if (!is_dir($projectPath)) {
    echo "Error: path '$projectPath' does not exist.\n";
    exit(1);
}

if (!is_dir($outputDir)) {
    mkdir($outputDir, 0755, true);
}

echo "Project : $projectPath\n";
echo "Output  : $outputDir\n";
echo "Facades : " . ($includeFacades ? 'included' : 'excluded') . "\n\n";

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
$routeNodes = [];
$routeEdges = [];
$routeCount = 0;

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

        $content = file_get_contents($routeFile);
        if ($content === false) continue;

        // Match: Route::get('path', [Controller::class, 'method'])
        $pattern = '/Route::(get|post|put|patch|delete|any)\s*\(\s*[\'"]([^\'"]+)[\'"]\s*,\s*\[(\w+)::class\s*,\s*[\'"](\w+)[\'"]\s*\]/i';
        preg_match_all($pattern, $content, $matches, PREG_SET_ORDER);

        foreach ($matches as $m) {
            $httpMethod       = strtoupper($m[1]);
            $path             = $m[2];
            $controllerShort  = $m[3];
            $controllerMethod = $m[4];

            // Build a clean route ID
            $cleanPath = preg_replace('/[{}]/', '', $path);          // remove {param}
            $cleanPath = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $cleanPath); // safe chars
            $cleanPath = trim($cleanPath, '_');
            $routeId   = "{$portal}_{$httpMethod}_{$cleanPath}";

            $routeNodes[$routeId] = [
                'id'    => $routeId,
                'label' => "{$httpMethod} /{$path}",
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

            $routeCount++;
        }
    }
}

echo "Routes parsed    : $routeCount\n\n";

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

$methodNodes = array_merge($visitor->methodNodes, $routeNodes);
$methodEdges = array_merge($visitor->methodEdges, $routeEdges);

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
