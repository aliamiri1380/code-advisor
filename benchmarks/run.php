<?php

use CodeAdvisor\Review\GitRepository;
use CodeAdvisor\Review\IndexStore;
use CodeAdvisor\Review\OpenAiReviewer;
use CodeAdvisor\Review\ReviewEngine;
use CodeAdvisor\Review\ReviewPrompt;
use CodeAdvisor\Review\ReviewText;

require __DIR__.'/../vendor/autoload.php';

if (count($argv) < 5 || count($argv) > 6 || ! ReviewText::sha($argv[2]) || ! ReviewText::sha($argv[3])) {
    fwrite(STDERR, "Usage: php benchmarks/run.php <git-directory> <base-sha> <head-sha> <context-budget> [history.json]\n");
    exit(2);
}
[, $path, $base, $head, $budget] = $argv;
$history = [];
$historyDigest = null;
if (isset($argv[5])) {
    $file = $argv[5];
    $json = is_file($file) && is_readable($file) ? file_get_contents($file) : false;
    $entries = $json === false ? null : json_decode($json);
    if (! is_array($entries) || array_filter($entries, fn ($entry) => ! is_string($entry->path ?? null)
        || ! is_string($entry->title ?? null) || ! is_string($entry->description ?? null))) {
        fwrite(STDERR, "History must be a JSON array of entries with string path, title, and description fields.\n");
        exit(2);
    }
    $fields = array_fill_keys(['path', 'title', 'description', 'reference'], true);
    $history = array_map(fn ($entry) => array_intersect_key((array) $entry, $fields), $entries);
    $historyDigest = hash('sha256', $json);
}
if (! ($key = getenv('CODEADVISOR_AI_KEY')) || ! ($model = getenv('CODEADVISOR_AI_MODEL'))) {
    fwrite(STDERR, "Set CODEADVISOR_AI_KEY and CODEADVISOR_AI_MODEL to run the benchmark.\n");
    exit(2);
}
$git = new GitRepository($path);
$baseUrl = rtrim(getenv('CODEADVISOR_AI_BASE_URL') ?: 'https://api.openai.com/v1', '/');
$provider = new OpenAiReviewer($baseUrl, $model, $key,
    timeout: 170, inputPrice: (float) getenv('CODEADVISOR_AI_INPUT_USD_PER_MILLION'), outputPrice: (float) getenv('CODEADVISOR_AI_OUTPUT_USD_PER_MILLION'));
$index = new IndexStore(new PDO('sqlite::memory:'), 'benchmark');
$index->initialize();
$started = hrtime(true);
$engine = new ReviewEngine($provider, $index);
$progress = [];
do {
    $result = $engine->review($git, $base, $head, security: true, contextBudget: (int) $budget, history: $history, pinnedBase: true, progress: $progress);
} while ($progress['pending']);
$result['elapsed_ms'] = (int) ((hrtime(true) - $started) / 1e6);
$result['benchmark'] = [
    'model' => $model, 'endpoint_sha256' => hash('sha256', $baseUrl), 'context_budget' => (int) $budget,
    'temperature' => 0, 'completion_limit' => ReviewPrompt::MAX_OUTPUT_TOKENS, 'history_sha256' => $historyDigest,
];
echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
exit(in_array($result['stages']['ai'], ['completed', 'partial'], true) ? 0 : 1);
