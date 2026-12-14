<?php

namespace CodeAdvisor\Review;

final class ReviewIndex
{
    public const VERSION = '5';

    private const MAX_INDEX_BYTES = 48 * 1024 * 1024;

    private const MAX_INDEX_BLOBS = 8000;

    private const COMMON = ['return', 'class', 'function', 'const', 'public', 'private', 'protected', 'string', 'null', 'true', 'false',
        'diff', 'index', 'redacted', 'credential', 'import', 'export', 'from', 'this', 'with', 'type', 'async', 'await', 'throw', 'error', 'undefined'];

    private const CONCEPTS = [
        'access' => 'authorize|authentication|permission|session|login|identity|access|member|role|scope|tenant',
        'payments' => 'checkout|receipt|billing|invoice|charge|payment|price|money|tax|amount|refund|currency|subtotal',
        'persistence' => 'database|schema|migration|record|storage|query|constraint|transaction|foreign[ _-]?key|repository',
        'traffic' => 'route|endpoint|handler|request|response|http|payload|controller|client|contract|api',
        'timing' => 'timeout|delay|elapsed|schedule|backoff|countdown|expiry|expire|deadline|clock|duration',
        'memory' => 'cache|buffer|retain|evict|memory|memo|invalidate|reuse',
        'concurrency' => 'race|concurrent|atomic|lock|mutex|duplicate|parallel|retry|idempotent',
        'format' => 'encode|decode|serialize|parse|format|unicode|normalize|escaping|newline|character',
    ];

    public readonly array $head;

    public readonly array $base;

    private array $artifacts = [];

    private array $pathDomains = [];

    private int $cacheHits = 0;

    public function __construct(GitRepository $git, string $base, string $head, private readonly ?IndexStore $store)
    {
        $this->head = $store?->tree($git, $head) ?? $git->inventory($head);
        $this->base = $head === $base ? $this->head : ($store?->tree($git, $base) ?? $git->inventory($base));
    }

    public function prepare(GitRepository $git): void
    {
        $ids = [];
        foreach ($this->head['files'] as $file) {
            if ($file['bytes'] <= ContextBuilder::MAX_FILE_BYTES) {
                $ids[$file['blob']] = $file['bytes'];
            }
        }
        $this->artifacts = $this->store?->blobs(array_keys($ids)) ?? [];
        $this->cacheHits = count($this->artifacts);
        $misses = [];
        $bytes = 0;
        foreach (array_diff_key($ids, $this->artifacts) as $id => $size) {
            $bytes += $size;
            if ($bytes > self::MAX_INDEX_BYTES || count($misses) >= self::MAX_INDEX_BLOBS) {
                break;
            }
            $misses[] = $id;
        }
        foreach (array_chunk($misses, 32) as $batch) {
            $parsed = [];
            foreach ($git->blobs($batch) as $id => $source) {
                $parsed[$id] = self::artifact($source);
            }
            $this->store?->saveBlobs($parsed);
            $this->artifacts += $parsed;
        }
    }

    /** Paths whose indexed declarations include the symbol. */
    public function definitionPaths(string $symbol): array
    {
        $paths = [];
        foreach ($this->head['files'] as $path => $file) {
            if (in_array($symbol, $this->artifacts[$file['blob']]['declarations'] ?? [], true)) {
                $paths[] = (string) $path;
            }
        }

        return $paths;
    }

    public function stats(): array
    {
        $indexed = 0;
        foreach ($this->head['files'] as $file) {
            $indexed += isset($this->artifacts[$file['blob']]['words']) ? 1 : 0;
        }

        return ['indexed' => $indexed, 'index_omitted' => $this->head['count'] - $indexed, 'cache_hits' => $this->cacheHits];
    }

    public function candidates(GitRepository $git, string $head, array $query, array $changedPaths): array
    {
        $changedPaths = array_fill_keys($changedPaths, true);
        $dependencies = [];
        foreach ($changedPaths as $path => $_) {
            $dependencies += $this->dependencies((string) $path);
        }
        $frequency = [];
        foreach ($this->artifacts as $artifact) {
            foreach (array_intersect_key($artifact['words'] ?? [], $query['words']) as $term => $count) {
                $frequency[$term] = ($frequency[$term] ?? 0) + 1;
            }
        }
        // Exact-tree search also reaches consumers whose identifiers fell outside the cached word list.
        $exact = array_fill_keys($git->referencePaths($head, array_values($query['anchors'])), true);
        $pipelineMatches = array_fill_keys($git->referencePaths($head, array_values($query['pipeline_versions'])), true);
        $scores = [];
        $roles = [];
        foreach ($this->head['files'] as $path => $file) {
            $artifact = $this->artifacts[$file['blob']] ?? null;
            if (isset($changedPaths[$path]) || $file['bytes'] > ContextBuilder::MAX_FILE_BYTES
                || (! isset($artifact['words']) && ! isset($exact[$path]))) {
                continue;
            }
            $wordMatches = array_intersect_key($artifact['words'] ?? [], $query['words']);
            $anchors = array_intersect_key($wordMatches, $query['anchors']);
            $connected = isset($dependencies[$path]) || array_intersect_key($this->dependencies((string) $path), $changedPaths) !== [];
            $domain = array_intersect_key($query['domains'], $this->pathDomains[$path] ??= self::pathDomains([(string) $path]));
            $role = isset($pipelineMatches[$path]) && self::isPipeline((string) $path) ? 'pipeline' : self::contextRole((string) $path);
            $score = self::similarity($query['topics'], $artifact['topics'] ?? []);
            if ($anchors || isset($exact[$path])) {
                $score += 8 + 4 * count($anchors);
            }
            if ($connected) {
                $score += 18;
            }
            if ($domain) {
                $score += 3 * count($domain);
            }
            foreach ($wordMatches as $term => $count) {
                $score += (1 + log((count($this->artifacts) + 1) / (1 + $frequency[$term]))) * (isset($artifact['symbols'][$term]) ? 1.7 : 1);
            }
            if ($score > 0) {
                $scores[$path] = $score;
                if ($connected || $domain || $anchors || isset($exact[$path])) {
                    $roles[$path] = $role;
                }
            }
        }
        arsort($scores, SORT_NUMERIC);

        // Avoid filling the entire window with variants of the same caller or test.
        $ranked = array_keys($scores);
        $best = [];
        foreach ($ranked as $path) {
            if (isset($roles[$path])) {
                $best[$roles[$path]] ??= $path;
            }
        }
        $diverse = array_filter([$best['pipeline'] ?? null, $ranked[0] ?? null, $best['schema'] ?? null, $best['source'] ?? null,
            $best['test'] ?? null, $best['contract'] ?? null], fn ($path) => $path !== null);

        // Symbols cross files even when the callers use none of the changed file's vocabulary.
        $excluded = array_fill_keys(array_keys($changedPaths), true);
        $firstHop = $this->callers($git, $head, array_keys($changedPaths), $excluded, 5);
        $excluded += $firstHop;
        $secondHop = $firstHop === [] ? [] : $this->callers($git, $head, array_keys($firstHop), $excluded, 5);

        return array_map(strval(...), array_values(array_unique([
            ...$diverse, ...array_keys($firstHop), ...array_keys($secondHop), ...$ranked,
        ])));
    }

    /** Find unchanged files that reference a symbol defined in a directly related file. */
    public function callers(GitRepository $git, string $head, array $paths, array $exclude, int $limit = 12): array
    {
        $symbols = [];
        foreach (array_slice($paths, 0, 8) as $path) {
            $blob = $this->head['files'][$path]['blob'] ?? null;
            foreach ($this->artifacts[$blob]['declarations'] ?? [] as $name) {
                if (is_string($name) && strlen($name) >= 4 && ! in_array(strtolower($name), self::COMMON, true)) {
                    $symbols[$name] = true;
                }
            }
            if (count($symbols) >= 40) {
                break;
            }
        }
        if ($symbols === []) {
            return [];
        }
        $callers = [];
        foreach ($git->referencePaths($head, array_keys($symbols)) as $path) {
            if (! isset($exclude[$path])) {
                $callers[$path] = true;
            }
        }
        uksort($callers, fn (string $left, string $right): int => [self::callerRank($left), substr_count($left, '/'), strlen($left), $left]
            <=> [self::callerRank($right), substr_count($right, '/'), strlen($right), $right]);

        return array_slice($callers, 0, $limit, true);
    }

    private static function callerRank(string $path): int
    {
        if (preg_match('~(?:^|/)(?:vendor|node_modules|dist|build|coverage|generated)/|\.min\.~i', $path)) {
            return 9;
        }

        return match (self::contextRole($path)) {
            'source' => 0,
            'contract' => 1,
            'schema' => 2,
            'test' => 3,
            default => 4,
        };
    }

    public static function isPipeline(string $path): bool
    {
        return preg_match('~^(?:\.gitlab-ci\.ya?ml|(?:\.gitlab/ci|\.github/workflows)/.+\.ya?ml)$~i', $path) === 1;
    }

    private static function contextRole(string $path): string
    {
        return match (true) {
            (bool) preg_match('~(?:^|/)(?:tests?|__tests__|specs?)/|\.(?:test|spec)\.[^/]+$~i', $path) => 'test',
            (bool) preg_match('~(?:^|/)(?:migrations?|schema)(?:/|\.)|\.(?:sql|prisma)$~i', $path) => 'schema',
            (bool) preg_match('~(?:^|/)(?:contracts?|routes?|openapi|schemas)(?:/|\.)|\.(?:graphql|proto)$~i', $path) => 'contract',
            default => 'source',
        };
    }

    private static function pathDomains(array $paths): array
    {
        $domains = [];
        $generic = ['admin', 'action', 'controller', 'request', 'policy', 'route', 'migration', 'model', 'table', 'http',
            'database', 'schema', 'feature', 'test', 'unit', 'contract', 'create', 'update', 'delete', 'store', 'service', 'package'];
        $withoutExtensions = array_map(fn ($path) => preg_replace('~\.[^./]+$~', '', $path), $paths);
        $names = preg_replace('/[^A-Za-z]+/', ' ', implode(' ', $withoutExtensions));
        foreach (array_keys(self::words($names)) as $term) {
            if (preg_match('/[a-z]ies$/', $term)) {
                $term = substr($term, 0, -3).'y';
            } elseif (str_ends_with($term, 's') && ! str_ends_with($term, 'ss')) {
                $term = substr($term, 0, -1);
            }
            if (strlen($term) >= 4 && ! in_array($term, $generic, true)) {
                $domains[$term] = true;
            }
        }

        return $domains;
    }

    private function dependencies(string $path): array
    {
        $blob = $this->head['files'][$path]['blob'] ?? '';
        $paths = [];
        foreach ($this->artifacts[$blob]['imports'] ?? [] as $import) {
            $segments = [];
            foreach (explode('/', dirname($path).'/'.$import) as $segment) {
                if ($segment === '..') {
                    if ($segments === []) {
                        continue 2;
                    }
                    array_pop($segments);
                } elseif ($segment !== '.' && $segment !== '') {
                    $segments[] = $segment;
                }
            }
            $target = implode('/', $segments);
            foreach (['', '.ts', '.tsx', '.js', '.jsx', '.mjs', '/index.ts', '/index.tsx', '/index.js', '/index.jsx'] as $suffix) {
                if (isset($this->head['files'][$target.$suffix])) {
                    $paths[$target.$suffix] = true;
                    break;
                }
            }
        }

        return $paths;
    }

    public static function query(array $changed, array $candidates = []): array
    {
        $text = implode("\n", array_column($changed, 'diff'));
        $code = preg_replace('/^(?:diff --git |index |--- |\+\+\+ |@@ ).*$/m', '', $text);
        $investigation = implode("\n", [...array_column($candidates, 'evidence'), ...array_column($candidates, 'description')]);
        preg_match_all('/^[-+]([^+-].*)$/m', $code, $edits);
        $paths = array_column($changed, 'path');
        $names = implode("\n", array_map(fn ($path) => pathinfo($path, PATHINFO_FILENAME), $paths));
        $pipelineVersions = self::pipelineVersions($changed);
        $anchors = $pipelineVersions + self::anchors($names."\n".implode("\n", $edits[1])."\n".$investigation);
        $query = self::artifact(implode("\n", $paths)."\n".$code."\n".$investigation, 72);

        return [
            'words' => array_fill_keys(array_keys($anchors), 1) + ($query['words'] ?? []),
            'topics' => $query['topics'] ?? [],
            'anchors' => $anchors,
            'pipeline_versions' => $pipelineVersions,
            'domains' => self::pathDomains($paths),
        ];
    }

    private static function pipelineVersions(array $changed): array
    {
        // A consumer's Maven property and its publisher's environment variable often share a name.
        $versions = [];
        foreach ($changed as $entry) {
            if (basename($entry['path']) !== 'pom.xml') {
                continue;
            }
            preg_match_all('/^[+-]\h*<([a-z][a-z0-9_-]{2,48})\.version>/mi', $entry['diff'], $matches);
            foreach ($matches[1] as $artifact) {
                $variable = strtolower(str_replace('-', '_', $artifact)).'_version';
                $versions[$variable] = strtoupper($variable);
            }
        }

        return array_slice($versions, 0, 6, true);
    }

    private static function anchors(string $text): array
    {
        preg_match_all('/\b[A-Za-z_][A-Za-z0-9_]{3,48}\b/', $text, $matches);
        preg_match_all('~[\'\"]([A-Za-z_][A-Za-z0-9_]{1,24}(?:[.:/-][A-Za-z0-9_-]{2,30}){1,3})[\'\"]~', $text, $contracts);
        $names = [];
        $weights = [];
        foreach ($matches[0] as $name) {
            $key = strtolower($name);
            if (isset($names[$key]) || in_array($key, self::COMMON, true)) {
                continue;
            }
            $specific = preg_match('/[a-z0-9][A-Z]|[a-zA-Z]_[a-zA-Z]|^[A-Z0-9_]+$/D', $name);
            if ($specific || strlen($name) >= 7) {
                $names[$key] = $name;
                $weights[$key] = 50 * $specific + strlen($name);
            }
        }
        arsort($weights, SORT_NUMERIC);
        $selected = array_slice($weights, 0, $contracts[1] ? 7 : 10, true);
        $literal = array_slice(array_unique($contracts[1]), 0, 3);

        return array_replace($selected, array_intersect_key($names, $selected)) + array_combine(array_map(strtolower(...), $literal), $literal);
    }

    public static function historyScore(array $query, string $text): float
    {
        return count(array_intersect_key($query['words'], self::words($text))) + self::similarity($query['topics'], self::topics($text));
    }

    private static function artifact(string $source, int $limit = 360): array
    {
        if (! mb_check_encoding($source, 'UTF-8') || str_contains($source, "\0") || str_contains($source, 'PRIVATE KEY-----')) {
            return [];
        }
        $text = SecretScanner::redact($source);
        preg_match_all('/\b(?:class|interface|trait|enum|function|def|struct|fn|type|fun|func)\s+([A-Za-z_][A-Za-z0-9_]{2,48})\b/', $text, $matches);
        // Typed methods (Java, C#, Go, Kotlin) declare a name after a return type without a keyword.
        preg_match_all('/^(?!(?:return|if|else|for|while|do|switch|case|catch|new|throw|echo|print|include|require|await|yield|match|assert)\b)[ \t]*(?:(?:public|private|protected|static|final|abstract|synchronized|native|override|async|export|default|internal|open|suspend)\s+)*(?:[A-Za-z_$][\w$<>\[\],.?]*[ \t]+)+([A-Za-z_][A-Za-z0-9_]{2,48})[ \t]*[\(<]/m', $text, $methods);
        $declarations = array_values(array_unique([...$matches[1], ...$methods[1]]));
        $symbols = self::words(implode(' ', $declarations));
        $words = self::words($text);
        preg_match_all('~\b(?:from\s+|import\s*(?:\(\s*)?|require\s*\(\s*)[\'\"](\.\.?/[A-Za-z0-9_.@/-]{1,240})[\'\"]~', $text, $modules);
        preg_match_all('~\b(?:require|include)(?:_once)?\s*\(?\s*__DIR__\s*\.\s*[\'\"](/[A-Za-z0-9_./-]{1,240})[\'\"]~', $text, $includes);
        $imports = [...$modules[1], ...array_map(fn ($include) => '.'.$include, $includes[1])];

        return ['symbols' => array_slice($symbols, 0, 90, true), 'words' => array_slice($symbols + $words, 0, $limit, true),
            'declarations' => array_slice($declarations, 0, 90),
            'topics' => self::topics($text), 'imports' => array_slice(array_values(array_unique($imports)), 0, 48)];
    }

    private static function words(string $text): array
    {
        preg_match_all('/\b[A-Za-z_][A-Za-z0-9_]{3,48}\b/', $text, $matches);
        $words = [];
        foreach ($matches[0] as $name) {
            $separated = preg_replace('/([a-z0-9])([A-Z])/', '$1 $2', $name);
            foreach (array_unique([strtolower($name), ...preg_split('/[ _]+/', strtolower($separated))]) as $term) {
                if (strlen($term) >= 4 && ! in_array($term, self::COMMON, true)) {
                    $words[$term] = ($words[$term] ?? 0) + 1;
                }
            }
        }

        return $words;
    }

    private static function topics(string $text): array
    {
        $vector = [];
        foreach (self::CONCEPTS as $name => $family) {
            $hits = preg_match_all('/'.$family.'/i', $text);
            if ($hits) {
                $vector[$name] = log(1 + $hits);
            }
        }

        return $vector;
    }

    private static function similarity(array $left, array $right): float
    {
        if ($left === [] || $right === []) {
            return 0.0;
        }
        $dot = 0.0;
        foreach ($left as $key => $value) {
            $dot += $value * ($right[$key] ?? 0);
        }

        return $dot / sqrt(array_sum(array_map(fn ($n) => $n * $n, $left)) * array_sum(array_map(fn ($n) => $n * $n, $right)));
    }
}
