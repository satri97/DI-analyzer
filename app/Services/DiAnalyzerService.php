<?php

namespace App\Services;

class DiAnalyzerService
{
    private const EXCLUDED_TYPES = [
        'string', 'int', 'integer', 'float', 'double', 'bool', 'boolean',
        'array', 'callable', 'iterable', 'object', 'void', 'null', 'mixed',
        'never', 'self', 'parent', 'static', 'false', 'true', 'resource', 'Closure',
    ];

    private const HIGH_CONFIDENCE_METHODS = [
        'handle', 'boot', 'register', 'execute', '__invoke',
        'run', 'fire', 'process', 'via', 'build',
    ];

    // ── Public API ──────────────────────────────────────────────────────────

    public function scan(string $path, bool $skipVendor = true): array
    {
        $files = is_dir($path)
            ? $this->collectFiles($path, $skipVendor)
            : [$path];

        $matches = [];
        foreach ($files as $file) {
            array_push($matches, ...$this->analyzeFile($file));
        }

        return $matches;
    }

    public function stats(array $matches): array
    {
        $constructor = collect($matches)->where('type', 'constructor')->count();
        $method      = collect($matches)->where('type', 'method')->count();
        $property    = collect($matches)->where('type', 'property')->count();

        return [
            'total'       => count($matches),
            'constructor' => $constructor,
            'method'      => $method,
            'property'    => $property,
            'files'       => collect($matches)->pluck('file')->unique()->count(),
        ];
    }

    // ── File Collection ─────────────────────────────────────────────────────

    private function collectFiles(string $root, bool $skipVendor): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            if ($skipVendor && str_contains($file->getPathname(), DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR)) {
                continue;
            }
            $files[] = $file->getPathname();
        }

        return $files;
    }

    // ── File Analysis ───────────────────────────────────────────────────────

    private function analyzeFile(string $path): array
    {
        $content = @file_get_contents($path);
        if ($content === false) {
            return [];
        }

        $lines   = explode("\n", $content);
        $matches = [];

        // Find each class block
        preg_match_all(
            '/\b(?:abstract\s+|final\s+)?class\s+(\w+)\s*(?:extends\s+[\w\\\\]+\s*)?(?:implements\s+[\w\\\\,\s]+\s*)?\{/s',
            $content,
            $classMatches,
            PREG_OFFSET_CAPTURE
        );

        foreach ($classMatches[0] as $i => $classMatch) {
            $className  = $classMatches[1][$i][0];
            $bodyStart  = $classMatch[1] + strlen($classMatch[0]) - 1; // opening {
            $bodyEnd    = $this->findClosingBrace($content, $bodyStart);
            $classBody  = substr($content, $bodyStart, $bodyEnd - $bodyStart + 1);
            $classLine  = substr_count(substr($content, 0, $bodyStart), "\n");

            array_push($matches,
                ...$this->detectConstructorInjection($path, $lines, $classBody, $className, $bodyStart, $content),
                ...$this->detectMethodInjection($path, $lines, $classBody, $className, $bodyStart, $content),
                ...$this->detectPropertyInjection($path, $lines, $classBody, $className, $bodyStart, $content),
            );
        }

        return $matches;
    }

    // ── Constructor Injection ───────────────────────────────────────────────

    private function detectConstructorInjection(
        string $path, array $lines, string $body,
        string $className, int $bodyStart, string $content
    ): array {
        $matches = [];

        if (! preg_match('/function\s+__construct\s*\(([^)]*(?:\([^)]*\)[^)]*)*)\)/si', $body, $m, PREG_OFFSET_CAPTURE)) {
            return [];
        }

        foreach ($this->parseParams($m[1][0]) as [$type, $var]) {
            $ctorLine = $bodyStart + $m[0][1];
            $lineNo   = $this->findVarLine($lines, $var, substr_count(substr($content, 0, $ctorLine), "\n"));
            $matches[] = $this->makeMatch('constructor', $className, '__construct', $type, $var, $path, $lineNo, 'high', $lines);
        }

        return $matches;
    }

    // ── Method Injection ────────────────────────────────────────────────────

    private function detectMethodInjection(
        string $path, array $lines, string $body,
        string $className, int $bodyStart, string $content
    ): array {
        $matches = [];

        preg_match_all(
            '/(?:public|protected)\s+function\s+(?!__construct\b)(\w+)\s*\(([^)]*(?:\([^)]*\)[^)]*)*)\)/s',
            $body, $methods, PREG_OFFSET_CAPTURE | PREG_SET_ORDER
        );

        foreach ($methods as $method) {
            $methodName = $method[1][0];
            $params     = $this->parseParams($method[2][0]);
            if (empty($params)) {
                continue;
            }

            $conf      = $this->methodConfidence($methodName, count($params));
            $methodPos = $bodyStart + $method[0][1];
            $baseLine  = substr_count(substr($content, 0, $methodPos), "\n");

            foreach ($params as [$type, $var]) {
                $lineNo    = $this->findVarLine($lines, $var, $baseLine);
                $matches[] = $this->makeMatch('method', $className, $methodName, $type, $var, $path, $lineNo, $conf, $lines);
            }
        }

        return $matches;
    }

    // ── Property Injection ──────────────────────────────────────────────────

    private function detectPropertyInjection(
        string $path, array $lines, string $body,
        string $className, int $bodyStart, string $content
    ): array {
        $matches = [];
        $seen    = [];

        preg_match_all(
            '/(?:public|protected|private)\s+(?:static\s+)?(?:readonly\s+)?\??([A-Z][\w\\\\]*)\s+(\$[a-z_]\w*)\s*(?:;|=)/m',
            $body, $props, PREG_OFFSET_CAPTURE | PREG_SET_ORDER
        );

        foreach ($props as $prop) {
            $type = $prop[1][0];
            $var  = $prop[2][0];
            $key  = "{$type}:{$var}";

            if (isset($seen[$key]) || ! $this->isInjectable($type)) {
                continue;
            }
            $seen[$key] = true;

            $propPos   = $bodyStart + $prop[0][1];
            $lineNo    = substr_count(substr($content, 0, $propPos), "\n");
            $hasAnnot  = $this->hasInjectAnnotation($lines, $lineNo);
            $conf      = $hasAnnot ? 'high' : 'medium';

            $matches[] = $this->makeMatch('property', $className, $var, $type, $var, $path, $lineNo, $conf, $lines);
        }

        return $matches;
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private function findClosingBrace(string $content, int $openPos): int
    {
        $depth = 0;
        for ($i = $openPos; $i < strlen($content); $i++) {
            if ($content[$i] === '{') $depth++;
            elseif ($content[$i] === '}') {
                $depth--;
                if ($depth === 0) return $i;
            }
        }
        return strlen($content) - 1;
    }

    private function parseParams(string $paramsStr): array
    {
        $results = [];
        foreach (preg_split('/,\s*/', trim($paramsStr)) as $param) {
            $param = preg_split('/\s*=\s*\S/', trim($param))[0];
            $param = preg_replace('/\b(?:private|protected|public|readonly)\b\s*/i', '', trim($param));
            if (preg_match('/(\??(?:\\\\?[A-Za-z_][\w\\\\]*))\s+(\$[a-z_]\w*)/', trim($param), $m)) {
                $type = ltrim($m[1], '?');
                if ($this->isInjectable($type)) {
                    $results[] = [$type, $m[2]];
                }
            }
        }
        return $results;
    }

    private function isInjectable(string $type): bool
    {
        $base = ltrim(array_reverse(explode('\\', $type))[0], '?');
        return ! in_array(strtolower($base), self::EXCLUDED_TYPES, true)
            && strlen($base) >= 2
            && ctype_upper($base[0]);
    }

    private function methodConfidence(string $name, int $paramCount): string
    {
        if (in_array($name, self::HIGH_CONFIDENCE_METHODS, true)) return 'high';
        if (str_starts_with($name, 'set') && $paramCount === 1) return 'high';
        return 'medium';
    }

    private function findVarLine(array $lines, string $var, int $start): int
    {
        for ($i = $start; $i < min($start + 25, count($lines)); $i++) {
            if (str_contains($lines[$i], $var)) return $i;
        }
        return $start;
    }

    private function hasInjectAnnotation(array $lines, int $lineNo): bool
    {
        for ($i = max(0, $lineNo - 4); $i < $lineNo; $i++) {
            if (preg_match('/@(?:Inject|inject|Autowired)\b/', $lines[$i] ?? '')) return true;
        }
        return false;
    }

    private function makeMatch(
        string $type, string $className, string $methodProp,
        string $injectedType, string $variable,
        string $file, int $lineNo, string $confidence,
        array $lines
    ): array {
        return [
            'type'          => $type,
            'class'         => $className,
            'method_prop'   => $methodProp,
            'injected_type' => $injectedType,
            'variable'      => $variable,
            'file'          => $file,
            'line'          => $lineNo + 1,
            'confidence'    => $confidence,
            'snippet'       => trim($lines[$lineNo] ?? ''),
        ];
    }
}