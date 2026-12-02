<?php

declare(strict_types=1);

namespace QueryBudgetGuard\Recording;

/**
 * Finds the first stack frame that belongs to the application (not the
 * framework, not vendor packages, not this package), e.g.
 * "app/Http/Controllers/PostController.php:21".
 *
 * Paths are made relative to the application's base path so absolute server
 * paths do not end up in messages or logs.
 *
 * @internal
 */
final class OriginResolver
{
    private const FRAME_LIMIT = 80;

    private readonly string $basePath;

    /** @var list<string> */
    private readonly array $excludedPaths;

    /**
     * @param  list<string>  $excludedPaths
     */
    public function __construct(string $basePath, array $excludedPaths = [])
    {
        $this->basePath = rtrim(self::slashes($basePath), '/').'/';
        $this->excludedPaths = array_map(
            static fn (string $path): string => rtrim(self::slashes($path), '/').'/',
            $excludedPaths,
        );
    }

    public function resolve(): ?string
    {
        $frames = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, self::FRAME_LIMIT);

        foreach ($frames as $frame) {
            if (! isset($frame['file'])) {
                continue;
            }

            $file = self::slashes($frame['file']);

            if ($this->isExcluded($file)) {
                continue;
            }

            return $this->relative($file).':'.($frame['line'] ?? 0);
        }

        return null;
    }

    private function isExcluded(string $file): bool
    {
        if (str_contains($file, '/vendor/')) {
            return true;
        }

        foreach ($this->excludedPaths as $path) {
            if (str_starts_with($file, $path)) {
                return true;
            }
        }

        return false;
    }

    private function relative(string $file): string
    {
        return str_starts_with($file, $this->basePath)
            ? substr($file, strlen($this->basePath))
            : $file;
    }

    private static function slashes(string $path): string
    {
        return str_replace('\\', '/', $path);
    }
}
