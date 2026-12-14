<?php

namespace CodeAdvisor\Review;

final class ContextLookup
{
    private array $modulePaths = [];

    public function __construct(
        private readonly GitRepository $git,
        private readonly string $base,
        private readonly string $head,
        private readonly ReviewIndex $index,
        private readonly int $limit,
    ) {}

    /** Read from regular blobs in the pinned tree. A wide explicit range can span several calls. */
    public function followUp(array $context, array $request, mixed $notes, ?array &$remaining, ?string &$failure): ?array
    {
        $remaining = null;
        $failure = 'could not be read as text from the pinned source';
        $path = $request['path'] ?? null;
        $importer = $request['from_path'] ?? null;
        $symbol = $request['symbol'] ?? null;
        $start = $request['start_line'] ?? null;
        $end = $request['end_line'] ?? null;
        $snapshot = $request['snapshot'] ?? 'head';
        if (! in_array($snapshot, ['base', 'head'], true)
            || ($path === null && $symbol === null) || ($path !== null && (! is_string($path) || ! ContextBuilder::usablePath($path)))
            || ($importer !== null && ($path === null || ! is_string($importer) || ! ContextBuilder::usablePath($importer)))
            || ($symbol !== null && (! is_string($symbol) || ! preg_match('/\A[A-Za-z_$][A-Za-z0-9_$.:\\\\-]{0,127}\z/', $symbol)))
            || ($start !== null && (! is_int($start) || $start < 1 || $path === null || $symbol !== null))
            || ($end !== null && (! is_int($end) || $start === null || $end < $start))) {
            $failure = 'was not a valid lookup';

            return null;
        }
        [$commit, $files] = $snapshot === 'base' ? [$this->base, $this->index->base['files']] : [$this->head, $this->index->head['files']];
        $revision = $snapshot === 'base' ? ['snapshot' => 'base'] : [];
        if ($path !== null && ! isset($files[$path])) {
            if ($importer !== null && ! isset($files[$importer])) {
                $failure = 'could not be resolved because the importing file was not found in that snapshot';

                return null;
            }
            $resolver = $this->modulePaths[$snapshot] ??= new TypeScriptPaths($this->git, $commit, $files);
            $matches = $resolver->resolve($path, $importer === null ? array_column($context['changed'], 'path') : [$importer]);
            if (count($matches) !== 1) {
                $failure = $matches === [] ? 'was not found in the pinned source' : 'matches different files; specify the importing file as from_path';

                return null;
            }
            $path = $matches[0];
        }

        unset($context['unavailable_context']);
        $next = $this->compact($context, self::notes($context, $notes));
        $available = $this->limit - ContextBuilder::bytes($next);
        $bySymbol = $symbol !== null && $path === null;
        $paths = $path !== null ? [$path] : $this->git->referencePaths($commit, [$symbol]);
        if ($bySymbol) {
            if ($paths === []) {
                // A file-ish request such as a locale or rule name may not repeat its own name in
                // the text. Match the reviewed tree's paths as a last resort.
                foreach ($files as $candidate => $_) {
                    if (str_contains(basename((string) $candidate), (string) $symbol)) {
                        $paths[] = (string) $candidate;
                        if (count($paths) >= 8) {
                            break;
                        }
                    }
                }
                if ($paths !== []) {
                    $symbol = null;
                }
            } elseif ($snapshot === 'head') {
                // Declarations are the useful answer to a symbol request. Search them before callers so a
                // common name cannot exhaust the read limit in files that only reference it.
                $declared = $this->index->definitionPaths((string) $symbol);
                if ($declared !== []) {
                    $paths = [...$declared, ...array_values(array_diff($paths, $declared))];
                }
            }
        }
        $maxReads = $bySymbol ? 32 : 8;
        $fallback = null;
        $reads = 0;
        foreach ($paths as $candidate) {
            $file = $files[$candidate] ?? null;
            if (! $file || $file['bytes'] > ReviewEngine::MAX_AI_FILE_BYTES) {
                continue;
            }
            if (++$reads > $maxReads) {
                break;
            }
            $text = $this->git->blob($commit, $candidate);
            if ($text === '' || ! mb_check_encoding($text, 'UTF-8') || str_contains($text, "\0") || str_contains($text, 'PRIVATE KEY-----')) {
                continue;
            }
            $lines = explode("\n", SecretScanner::redact($text));
            if (end($lines) === '') {
                array_pop($lines);
            }
            $first = $start ?? 1;
            $definition = false;
            if ($symbol !== null) {
                $token = '(?<![\w$])'.preg_quote($symbol, '~').'(?![\w$])';
                $match = null;
                foreach ($lines as $offset => $line) {
                    if (! preg_match('~'.$token.'~', $line)) {
                        continue;
                    }
                    $match ??= $offset + 1;
                    // Keywords cover scripting languages; the second form covers Java, C#, Go, and
                    // class methods where a return type or modifier precedes the declared name.
                    if (preg_match('~\b(?:function|fn|fun|func|def|class|trait|interface|enum|struct|type|const|var|let|macro)\s+'.preg_quote($symbol, '~').'(?![\w$])~', $line)
                        || preg_match('~^\s*(?:(?:public|private|protected|static|final|abstract|synchronized|native|override|async|export|default|internal|open|suspend)\s+)*(?:[\w$<>\[\],.?]+\s+)+'.preg_quote($symbol, '~').'\s*(?:[\(<]|$)~', $line)
                        || preg_match('~^\s*'.preg_quote($symbol, '~').'\s*\(~', $line)) {
                        $match = $offset + 1;
                        $definition = true;
                        break;
                    }
                }
                if ($match === null) {
                    continue;
                }
                $first = $match;
            }
            $last = min($end ?? ($first + 79), count($lines));
            if ($first > $last) {
                $failure = 'starts beyond the end of the file';

                continue;
            }
            $entry = ['path' => $candidate, 'start_line' => $first, 'text' => ''] + $revision;
            $left = $available - ContextBuilder::bytes($entry) - 1;
            $rows = [];
            for ($line = $first; $line <= $last && count($rows) < 500; $line++) {
                $cost = ContextBuilder::bytes([$lines[$line - 1]]) - 4 + ($rows ? 2 : 0);
                if ($cost > $left) {
                    break;
                }
                $rows[] = $lines[$line - 1];
                $left -= $cost;
            }
            $entry['text'] = implode("\n", $rows);
            if (trim($entry['text']) === '') {
                if ($line <= $last && count($rows) < 500) {
                    $failure = 'did not fit within the per-request input budget';
                }
                continue;
            }
            $fallback ??= $entry;
            if ($path !== null || $definition) {
                $fallback = $entry;
                if ($end !== null && $line <= $last) {
                    $remaining = ['path' => $candidate, 'start_line' => $line, 'end_line' => $last] + $revision;
                }
                break;
            }
        }
        if ($fallback === null) {
            return null;
        }
        if (count($next['references']) >= 40) {
            $failure = 'would exceed the per-request reference limit';

            return null;
        }
        array_unshift($next['references'], $fallback);

        return $this->fill($next, $context['references'], $context['history']);
    }

    public function forVerification(array $context, array $discovery): array
    {
        $next = $this->compact($context, $discovery['evidence_notes'], $discovery['references']);

        return $this->fill($next, [...$discovery['references'], ...$context['references']], $context['history']);
    }

    public function withUnavailableContext(array $context, mixed $notes, string $reason, bool $canCorrect): array
    {
        $context['can_request_context'] = $canCorrect;
        $context['unavailable_context'] = ReviewText::clean($reason, 200);
        $next = $this->compact($context, self::notes($context, $notes));

        return $this->fill($next, $context['references'], $context['history']);
    }

    public static function notes(array $context, mixed $proposed): array
    {
        $notes = [];
        if (is_array($proposed) && $proposed !== []) {
            $source = [];
            foreach (array_slice($proposed, 0, 4) as $item) {
                if (! is_array($item) || ! is_string($path = $item['path'] ?? null) || ! is_int($line = $item['line'] ?? null)) {
                    continue;
                }
                $snapshot = $item['snapshot'] ?? 'head';
                if (! in_array($snapshot, ['base', 'head'], true)) {
                    continue;
                }
                $source[$snapshot] ??= ContextBuilder::sourceLines($context, $snapshot);
                $evidence = ReviewText::clean($item['evidence'] ?? null, 200);
                $note = ReviewText::clean($item['note'] ?? null, 200);
                if ($note !== '' && $evidence !== '' && str_contains($source[$snapshot][$path][$line] ?? '', $evidence)) {
                    $notes[] = compact('path', 'line', 'evidence', 'note') + ($snapshot === 'base' ? ['snapshot' => 'base'] : []);
                }
            }
        }

        return array_slice(array_values(array_unique([...$notes, ...($context['evidence_notes'] ?? [])], SORT_REGULAR)), 0, 4);
    }

    /** Keep the diff, policy and off-diff candidate citations before allocating space for a requested read. */
    private function compact(array $context, array $notes, array $discoveryReferences = []): array
    {
        $previous = [...$context['references'], ...$discoveryReferences];
        $context['references'] = $context['history'] = $context['evidence_notes'] = [];
        $visible = ContextBuilder::sourceLines($context);
        foreach ($context['candidates'] ?? [] as $finding) {
            $path = $finding['path'];
            $line = $finding['line'];
            if (isset($visible[$path][$line])) {
                continue;
            }
            foreach ($previous as $ref) {
                if ($ref['path'] !== $path || ($ref['snapshot'] ?? 'head') !== 'head') {
                    continue;
                }
                $row = explode("\n", $ref['text'])[$line - $ref['start_line']] ?? null;
                if ($row !== null && str_contains($row, $finding['evidence'])) {
                    $context['references'][] = ['path' => $path, 'start_line' => $line, 'text' => $row];
                    $visible[$path][$line] = $row;
                    break;
                }
            }
        }
        $space = min((int) ($this->limit * .15), $this->limit - ContextBuilder::bytes($context));
        foreach ($notes as $note) {
            $bytes = ContextBuilder::bytes($note) + 1;
            if ($bytes <= $space) {
                $context['evidence_notes'][] = $note;
                $space -= $bytes;
            }
        }

        return $context;
    }

    private function fill(array $context, array $references, array $history): array
    {
        $space = $this->limit - ContextBuilder::bytes($context);
        foreach (['references' => $references, 'history' => $history] as $field => $entries) {
            foreach ($entries as $entry) {
                if ($field === 'references' && count($context[$field]) >= 40) {
                    break;
                }
                $bytes = ContextBuilder::bytes($entry) + 1;
                if ($bytes <= $space && ! in_array($entry, $context[$field], true)) {
                    $context[$field][] = $entry;
                    $space -= $bytes;
                }
            }
        }

        return $context;
    }
}
