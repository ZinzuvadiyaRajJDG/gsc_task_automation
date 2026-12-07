<?php

use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

/*
 * ONE-TIME web installer for hosts without a terminal (cPanel without SSH). NOT part of the release zip.
 *
 * HOW TO USE
 *  1. Change SETUP_TOKEN below to a long random string (20+ characters) BEFORE uploading.
 *  2. Upload this file into the app's public/ folder as  setup.php  (next to index.php).
 *  3. Open  https://YOUR-DOMAIN/setup.php?token=YOUR_TOKEN  and press the buttons in order.
 *  4. Press "Finish and delete this file". If it cannot delete itself, delete public/setup.php in File Manager.
 *
 * It runs only the commands listed below. It never prints .env values or passwords.
 */
const SETUP_TOKEN = 'CHANGE-ME-TO-A-LONG-RANDOM-STRING';

// ---------------------------------------------------------------------------------------------------------------------
@set_time_limit(300);
header('X-Robots-Tag: noindex');
header('Cache-Control: no-store');

function h(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}
function stop(string $msg, int $code = 403): never
{
    http_response_code($code);
    echo '<!doctype html><meta charset="utf-8"><title>Setup</title><p style="font:16px sans-serif">'.h($msg).'</p>';
    exit;
}

if (strlen(SETUP_TOKEN) < 20 || SETUP_TOKEN === 'CHANGE-ME-TO-A-LONG-RANDOM-STRING') {
    stop('Setup is disabled: edit SETUP_TOKEN inside this file (20+ random characters) and upload it again.');
}
$given = (string) ($_POST['token'] ?? $_GET['token'] ?? '');
if (! hash_equals(SETUP_TOKEN, $given)) {
    sleep(2);
    stop('Forbidden.');
}

$root = dirname(__DIR__);
if (! is_file($root.'/vendor/autoload.php') || ! is_file($root.'/bootstrap/app.php')) {
    stop('Cannot find the application one folder above this file (expected '.basename($root).'/vendor and bootstrap). Upload this file into the public/ folder.', 500);
}

$action = (string) ($_POST['action'] ?? '');
$out = '';
$ok = null;

function boot(string $root)
{
    require_once $root.'/vendor/autoload.php';
    $app = require $root.'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();

    return $app;
}

function artisan(string $cmd, array $args = []): string
{
    $code = Artisan::call($cmd, $args);
    $text = trim(Artisan::output());

    return "$ php artisan $cmd".($args ? ' '.implode(' ', array_map(fn ($k, $v) => is_bool($v) ? $k : "$k=$v", array_keys($args), $args)) : '')."\n".($text !== '' ? $text."\n" : '')."(exit code $code)\n";
}

try {
    if ($action === 'check') {
        $need = ['mbstring', 'openssl', 'pdo_mysql', 'tokenizer', 'xml', 'ctype', 'json', 'fileinfo', 'curl', 'bcmath'];
        $out .= 'PHP version: '.PHP_VERSION.(version_compare(PHP_VERSION, '8.3.0', '>=') ? "  OK\n" : "  TOO OLD - set PHP 8.3 in MultiPHP Manager\n");
        foreach ($need as $e) {
            $out .= sprintf("ext %-10s %s\n", $e, extension_loaded($e) ? 'OK' : 'MISSING');
        }
        foreach (['storage', 'storage/logs', 'storage/framework', 'bootstrap/cache'] as $d) {
            $out .= sprintf("writable %-18s %s\n", $d, is_writable($root.'/'.$d) ? 'OK' : 'NOT WRITABLE (set permissions 755/775)');
        }
        $out .= '.env file: '.(is_file($root.'/.env') ? "present\n" : "MISSING - copy .env.example to .env and fill it in\n");
        $ok = true;
    } elseif ($action === 'key') {
        boot($root);
        $out .= config('app.key') ? "An application key already exists; not changing it (changing it would break stored secrets).\n" : artisan('key:generate', ['--force' => true]);
        $ok = true;
    } elseif ($action === 'migrate') {
        boot($root);
        $out .= artisan('migrate', ['--force' => true]);
        $ok = true;
    } elseif ($action === 'seed') {
        boot($root);
        $out .= artisan('db:seed', ['--force' => true]);
        $ok = true;
    } elseif ($action === 'admin') {
        boot($root);
        if (User::where('role', User::ROLE_ADMIN)->exists()) {
            $out .= "An administrator already exists. Nothing created.\n";
            $ok = true;
        } else {
            $v = Validator::make(
                ['name' => $_POST['name'] ?? '', 'email' => strtolower(trim((string) ($_POST['email'] ?? ''))), 'password' => $_POST['password'] ?? '', 'password_confirmation' => $_POST['password_confirmation'] ?? ''],
                ['name' => 'required|max:120', 'email' => 'required|email|unique:users,email', 'password' => ['required', 'confirmed', Password::min(12)->letters()->mixedCase()->numbers()]],
            );
            if ($v->fails()) {
                $out .= implode("\n", $v->errors()->all())."\n";
                $ok = false;
            } else {
                User::create(['name' => $_POST['name'], 'email' => strtolower(trim($_POST['email'])), 'password' => $_POST['password'], 'role' => User::ROLE_ADMIN, 'is_active' => true]);
                $out .= 'Administrator '.strtolower(trim($_POST['email']))." created.\n";
                $ok = true;
            }
        }
    } elseif ($action === 'cache') {
        boot($root);
        $out .= artisan('config:cache').artisan('route:cache').artisan('view:cache');
        $ok = true;
    } elseif ($action === 'clear') {
        boot($root);
        $out .= artisan('optimize:clear');
        $ok = true;
    } elseif ($action === 'finish') {
        if (@unlink(__FILE__)) {
            stop('This setup file has been deleted. Open the site and sign in. You are done with setup.', 200);
        }
        $out .= "Could not delete this file automatically. DELETE public/setup.php in cPanel File Manager NOW.\n";
        $ok = false;
    }
} catch (Throwable $e) {
    $ok = false;
    $msg = preg_replace('/(password|secret|key|token)=\S+/i', '$1=[hidden]', $e->getMessage());
    $out .= 'ERROR: '.get_class($e).': '.mb_substr($msg, 0, 600)."\n";
}
$t = h(SETUP_TOKEN);
$btn = fn (string $a, string $label) => '<form method="post" style="display:inline"><input type="hidden" name="token" value="'.$t.'"><input type="hidden" name="action" value="'.$a.'"><button>'.h($label).'</button></form>';
?><!doctype html>
<meta charset="utf-8"><meta name="robots" content="noindex"><title>One-time setup</title>
<style>body{font:15px/1.5 system-ui,sans-serif;max-width:760px;margin:2rem auto;padding:0 1rem}button{padding:.5rem .9rem;margin:.2rem .2rem .2rem 0;cursor:pointer}pre{background:#111;color:#eee;padding:1rem;overflow:auto;white-space:pre-wrap}input{padding:.4rem;margin:.2rem 0;width:100%;box-sizing:border-box}.ok{color:#0a7}.bad{color:#c00}</style>
<h1>One-time setup</h1>
<p>Run the steps in order. Edit <code>.env</code> first (database details, APP_URL).</p>
<ol>
<li><?= $btn('check', '1. Check server') ?></li>
<li><?= $btn('key', '2. Generate app key') ?></li>
<li><?= $btn('migrate', '3. Create database tables') ?></li>
<li><?= $btn('seed', '4. Add default data') ?></li>
<li>5. Create the administrator:
<form method="post"><input type="hidden" name="token" value="<?= $t ?>"><input type="hidden" name="action" value="admin">
<input name="name" placeholder="Full name" required><input name="email" type="email" placeholder="Email" required>
<input name="password" type="password" placeholder="Password (12+ chars, upper+lower case, number)" required autocomplete="new-password"><input name="password_confirmation" type="password" placeholder="Repeat password" required autocomplete="new-password">
<button>Create administrator</button></form></li>
<li><?= $btn('cache', '6. Optimise (cache config, routes, views)') ?> <?= $btn('clear', 'Clear caches (use after editing .env)') ?></li>
<li><?= $btn('finish', '7. Finish and DELETE this file') ?></li>
</ol>
<?php if ($out !== '') { ?><h3 class="<?= $ok ? 'ok' : 'bad' ?>"><?= $ok ? 'Done' : 'Problem' ?></h3><pre><?= h($out) ?></pre><?php } ?>
