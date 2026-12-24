<?php

// For tests/plans.php: a panel with the files next to this one, a stand-in for \Plans\Plans, and requests as a person.
declare(strict_types=1);

namespace Plans {
    /** Set by the test: what the stand-in answers. */
    final class Plans
    {
        public static bool $open = true;

        /** @var array<string, mixed> */
        public static array $limits = [];

        public static function open(string $extension, mixed $server): bool
        {
            return self::$open;
        }

        public static function limit(string $extension, mixed $server, string $key): mixed
        {
            if (array_key_exists($key, self::$limits)) {
                return self::$limits[$key];
            }

            return json_decode((string) file_get_contents(__DIR__.'/../plans.json'), true)['limits'][$key]['default'];
        }
    }
}

namespace {
    use Illuminate\Contracts\Http\Kernel;
    use Illuminate\Http\Request;
    use Pterodactyl\Services\Extensions\ExtensionRepository;

    require '/app/vendor/autoload.php';
    // The files next to this one, not the ones that are installed. Loaded before the panel starts, so that it cannot load the others first.
    $manifest = json_decode((string) file_get_contents(__DIR__.'/../extension.json'), true);
    foreach ($manifest['autoload'] as $namespace => $folder) {
        $root = __DIR__.'/../'.rtrim($folder, '/').'/';
        spl_autoload_register(function (string $class) use ($namespace, $root): void {
            if (str_starts_with($class, $namespace) && is_file($file = $root.str_replace('\\', '/', substr($class, strlen($namespace))).'.php')) {
                require $file;
            }
        }, prepend: true);
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
            class_exists($namespace.str_replace(['/', '.php'], ['\\', ''], substr($file->getPathname(), strlen($root))));
        }
    }
    $app = require '/app/bootstrap/app.php';
    $kernel = $app->make(Kernel::class);
    $kernel->bootstrap();
    $app->instance('request', Request::create('/'));
    $app->bind(Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, fn () => new class
    {
        public function handle($request, $next)
        {
            return $next($request);
        }
    });

    /** Whether the panel has Plans: the stand-in counts only then. */
    function installed(bool $there): void
    {
        $enabled = app(ExtensionRepository::class)->enabled();
        $there ? $enabled->put('plans', true) : $enabled->forget('plans');
    }

    $wrong = $asked = 0;
    function is(string $what, mixed $want, mixed $got): void
    {
        $GLOBALS['asked']++;
        if ($want !== $got) {
            $GLOBALS['wrong']++;
            echo "WRONG $what: wanted ", json_encode($want), ', got ', json_encode($got), "\n";
        }
    }

    /** @return array{int, mixed} */
    function ask(mixed $user, string $method, string $url, array $body = []): array
    {
        global $app, $kernel;
        $app->forgetScopedInstances();
        $request = Request::create($url, $method, $method === 'GET' ? $body : [], server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: $method === 'GET' ? null : json_encode($body));
        $app->instance('request', $request);
        $app['auth']->forgetGuards();
        $app['auth']->guard('web')->setUser($user->fresh());
        $response = $kernel->handle($request);

        return [$response->getStatusCode(), json_decode((string) $response->getContent(), true)];
    }

    function done(): never
    {
        echo "{$GLOBALS['asked']} asked, {$GLOBALS['wrong']} wrong\n";
        exit($GLOBALS['wrong'] === 0 ? 0 : 1);
    }
}

namespace {
    /** The same test script twice at the same moment, as `<script> one <arguments>`; what each printed last. @return list<string> */
    function twice(string $script, array $arguments): array
    {
        $start = microtime(true) + 10;
        $running = [];
        foreach ([1, 2] as $one) {
            $process = proc_open([PHP_BINARY, $script, 'one', (string) $start, ...array_map('strval', $arguments)], [1 => ['pipe', 'w']], $pipes);
            $running[] = [$process, $pipes[1]];
        }

        return array_map(function (array $one): string {
            $out = trim((string) stream_get_contents($one[1]));
            proc_close($one[0]);

            return (string) strrchr("\n".$out, "\n") === '' ? '' : trim((string) strrchr("\n".$out, "\n"));
        }, $running);
    }
}
