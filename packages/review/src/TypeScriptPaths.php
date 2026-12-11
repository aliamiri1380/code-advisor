<?php

namespace CodeAdvisor\Review;

final class TypeScriptPaths
{
    private const SOURCE_SUFFIXES = ['', '.ts', '.tsx', '.mts', '.cts', '.js', '.jsx', '.mjs', '.cjs', '.json',
        '/index.ts', '/index.tsx', '/index.js', '/index.jsx'];

    private const JSON_STRING = <<<'REGEX'
        "(?:[^"\\]++|\\.)*"(*SKIP)(*F)
        REGEX;

    private array $configs = [];

    public function __construct(
        private readonly GitRepository $git,
        private readonly string $commit,
        private readonly array $files,
    ) {}

    /** Resolve declared paths using the importer’s closest committed TypeScript or JavaScript configuration. */
    public function resolve(string $specifier, array $importers): array
    {
        $seen = $matches = [];
        foreach ($importers as $importer) {
            $config = $this->nearestConfig($importer);
            if ($config === null || isset($seen[$config])) {
                continue;
            }
            $seen[$config] = true;
            $options = $this->options($config);
            $match = self::mapping($specifier, $options['paths'] ?? []);
            if ($match === null) {
                continue;
            }
            [$targets, $capture] = $match;
            $directory = $options['baseUrl'] ?? $options['pathsDir'];
            foreach ($targets as $target) {
                if (! is_string($target)) {
                    continue;
                }
                $path = self::relativePath($directory, str_replace('*', $capture, $target));
                if ($path === null) {
                    continue;
                }
                foreach (self::SOURCE_SUFFIXES as $suffix) {
                    if (isset($this->files[$path.$suffix])) {
                        $matches[$path.$suffix] = true;
                        break 2;
                    }
                }
            }
        }

        return array_map(strval(...), array_keys($matches));
    }

    private function nearestConfig(string $importer): ?string
    {
        $directory = dirname($importer);
        while (true) {
            $prefix = $directory === '.' ? '' : $directory.'/';
            foreach (['tsconfig.json', 'jsconfig.json'] as $name) {
                if (isset($this->files[$prefix.$name])) {
                    return $prefix.$name;
                }
            }
            if ($prefix === '') {
                return null;
            }
            $directory = dirname($directory);
        }
    }

    private function options(string $path, array $ancestors = []): ?array
    {
        if (array_key_exists($path, $this->configs)) {
            return $this->configs[$path];
        }
        if (isset($ancestors[$path]) || count($ancestors) >= 32 || $this->files[$path]['bytes'] > ContextBuilder::MAX_FILE_BYTES) {
            return null;
        }

        $text = $this->git->blob($this->commit, $path);
        if (str_starts_with($text, "\xEF\xBB\xBF")) {
            $text = substr($text, 3);
        }
        $text = preg_replace('~'.self::JSON_STRING.'|//[^\r\n]*|/\*.*?\*/~s', ' ', $text);
        $text = preg_replace('~'.self::JSON_STRING.'|,(?=\s*[}\]])~s', '', $text ?? '');
        $config = json_decode($text ?? '', true);
        if (! is_array($config)) {
            return $this->configs[$path] = null;
        }

        $directory = dirname($path);
        $ancestors[$path] = true;
        $options = [];
        foreach ((array) ($config['extends'] ?? []) as $parent) {
            // Package-based configurations depend on the install; only inherit committed relative files.
            $target = is_string($parent) && preg_match('~^\.\.?/~', $parent) ? self::relativePath($directory, $parent) : null;
            if ($target === null) {
                return $this->configs[$path] = null;
            }
            $parent = isset($this->files[$target]) ? $target : $target.'.json';
            if (! isset($this->files[$parent]) || ($inherited = $this->options($parent, $ancestors)) === null) {
                return $this->configs[$path] = null;
            }
            $options = array_replace($options, $inherited);
        }
        $compiler = $config['compilerOptions'] ?? [];
        if (is_string($compiler['baseUrl'] ?? null)) {
            $options['baseUrl'] = self::relativePath($directory, $compiler['baseUrl']);
            if ($options['baseUrl'] === null) {
                return $this->configs[$path] = null;
            }
        }
        if (is_array($compiler['paths'] ?? null)) {
            $options['paths'] = $compiler['paths'];
            $options['pathsDir'] = $directory;
        }

        return $this->configs[$path] = $options;
    }

    private static function mapping(string $specifier, array $paths): ?array
    {
        if (array_key_exists($specifier, $paths)) {
            return is_array($paths[$specifier]) ? [$paths[$specifier], ''] : null;
        }
        $best = null;
        $longest = -1;
        foreach ($paths as $pattern => $targets) {
            if (! is_string($pattern) || substr_count($pattern, '*') !== 1 || ! is_array($targets)) {
                continue;
            }
            [$prefix, $suffix] = explode('*', $pattern, 2);
            $length = strlen($prefix);
            if ($length > $longest && strlen($specifier) >= $length + strlen($suffix)
                && str_starts_with($specifier, $prefix) && str_ends_with($specifier, $suffix)) {
                $best = [$targets, substr($specifier, $length, strlen($specifier) - $length - strlen($suffix))];
                $longest = $length;
            }
        }

        return $best;
    }

    private static function relativePath(string $directory, string $relative): ?string
    {
        if ($relative === '' || $relative[0] === '/' || str_contains($relative, '\\') || preg_match('~^[A-Za-z]:~', $relative)) {
            return null;
        }
        $segments = [];
        foreach (explode('/', $directory.'/'.$relative) as $segment) {
            if ($segment === '..') {
                if (array_pop($segments) === null) {
                    return null;
                }
            } elseif ($segment !== '.' && $segment !== '') {
                $segments[] = $segment;
            }
        }
        $path = implode('/', $segments);

        return $path === '' || ContextBuilder::usablePath($path) ? $path : null;
    }
}
