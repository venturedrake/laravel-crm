<?php

/*
 * A `catch` that names a class the file never imported catches nothing.
 *
 * InvoiceService and PurchaseOrderService both had `catch (Exception $e)`
 * with no `use Exception;`. In a namespaced file that resolves to
 * `VentureDrake\LaravelCrm\Services\Exception`, which does not exist, and
 * PHP does not complain: the catch just never matches. So Xero rejecting an
 * invoice escaped the "swallow it" block meant for it (INV-2316).
 *
 * This scans every namespaced file under src/ with PHP's tokenizer and fails
 * on a catch type that is neither fully qualified, imported, nor a class
 * that really exists in the file's own namespace.
 */

if (! function_exists('laravelCrmUnimportedCatches')) {
    /**
     * The catch types in $source that resolve to no class.
     *
     * @return array<int, array{line: int, type: string, resolved: string}>
     */
    function laravelCrmUnimportedCatches(string $source): array
    {
        $tokens = array_values(array_filter(
            token_get_all($source),
            fn ($token) => ! is_array($token) || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));

        $namespace = '';
        $imports = [];
        $braceDepth = 0;
        $problems = [];
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            // `{$x}` and `${x}` in a string open with a token of their own
            // but close with a plain `}`.
            if ($token === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $braceDepth++;
            } elseif ($token === '}') {
                $braceDepth--;
            }

            if (! is_array($token)) {
                continue;
            }

            if ($token[0] === T_NAMESPACE && isset($tokens[$i + 1][0]) && in_array($tokens[$i + 1][0], [T_STRING, T_NAME_QUALIFIED], true)) {
                $namespace = $tokens[$i + 1][1];
                $imports = [];

                continue;
            }

            // Class imports at the top level: `use A\B;`, `use A\B as C;`,
            // `use A\{B, C as D};`. A `use` inside a class body is a trait,
            // and `use function` / `use const` import no classes.
            if ($token[0] === T_USE && $braceDepth === 0) {
                $next = $tokens[$i + 1] ?? null;

                if (is_array($next) && in_array($next[0], [T_FUNCTION, T_CONST], true)) {
                    continue;
                }

                $prefix = '';
                $name = null;
                $alias = null;
                $expectAlias = false;

                for ($i++; $i < $count && $tokens[$i] !== ';'; $i++) {
                    $part = $tokens[$i];

                    if (is_array($part) && in_array($part[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                        if ($expectAlias) {
                            $alias = $part[1];
                            $expectAlias = false;
                        } else {
                            $name = ltrim($part[1], '\\');
                        }
                    } elseif (is_array($part) && $part[0] === T_AS) {
                        $expectAlias = true;
                    } elseif ($part === '{' || (is_array($part) && $part[0] === T_NS_SEPARATOR)) {
                        // `use A\{` tokenizes as `A`, `\`, `{` - the name so far is the group prefix.
                        if ($part === '{') {
                            $prefix = rtrim((string) $name, '\\').'\\';
                            $name = null;
                        }
                    } elseif ($part === ',' || $part === '}') {
                        if ($name !== null) {
                            $full = $prefix.$name;
                            $imports[strtolower($alias ?? substr($full, strrpos('\\'.$full, '\\')))] = $full;
                        }

                        $name = $alias = null;

                        if ($part === '}') {
                            $prefix = '';
                        }
                    }
                }

                if ($name !== null) {
                    $full = $prefix.$name;
                    $imports[strtolower($alias ?? substr($full, strrpos('\\'.$full, '\\')))] = $full;
                }

                continue;
            }

            if ($token[0] !== T_CATCH) {
                continue;
            }

            for ($i++; $i < $count && $tokens[$i] !== ')'; $i++) {
                $part = $tokens[$i];

                if (! is_array($part) || ! in_array($part[0], [T_STRING, T_NAME_QUALIFIED], true)) {
                    continue; // `(`, `|`, the variable, or a fully qualified name
                }

                $type = $part[1];
                $first = strtolower(explode('\\', $type)[0]);

                if (isset($imports[$first])) {
                    $resolved = $imports[$first].substr($type, strlen($first));
                } else {
                    $resolved = ltrim($namespace.'\\'.$type, '\\');
                }

                if (! class_exists($resolved) && ! interface_exists($resolved)) {
                    $problems[] = ['line' => $part[2], 'type' => $type, 'resolved' => $resolved];
                }
            }
        }

        return $problems;
    }
}

test('the scanner flags a catch of an unimported global class', function () {
    $problems = laravelCrmUnimportedCatches(<<<'PHP'
        <?php
        namespace VentureDrake\LaravelCrm\Services;

        try {} catch (Exception $e) {}
        PHP);

    expect($problems)->toHaveCount(1)
        ->and($problems[0]['resolved'])->toBe('VentureDrake\LaravelCrm\Services\Exception');
});

test('the scanner accepts imported, aliased, grouped, qualified and same-namespace catches', function () {
    $problems = laravelCrmUnimportedCatches(<<<'PHP'
        <?php
        namespace VentureDrake\LaravelCrm\Support;

        use Exception;
        use Illuminate\Contracts\Encryption\DecryptException as Undecryptable;
        use Illuminate\Validation\{ValidationException, Rule};
        use Illuminate\Database;
        use function strlen;

        class Example
        {
            use \Illuminate\Support\Traits\Macroable;

            public function run()
            {
                try {} catch (Exception | Undecryptable $e) {}
                try {} catch (ValidationException) {}
                try {} catch (Database\QueryException $e) {}
                try {} catch (\Throwable $e) {}
                try {} catch (XeroIntegration $e) {}
            }
        }
        PHP);

    expect($problems)->toBe([]);
});

test('the scanner catches the bug as it shipped in InvoiceService', function () {
    $problems = laravelCrmUnimportedCatches(<<<'PHP'
        <?php
        namespace VentureDrake\LaravelCrm\Services;

        use Dcblogdev\Xero\Facades\Xero;
        use Illuminate\Support\Facades\DB;

        class InvoiceService
        {
            protected function pushToXero($invoice): void
            {
                $label = "invoice {$invoice->id}";

                try {
                    Xero::invoices()->store([]);
                } catch (Exception $e) {
                    //
                }
            }
        }
        PHP);

    expect(array_column($problems, 'resolved'))->toBe(['VentureDrake\LaravelCrm\Services\Exception']);
});

test('the scanner flags each unresolvable type in a multi-catch', function () {
    $problems = laravelCrmUnimportedCatches(<<<'PHP'
        <?php
        namespace VentureDrake\LaravelCrm\Services;

        use RuntimeException;

        try {} catch (RuntimeException | Throwable | Missing\Thing $e) {}
        PHP);

    expect(array_column($problems, 'type'))->toBe(['Throwable', 'Missing\Thing']);
});

test('no catch in src/ names a class that does not resolve', function () {
    $root = realpath(__DIR__.'/../../src');
    $problems = [];

    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

    foreach ($files as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        $source = file_get_contents($file->getPathname());

        // A catch type that names a class from an optional package (Xero)
        // still has to resolve, so the package stays installed in dev.
        foreach (laravelCrmUnimportedCatches($source) as $problem) {
            $problems[] = sprintf(
                '%s:%d catches %s, which resolves to %s - import it or write \\%s',
                ltrim(str_replace($root, 'src', $file->getPathname()), '/'),
                $problem['line'],
                $problem['type'],
                $problem['resolved'],
                $problem['type'],
            );
        }
    }

    expect($problems)->toBe([]);
});
