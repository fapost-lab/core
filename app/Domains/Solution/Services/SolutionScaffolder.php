<?php

declare(strict_types=1);

namespace App\Domains\Solution\Services;

use App\Domains\Solution\DTO\SolutionScaffold;
use Fapost\Foundation\Console\Bundle\UiBundleParser;
use Fapost\Foundation\Solution\Manifest\ManifestParser;
use Illuminate\Filesystem\Filesystem;
use JsonException;
use RuntimeException;

/**
 * Generates the files of a new Solution package from the templates Core keeps (`resources/stubs/solution`), which
 * reproduce the Hello World Solution and nothing more. Everything is rendered in memory and checked first — the
 * names, then the manifest and the console bundle with Foundation's own parsers — and only a clean result is
 * written, so a refusal leaves nothing behind.
 *
 * A template is a file with a `.stub` suffix; its path and contents hold `%%token%%` placeholders (`{{ }}` is taken by
 * Vue and GitHub Actions). The template follows Core, not the generated package: a package never updates itself.
 */
final readonly class SolutionScaffolder
{
    /** The pattern Composer applies to a package name. */
    private const string PACKAGE_PATTERN = '/^[a-z0-9]([_.-]?[a-z0-9]+)*\/[a-z0-9](([_.]|-{1,2})?[a-z0-9]+)*$/D';

    private const string IDENTIFIER_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*$/D';

    private const string STUB_SUFFIX = '.stub';

    public function __construct(
        private Filesystem $files,
        private ManifestParser $manifestParser,
        private UiBundleParser $bundleParser,
        private string $stubPath,
        private string $corePath,
    ) {
    }

    /**
     * Everything that stops the scaffold from being generated; empty when it can be.
     *
     * @return list<string>
     */
    public function problems(SolutionScaffold $scaffold): array
    {
        $problems = $this->nameProblems($scaffold);

        if ([] !== $problems) {
            return $problems;
        }

        return [...$this->manifestProblems($this->render($scaffold), $scaffold)];
    }

    /**
     * Where the package is, as Core's root sees it: relative to the root when the package is inside the checkout (what
     * the overlay's `path` repository expects for a package under `packages/`), otherwise the absolute directory.
     * `.` and `..` segments are resolved lexically, as the target does not exist yet.
     */
    public function packagePath(string $target): string
    {
        $inside = $this->relativeToCore($target);

        return null !== $inside ? implode('/', $inside) : $this->normalise($target);
    }

    /**
     * The path from the package directory back to Core's root: one `..` per directory level when the package is
     * inside the checkout, otherwise the absolute root.
     */
    public function coreFromPackage(string $target): string
    {
        $inside = $this->relativeToCore($target);

        return null !== $inside ? implode('/', array_fill(0, count($inside), '..')) : $this->normalise($this->corePath);
    }

    /**
     * The generated files, by path relative to the package root. Dotfiles are included. Without a target the package
     * is taken to sit in its default place, `packages/<name>` of the Core checkout.
     *
     * @return array<string, string>
     */
    public function render(SolutionScaffold $scaffold, ?string $target = null): array
    {
        $tokens   = $this->tokens($scaffold, $target);
        $rendered = [];

        foreach ($this->files->allFiles($this->stubPath, true) as $file) {
            $relative = str_replace('\\', '/', $file->getRelativePathname());

            if (!str_ends_with($relative, self::STUB_SUFFIX)) {
                continue;
            }

            $path     = strtr(mb_substr($relative, 0, -mb_strlen(self::STUB_SUFFIX)), $tokens);
            $contents = strtr((string) $this->files->get($file->getPathname()), $this->contentTokens($path, $scaffold, $tokens));

            $rendered[$path] = str_ends_with($path, '.php') ? $this->sortedImports($contents) : $contents;
        }

        ksort($rendered);

        return $rendered;
    }

    /**
     * Why the target directory cannot be written into: it is a file, or a directory that is not empty.
     */
    public function targetProblem(string $target): ?string
    {
        if ($this->files->isFile($target)) {
            return sprintf('%s is a file.', $target);
        }

        if (!$this->files->isDirectory($target)) {
            return null;
        }

        if ([] !== $this->files->allFiles($target, true) || [] !== $this->files->directories($target)) {
            return sprintf('%s exists and is not empty.', $target);
        }

        return null;
    }

    /**
     * @param  array<string, string>  $files  path relative to the package root => contents, as {@see render()} returns
     */
    public function write(array $files, string $target): void
    {
        foreach ($files as $path => $contents) {
            $file = mb_rtrim($target, '/') . '/' . $path;

            $this->files->ensureDirectoryExists(dirname($file));

            if (false === $this->files->put($file, $contents)) {
                throw new RuntimeException(sprintf('Could not write %s.', $file));
            }
        }
    }

    /**
     * @return list<string>
     */
    private function nameProblems(SolutionScaffold $scaffold): array
    {
        $problems = [];

        if (1 !== preg_match(self::PACKAGE_PATTERN, $scaffold->package)) {
            $problems[] = sprintf('"%s" is not a Composer package name: use lowercase "vendor/name", for example acme/solution-tickets.', $scaffold->package);
        }

        $invalid = array_filter(explode('\\', $scaffold->namespace), static fn (string $segment): bool => 1 !== preg_match(self::IDENTIFIER_PATTERN, $segment));

        if ([] !== $invalid) {
            $problems[] = sprintf('"%s" is not a PHP namespace: every segment must be a valid identifier (letters, digits and underscores, not starting with a digit). Pass one with --namespace.', $scaffold->namespace);
        }

        if (1 === preg_match('/[\x00-\x1F\x7F]/', $scaffold->name) || '' === $scaffold->name) {
            $problems[] = 'The name must be a single line of text.';
        }

        return $problems;
    }

    /**
     * What Foundation's parsers say about the rendered manifest and console bundle declaration.
     *
     * @param  array<string, string>  $files
     *
     * @return list<string>
     */
    private function manifestProblems(array $files, SolutionScaffold $scaffold): array
    {
        try {
            $composer = json_decode($files['composer.json'] ?? '', true, 512, JSON_THROW_ON_ERROR);
            $bundle   = json_decode($files['dist/fapost-ui.json'] ?? '', true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            return [sprintf('The generated JSON is not valid: %s', $exception->getMessage())];
        }

        if (!is_array($composer) || !is_array($bundle)) {
            return ['The generated composer.json or dist/fapost-ui.json is not an object.'];
        }

        return [
            ...$this->manifestParser->parse($composer)->lines(),
            ...$this->bundleParser->parse($bundle, $scaffold->id)->lines(),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function tokens(SolutionScaffold $scaffold, ?string $target): array
    {
        $packagePath     = null === $target ? 'packages/' . $scaffold->packageDirectory() : $this->packagePath($target);
        $coreFromPackage = null === $target ? '../..' : $this->coreFromPackage($target);

        return [
            '%%packagePath%%'          => $packagePath,
            '%%packagePathJson%%'      => mb_substr((string) json_encode($packagePath, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 1, -1),
            '%%packagePathShell%%'     => $this->shellWord($packagePath),
            '%%coreFromPackageShell%%' => $this->shellWord($coreFromPackage),
            '%%package%%'              => $scaffold->package,
            '%%packageDir%%'           => $scaffold->packageDirectory(),
            '%%id%%'                   => $scaffold->id,
            '%%name%%'                 => $scaffold->name,
            '%%namespace%%'            => $scaffold->namespace,
            '%%namespaceJson%%'        => str_replace('\\', '\\\\', $scaffold->namespace),
            '%%class%%'                => $scaffold->className(),
            '%%npmPackage%%'           => $scaffold->npmPackage(),
        ];
    }

    /**
     * The tokens for a file's contents: the display name is written the way the file's language quotes text.
     *
     * @param  array<string, string>  $tokens
     *
     * @return array<string, string>
     */
    private function contentTokens(string $path, SolutionScaffold $scaffold, array $tokens): array
    {
        if (str_ends_with($path, '.php')) {
            $tokens['%%name%%'] = addcslashes($scaffold->name, "'\\");
        } elseif (str_ends_with($path, '.json')) {
            $tokens['%%name%%'] = mb_substr((string) json_encode($scaffold->name, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 1, -1);
        }

        return $tokens;
    }

    /**
     * A path as one POSIX shell word: as it is when it holds only characters the shell leaves alone, otherwise in
     * single quotes, so a path with spaces or shell syntax in it survives a pasted command.
     */
    private function shellWord(string $path): string
    {
        if (1 === preg_match('#^[A-Za-z0-9_./:@%+=,-]+$#D', $path)) {
            return $path;
        }

        return "'" . str_replace("'", "'\\''", $path) . "'";
    }

    /**
     * The segments of the target below Core's root, or null when it is the root itself or outside it.
     *
     * @return list<string>|null
     */
    private function relativeToCore(string $target): ?array
    {
        $root   = mb_rtrim($this->normalise($this->corePath), '/') . '/';
        $target = $this->normalise($target);

        if (!str_starts_with($target, $root) || $target === $root) {
            return null;
        }

        return explode('/', mb_substr($target, mb_strlen($root)));
    }

    /**
     * Separators unified to `/` and `.`, `..` and empty segments resolved without touching the filesystem. The root is
     * kept as written — a drive letter (upper-cased, as Windows paths ignore case), `/`, or the `//` of a UNC path — and
     * a relative path keeps the `..` segments that climb above it.
     */
    private function normalise(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        preg_match('#^(?:[A-Za-z]:/?|/{1,2})?#', $path, $matches);

        $prefix   = ucfirst($matches[0]);
        $segments = [];

        foreach (explode('/', mb_substr($path, mb_strlen($prefix))) as $segment) {
            if ('..' === $segment) {
                if ([] !== $segments && '..' !== end($segments)) {
                    array_pop($segments);
                } elseif ('' === $prefix) {
                    $segments[] = '..';
                }
            } elseif ('' !== $segment && '.' !== $segment) {
                $segments[] = $segment;
            }
        }

        return $prefix . implode('/', $segments);
    }

    /**
     * Sorts each run of top-level `use` lines the way the package's Pint (`ordered_imports`, alpha) does: ignoring
     * case, with a namespace separator counting as a space. The package's own imports sort differently for each
     * namespace, so a template cannot keep them in order.
     */
    private function sortedImports(string $contents): string
    {
        $lines  = explode("\n", $contents);
        $sorted = [];
        $run    = [];

        $flush = static function () use (&$run, &$sorted): void {
            usort($run, static fn (string $a, string $b): int => strcasecmp(
                str_replace('\\', ' ', mb_substr($a, 4, -1)),
                str_replace('\\', ' ', mb_substr($b, 4, -1)),
            ));

            array_push($sorted, ...$run);
            $run = [];
        };

        foreach ($lines as $line) {
            if (1 === preg_match('/^use [^;(]+;$/', $line)) {
                $run[] = $line;

                continue;
            }

            $flush();
            $sorted[] = $line;
        }

        $flush();

        return implode("\n", $sorted);
    }
}
