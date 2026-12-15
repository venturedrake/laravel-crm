<?php

/*
 * Every CRM amount is stored as the amount x 100, whatever the currency, and
 * money() reads an integer in the currency's ISO minor units - so a stored
 * amount formatted with money() shows 100x too big in JPY and 10x too small
 * in KWD (issue #171). Stored amounts go through crm_money() instead.
 *
 * This fails the build for a bare money( call under src/ or resources/, so a
 * new view cannot bring the bug back. The Alpine $money( input mask and the
 * money_* helpers are not calls to money(), and comments are ignored.
 */

use Symfony\Component\Finder\Finder;

test('no view or class formats a stored amount with money()', function () {
    $root = dirname(__DIR__, 2);

    // The one place money() is meant to be called, on an amount already
    // rescaled to the currency's minor units.
    $allowed = [
        'src/Support/Money.php',
    ];

    $offenders = [];

    foreach (Finder::create()->files()->in([$root.'/src', $root.'/resources'])->name('*.php') as $file) {
        $path = str_replace($root.'/', '', $file->getPathname());

        if (in_array($path, $allowed, true)) {
            continue;
        }

        $source = $file->getContents();

        if (str_ends_with($path, '.blade.php')) {
            $source = preg_replace('/\{\{--.*?--\}\}/s', '', $source);
        } else {
            $source = collect(token_get_all($source))
                ->reject(fn ($token) => is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true))
                ->map(fn ($token) => is_array($token) ? $token[1] : $token)
                ->implode('');
        }

        foreach (preg_split('/\R/', $source) as $number => $line) {
            if (preg_match('/(?<![\w$>:\\\\@])money\s*\(/', $line)) {
                $offenders[] = $path.':'.($number + 1).': '.trim($line);
            }
        }
    }

    expect($offenders)->toBe([], "Use crm_money() for a stored amount, not money():\n".implode("\n", $offenders));
});
