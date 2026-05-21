<?php
/**
 * PHP built-in server router for php-graph-tool.
 * Start with: ./serve.sh <project>
 */

$projectPath = getenv('PHP_PROJECT_PATH') ?: '';
$outputPath  = getenv('PHP_OUTPUT_PATH')  ?: '';
$scriptDir   = getenv('PHP_SCRIPT_DIR')   ?: __DIR__;

$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

// ─── POST /rescan — trigger PHP analysis ─────────────────────────────────────
if ($uri === '/rescan' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$projectPath || !$outputPath) {
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Server not configured. Start with ./serve.sh <project>']);
        exit;
    }

    $analyzeScript = $scriptDir . '/analyze.php';
    $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = proc_open(
        ['php', $analyzeScript, '--path=' . $projectPath, '--output=' . $outputPath],
        $descriptors,
        $pipes
    );

    $output = '';
    $success = false;
    if (is_resource($proc)) {
        $output  = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code    = proc_close($proc);
        $success = ($code === 0);
    } else {
        $output = 'Failed to start analyze.php process.';
    }

    header('Content-Type: application/json');
    echo json_encode(['success' => $success, 'message' => $output]);
    exit;
}

// ─── GET (any path) — serve graph.html ───────────────────────────────────────
$graphFile = rtrim($outputPath, '/') . '/graph.html';

if (!file_exists($graphFile)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "graph.html not found at: $graphFile\n\n";
    echo "Run ./run.sh <project> first to generate the graph, then ./serve.sh <project> to start the server.\n";
    exit;
}

header('Content-Type: text/html; charset=utf-8');
readfile($graphFile);
