<?php

namespace App\Services;

/**
 * DI Analyzer — Definitions based on:
 * https://rishikantsri.in/blog/laravel-8-dependency-injection-details-syntax-usages-real-time-samples-pros-and-cons/
 *
 * CONSTRUCTOR INJECTION:
 *   Type-hint in __construct() parameter + $this->x = $x assignment inside body
 *   e.g. public function __construct(UserService $userService) {
 *            $this->userService = $userService;
 *        }
 *
 * METHOD INJECTION:
 *   Type-hint directly in any method parameter (not __construct)
 *   e.g. public function show(UserService $userService, $id) { ... }
 *
 * PROPERTY INJECTION:
 *   $this->prop = app(ClassName::class) inside __construct body
 *   e.g. public function __construct() {
 *            $this->userService = app(UserService::class);
 *        }
 */
class DiAnalyzerService
{
    // Scalar / built-in types that are NOT injectable class dependencies
    private const SCALAR_TYPES = [
        'string', 'int', 'integer', 'float', 'double', 'bool', 'boolean',
        'array', 'callable', 'iterable', 'object', 'void', 'null', 'mixed',
        'never', 'self', 'parent', 'static', 'false', 'true', 'resource', 'Closure',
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
        $items = collect($matches);

        return [
            'total'       => $items->count(),
            'constructor' => $items->where('type', 'constructor')->count(),
            'method'      => $items->where('type', 'method')->count(),
            'property'    => $items->where('type', 'property')->count(),
            'files'       => $items->pluck('file')->unique()->count(),
        ];
    }

    // ── File Collection ─────────────────────────────────────────────────────

    private function collectFiles(string $root, bool $skipVendor): array
    {
        $files    = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            if ($skipVendor && str_contains(
                $file->getPathname(),
                DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR
            )) {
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

        // Find every class declaration in the file
        preg_match_all(
            '/\b(?:abstract\s+|final\s+)?class\s+(\w+)\s*(?:extends\s+[\w\\\\]+\s*)?(?:implements\s+[\w\\\\,\s]+\s*)?\{/s',
            $content,
            $classHits,
            PREG_OFFSET_CAPTURE
        );

        foreach ($classHits[0] as $i => $classHit) {
            $className = $classHits[1][$i][0];
            $bodyOpen  = $classHit[1] + strlen($classHit[0]) - 1;
            $bodyClose = $this->findClosingBrace($content, $bodyOpen);
            $classBody = substr($content, $bodyOpen, $bodyClose - $bodyOpen + 1);

            array_push($matches,
                ...$this->detectConstructorInjection($path, $lines, $classBody, $className, $bodyOpen, $content),
                ...$this->detectMethodInjection($path, $lines, $classBody, $className, $bodyOpen, $content),
                ...$this->detectPropertyInjection($path, $lines, $classBody, $className, $bodyOpen, $content),
            );
        }

        return $matches;
    }

    // ── 1. Constructor Injection ────────────────────────────────────────────
    // Article definition: type-hint in __construct() AND $this->x = $x inside body

    private function detectConstructorInjection(
        string $path, array $lines, string $classBody,
        string $className, int $bodyStart, string $content
    ): array {
        $matches = [];

        if (! preg_match(
            '/function\s+__construct\s*\(([^)]*)\)/si',
            $classBody, $ctorHit, PREG_OFFSET_CAPTURE
        )) {
            return [];
        }

        $paramsStr   = $ctorHit[1][0];
        $typedParams = $this->parseParams($paramsStr);
        if (empty($typedParams)) {
            return [];
        }

        // Extract constructor body to check $this->x = $x assignments
        $ctorSigEnd   = $bodyStart + $ctorHit[0][1] + strlen($ctorHit[0][0]);
        $ctorBodyOpen = strpos($content, '{', $ctorSigEnd);
        $ctorBodyEnd  = $ctorBodyOpen !== false
            ? $this->findClosingBrace($content, $ctorBodyOpen)
            : -1;
        $ctorBody = ($ctorBodyOpen !== false)
            ? substr($content, $ctorBodyOpen, $ctorBodyEnd - $ctorBodyOpen + 1)
            : '';

        // Build map: $varName (without $) => property assigned to
        $assignments = [];
        preg_match_all(
            '/\$this\s*->\s*(\w+)\s*=\s*\$(\w+)\s*;/',
            $ctorBody, $assignHits
        );
        foreach ($assignHits[1] as $k => $prop) {
            $assignments[$assignHits[2][$k]] = $prop;
        }

        $ctorLine = substr_count(substr($content, 0, $bodyStart + $ctorHit[0][1]), "\n");

        foreach ($typedParams as [$typeHint, $varName]) {
            $varKey = ltrim($varName, '$');

            // Confidence: high if assigned to $this->prop (article pattern)
            // OR if constructor-promoted (implicit assignment)
            if (isset($assignments[$varKey])) {
                $confidence = 'high';
            } else {
                // Check for constructor promotion (private/protected/public modifier)
                $hasPromotion = (bool) preg_match(
                    '/\b(?:private|protected|public)\b[^,)]*' . preg_quote($varName, '/') . '/',
                    $paramsStr
                );
                $confidence = $hasPromotion ? 'high' : 'medium';
            }

            $lineNo = $this->findVarLine($lines, $varName, $ctorLine);

            $matches[] = $this->makeMatch(
                'constructor', $className, '__construct',
                $typeHint, $varName, $path, $lineNo, $confidence, $lines
            );
        }

        return $matches;
    }

    // ── 2. Method Injection ─────────────────────────────────────────────────
    // Article definition: type-hint directly in any method parameter (not __construct)

    private function detectMethodInjection(
        string $path, array $lines, string $classBody,
        string $className, int $bodyStart, string $content
    ): array {
        $matches = [];

        preg_match_all(
            '/(?:public|protected)\s+function\s+(?!__construct\b)(\w+)\s*\(([^)]*)\)/s',
            $classBody, $methodHits, PREG_OFFSET_CAPTURE | PREG_SET_ORDER
        );

        foreach ($methodHits as $hit) {
            $methodName  = $hit[1][0];
            $paramsStr   = $hit[2][0];
            $typedParams = $this->parseParams($paramsStr);

            if (empty($typedParams)) {
                continue;
            }

            $methodPos  = $bodyStart + $hit[0][1];
            $baseLine   = substr_count(substr($content, 0, $methodPos), "\n");
            $confidence = $this->methodConfidence($methodName, count($typedParams));

            foreach ($typedParams as [$typeHint, $varName]) {
                $lineNo    = $this->findVarLine($lines, $varName, $baseLine);
                $matches[] = $this->makeMatch(
                    'method', $className, $methodName,
                    $typeHint, $varName, $path, $lineNo, $confidence, $lines
                );
            }
        }

        return $matches;
    }

    // ── 3. Property Injection ───────────────────────────────────────────────
    // Article definition: $this->prop = app(ClassName::class) inside __construct

    private function detectPropertyInjection(
        string $path, array $lines, string $classBody,
        string $className, int $bodyStart, string $content
    ): array {
        $matches = [];

        if (! preg_match('/function\s+__construct\s*\([^)]*\)/si', $classBody, $ctorHit, PREG_OFFSET_CAPTURE)) {
            return [];
        }

        $ctorSigEnd   = $bodyStart + $ctorHit[0][1] + strlen($ctorHit[0][0]);
        $ctorBodyOpen = strpos($content, '{', $ctorSigEnd);
        $ctorBodyEnd  = $ctorBodyOpen !== false
            ? $this->findClosingBrace($content, $ctorBodyOpen)
            : -1;

        if ($ctorBodyOpen === false) {
            return [];
        }

        // Match: $this->prop = app(ClassName::class)
        //        $this->prop = app()->make(ClassName::class)
        //        $this->prop = resolve(ClassName::class)
        $pattern = '/\$this\s*->\s*(\w+)\s*=\s*'
            . '(?:app\s*\(\s*\)|app|resolve)\s*'
            . '(?:\(\s*)?\s*'
            . '(?:->make\s*\(\s*)?'
            . '([\w\\\\]+)::class\s*\)/s';

        preg_match_all($pattern, $content, $propHits, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);

        foreach ($propHits as $hit) {
            $hitPos = $hit[0][1];

            // Must be inside the constructor body
            if ($hitPos < $ctorBodyOpen || $hitPos > $ctorBodyEnd) {
                continue;
            }

            $propName     = $hit[1][0];
            $injectedType = $hit[2][0];
            $lineNo       = substr_count(substr($content, 0, $hitPos), "\n");

            $matches[] = $this->makeMatch(
                'property', $className, "\$this->{$propName}",
                $injectedType, "\$this->{$propName}",
                $path, $lineNo, 'high', $lines
            );
        }

        return $matches;
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private function findClosingBrace(string $content, int $openPos): int
    {
        $depth = 0;
        $len   = strlen($content);
        for ($i = $openPos; $i < $len; $i++) {
            if ($content[$i] === '{') $depth++;
            elseif ($content[$i] === '}') {
                $depth--;
                if ($depth === 0) return $i;
            }
        }
        return $len - 1;
    }

    private function parseParams(string $paramsStr): array
    {
        $results = [];
        foreach (preg_split('/,(?![^(]*\))/', trim($paramsStr)) as $param) {
            $param = preg_split('/\s*=\s*/', trim($param))[0];
            // Strip visibility / readonly modifiers (constructor promotion)
            $param = preg_replace('/\b(?:private|protected|public|readonly)\b\s*/i', '', trim($param));
            if (preg_match(
                '/(\??(?:\\\\?[A-Za-z_][\w\\\\]*))\s+(\$[a-z_]\w*)/',
                trim($param), $m
            )) {
                $typeHint = ltrim($m[1], '?');
                if ($this->isInjectable($typeHint)) {
                    $results[] = [$typeHint, $m[2]];
                }
            }
        }
        return $results;
    }

    private function isInjectable(string $type): bool
    {
        $base = ltrim(array_reverse(explode('\\', $type))[0], '?');
        return ! in_array(strtolower($base), self::SCALAR_TYPES, true)
            && strlen($base) >= 2
            && ctype_upper($base[0]);
    }

    private function methodConfidence(string $name, int $paramCount): string
    {
        $highMethods = ['handle', 'boot', 'register', '__invoke', 'run', 'fire', 'process', 'execute'];
        if (in_array($name, $highMethods, true)) return 'high';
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

    private function makeMatch(
        string $type, string $className, string $methodProp,
        string $injectedType, string $variable,
        string $file, int $lineNo, string $confidence, array $lines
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