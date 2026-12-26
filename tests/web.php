<?php

// The web step: it goes to the address that was checked and nowhere else, and no answer is too much for it.
// docker exec <panel> php <here>/tests/web.php   (as root: the name test rewrites /etc/hosts of the panel and puts it back).
// Needs the internet for example.com. Nothing of the panel is changed or read.
declare(strict_types=1);

use Automation\Refused;
use Automation\Web;

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$here = dirname(__DIR__).'/php';
$mode = $argv[1] ?? 'all';

/** A small TLS server on this computer that answers badly in every way. It writes down what was asked. */
if ($mode === 'server') {
    [, , $port, $pem, $log] = $argv;
    $server = stream_socket_server("tls://127.0.0.1:$port", $code, $problem, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(['ssl' => ['local_cert' => $pem]]));
    for ($until = time() + 120; time() < $until;) {
        $line = @stream_socket_accept($server, 5);
        if ($line === false) {
            continue;
        }
        $path = explode(' ', (string) fgets($line))[1] ?? '';
        while (! in_array(fgets($line), ["\r\n", false], true)) {
        }
        file_put_contents($log, "$path\n", FILE_APPEND);
        $say = fn (string $text): bool => @fwrite($line, $text) === strlen($text);
        match ($path) {
            '/redirect' => $say("HTTP/1.1 302 Found\r\nLocation: /second\r\nContent-Length: 0\r\nConnection: close\r\n\r\n"),
            '/giant', '/endless' => (function () use ($say, $path): void {
                $say("HTTP/1.1 200 OK\r\n".($path === '/giant' ? 'Content-Length: 8589934592' : 'Connection: close')."\r\n\r\n");
                for ($sent = 0; $sent < 3000 && $say(str_repeat('x', 65536)); $sent++) {
                }
            })(),
            '/headers' => (function () use ($say): void {
                $say("HTTP/1.1 200 OK\r\n");
                for ($sent = 0; $sent < 100000 && $say("X-More: ".str_repeat('y', 900)."\r\n"); $sent++) {
                }
            })(),
            '/silent' => sleep(14),
            default => $say("HTTP/1.1 204 No Content\r\nConnection: close\r\n\r\n"),
        };
        @fclose($line);
    }
    exit;
}

$asked = $wrong = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$asked, &$wrong): void {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what: wanted ".json_encode($want).', got '.json_encode($got)."\n";
    }
};
$call = function (string $url, string $method = 'GET'): int|string {
    try {
        return Web::call(['url' => $url, 'method' => $method, 'body' => ''], ['server' => 'x']);
    } catch (Refused $no) {
        return $no->getMessage();
    }
};
foreach (['Refused', 'Web'] as $name) {
    require_once "$here/$name.php";
}

if ($mode === 'local') {
    // The real Outside, with two things changed so that a server on this computer can be asked: it counts as public, and its own certificate is taken.
    $source = str_replace(['declare(strict_types=1);', '! self::isPublic($address)', "'proxy' => '',"], ['', 'false', "'proxy' => '', 'verify' => false,"], (string) file_get_contents("$here/Outside.php"), $changed);
    eval(substr($source, 5));
    [$port, $log] = [(int) $argv[2], $argv[3]];
    $from = fn (string $path, string $method = 'GET'): int|string => $call("https://127.0.0.1:$port$path", $method);
    $is('an ordinary answer', 204, $from('/'));
    $is('a redirect is not followed', [302, 0], [$from('/redirect'), substr_count((string) file_get_contents($log), '/second')]);
    foreach (['/giant', '/endless'] as $path) {
        $before = memory_get_peak_usage();
        $start = microtime(true);
        $is("$path: the number is enough", 200, $from($path));
        $is("$path: no memory and no waiting", [true, true], [memory_get_peak_usage() - $before < 4_000_000, microtime(true) - $start < 5]);
    }
    $is('a giant answer to a POST', 200, $from('/giant', 'POST'));
    foreach (['/headers', '/silent'] as $path) {
        $start = microtime(true);
        $is("$path ends", 'no_answer', $from($path));
        $is("$path within its time", true, microtime(true) - $start < 13);
    }
    echo "$asked $wrong\n";
    exit;
}

require_once "$here/Outside.php";

// A name that says one address when it is checked and another one when it is connected to: DNS says the real one, the hosts file of
// the computer says this computer. Who binds to the checked address never comes here.
$port = random_int(46000, 46999);
$trap = stream_socket_server("tcp://127.0.0.1:$port");
$hosts = (string) file_get_contents('/etc/hosts');
register_shutdown_function(fn () => file_put_contents('/etc/hosts', $hosts));
$is('the hosts file can be written', true, file_put_contents('/etc/hosts', $hosts."127.0.0.1 example.com\n") !== false);
$is('this computer now calls itself example.com', '127.0.0.1', gethostbyname('example.com'));
$call("https://example.com:$port/");
$is('nothing came to the other address', false, @stream_socket_accept($trap, 1) !== false);
$is('the checked address answers', 200, $call('https://example.com/'));
file_put_contents('/etc/hosts', $hosts);

foreach (['https://localhost/', 'https://127.0.0.1/', 'https://[::1]/', 'https://10.0.0.1/', 'https://ex%61mple.com/', 'https://bücher.example/', 'https://example.com@127.0.0.1/', 'http://example.com/'] as $url) {
    $is("refused: $url", 'outside', $call($url));
}
$is('a dot at the end is the same name', 200, $call('https://Example.COM./'));

// The rest against a server here, in a process of its own for each side.
$dir = sys_get_temp_dir().'/automation-web-'.getmypid();
mkdir($dir);
$key = openssl_pkey_new(['private_key_bits' => 2048]);
openssl_x509_export(openssl_csr_sign(openssl_csr_new(['commonName' => '127.0.0.1'], $key), null, $key, 1), $cert);
openssl_pkey_export($key, $private);
file_put_contents("$dir/pem", $cert.$private);
file_put_contents("$dir/log", '');
$local = random_int(45000, 45999);
$server = proc_open([PHP_BINARY, __FILE__, 'server', (string) $local, "$dir/pem", "$dir/log"], [], $pipes);
usleep(800_000);
$out = [];
exec(implode(' ', array_map('escapeshellarg', [PHP_BINARY, __FILE__, 'local', (string) $local, "$dir/log"])).' 2>&1', $out);
proc_terminate($server);
foreach (['pem', 'log'] as $name) {
    unlink("$dir/$name");
}
rmdir($dir);
$counted = array_pop($out);
echo implode("\n", $out).($out ? "\n" : '');
if (preg_match('/^(\d+) (\d+)$/', (string) $counted, $found)) {
    $asked += (int) $found[1];
    $wrong += (int) $found[2];
} else {
    $is('the second half ran', true, $counted);
}
echo "$asked asked, ".($wrong ? "$wrong wrong" : 'all as wanted')."\n";
exit($wrong ? 1 : 0);
