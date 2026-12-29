<?php

use Forest\Kernel\Modules;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Broadcasting\ShouldRescue;

$layers = fn (string $module) => array_map(
    fn (string $layer) => "Forest\\{$module}\\{$layer}",
    Modules::PRIVATE_LAYERS,
);

foreach (Modules::ALL as $module) {
    $others = array_values(array_diff(Modules::ALL, [$module]));

    arch("{$module} only uses other modules' Contracts and Events")
        ->expect("Forest\\{$module}")
        ->not->toUse(array_merge(...array_map($layers, $others)));
}

arch('app/ glue does not reach into module internals')
    ->expect('App')
    ->not->toUse(array_merge(...array_map($layers, Modules::ALL)));

arch('Kernel depends on no module')
    ->expect('Forest\Kernel')
    ->not->toUse(array_map(fn ($m) => "Forest\\{$m}", Modules::ALL));

// Report + wanted stack + config in, decisions out: unit-testable without the framework, the database or an agent.
arch('the machine-check decision engine is pure')
    ->expect('Forest\Servers\Domain\MachineCheck')
    ->not->toUse(['Illuminate', 'Forest\Fleet', 'Forest\Servers\Application', 'Forest\Servers\Infrastructure', 'Forest\Servers\Domain\Models', 'config', 'app', 'now']);

arch('no debugging leftovers')
    ->expect(['dd', 'dump', 'ray', 'var_dump'])
    ->not->toBeUsed();

// A live-UI broadcast failing (e.g. Reverb down) must never abort the domain work that fired it.
test('synchronous broadcasts are rescued', function () {
    $offenders = [];

    foreach (glob(dirname(__DIR__, 2).'/modules/*/src/Events/*.php') as $file) {
        $class = 'Forest\\'.basename(dirname($file, 3)).'\\Events\\'.basename($file, '.php');

        if (is_subclass_of($class, ShouldBroadcastNow::class)
            && ! is_subclass_of($class, ShouldRescue::class)) {
            $offenders[] = $class;
        }
    }

    expect($offenders)->toBe([]);
});

$declaredClasses = function (array $shortNames): array {
    $root = dirname(__DIR__, 2);
    $found = [];

    foreach (['app', 'modules'] as $dir) {
        $base = "{$root}/{$dir}";

        if (! is_dir($base)) {
            continue;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS),
        );

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $tokens = token_get_all((string) file_get_contents($file->getPathname()));
            $namespace = '';
            $count = count($tokens);

            for ($i = 0; $i < $count; $i++) {
                $token = $tokens[$i];

                if (! is_array($token)) {
                    continue;
                }

                if ($token[0] === T_NAMESPACE) {
                    if ($i + 1 < $count && is_array($tokens[$i + 1]) && $tokens[$i + 1][0] === T_NS_SEPARATOR) {
                        continue;
                    }

                    $name = '';

                    for ($j = $i + 1; $j < $count; $j++) {
                        if ($tokens[$j] === ';' || $tokens[$j] === '{') {
                            $namespace = trim($name, '\\');
                            break;
                        }

                        if (! is_array($tokens[$j])) {
                            break;
                        }

                        if (in_array($tokens[$j][0], [T_NAME_QUALIFIED, T_STRING, T_NS_SEPARATOR], true)) {
                            $name .= $tokens[$j][1];
                        } elseif (! in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                            break;
                        }
                    }

                    continue;
                }

                if ($token[0] !== T_CLASS) {
                    continue;
                }

                // Skip `Foo::class` class-name constants.
                $prev = null;

                for ($j = $i - 1; $j >= 0; $j--) {
                    if (is_array($tokens[$j]) && in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                        continue;
                    }

                    $prev = $tokens[$j];
                    break;
                }

                if (is_array($prev) && $prev[0] === T_DOUBLE_COLON) {
                    continue;
                }

                for ($j = $i + 1; $j < $count; $j++) {
                    if (is_array($tokens[$j]) && in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                        continue;
                    }

                    if (is_array($tokens[$j]) && $tokens[$j][0] === T_STRING && in_array($tokens[$j][1], $shortNames, true)) {
                        $found[] = $namespace !== '' ? "{$namespace}\\{$tokens[$j][1]}" : $tokens[$j][1];
                    }

                    break;
                }
            }
        }
    }

    sort($found);

    return $found;
};

test('no duplicate SigV4 signer classes exist outside Kernel', function () use ($declaredClasses) {
    $offenders = array_values(array_diff(
        $declaredClasses(['SigV4Signer', 'SigV4Presigner']),
        ['Forest\Kernel\Support\Aws\SigV4Signer'],
    ));

    expect($offenders)->toBe([]);
});

test('no duplicate PayloadHash classes exist outside Kernel', function () use ($declaredClasses) {
    $offenders = array_values(array_diff(
        $declaredClasses(['PayloadHash']),
        ['Forest\Kernel\Support\PayloadHash'],
    ));

    expect($offenders)->toBe([]);
});

test('no RecordingAgentGateway files exist under modules/*/tests', function () {
    $root = dirname(__DIR__, 2);
    $offenders = [];

    foreach (glob("{$root}/modules/*/tests", GLOB_ONLYDIR) ?: [] as $testsDir) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($testsDir, FilesystemIterator::SKIP_DOTS),
        );

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->isFile() && str_contains($file->getFilename(), 'RecordingAgentGateway')) {
                $offenders[] = ltrim(str_replace($root, '', $file->getPathname()), '/');
            }
        }
    }

    sort($offenders);

    expect($offenders)->toBe([]);
});
