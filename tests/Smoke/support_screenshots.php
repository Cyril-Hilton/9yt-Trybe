<?php

/** Run: php tests/Smoke/support_screenshots.php. Memory DB, array mail, private temp files. */

use App\Http\Controllers\ChatController;
use App\Models\Admin;
use App\Models\ChatMessage;
use App\Models\Company;
use App\Models\User;
use App\Services\SupportChatService;
use App\Services\SupportScreenshotService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'CACHE_STORE' => 'array', 'MAIL_MAILER' => 'array', 'SESSION_DRIVER' => 'array', 'LOG_CHANNEL' => 'null'] as $key => $value) {
    putenv($key.'='.$value);
}
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array', 'session.driver' => 'array', 'mail.default' => 'array', 'mail.from.address' => 'support@example.test', 'logging.default' => 'null', 'services.support_agent.enabled' => true]);
DB::purge();
Http::preventStrayRequests();
$temp = sys_get_temp_dir().'/trybe-support-test-'.Str::uuid();
mkdir($temp, 0700, true);
$app->useStoragePath($temp);
$checks = 0;
$check = function (bool $condition, string $label) use (&$checks): void {
    if (! $condition) {
        throw new RuntimeException('FAIL: '.$label);
    } $checks++;
};
$check(DB::connection()->getDatabaseName() === ':memory:', 'database must be isolated');
foreach (['users', 'companies'] as $table) {
    Schema::create($table, function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->string('email');
    });
}
(require $root.'/database/migrations/2025_12_11_101057_create_chat_messages_table.php')->up();
(require $root.'/database/migrations/2026_12_06_160000_add_private_screenshots_to_chat_messages.php')->up();
(require $root.'/database/migrations/2026_12_06_130000_create_operations_agent_tables.php')->up();
$image = imagecreatetruecolor(40, 30);
imagefill($image, 0, 0, imagecolorallocate($image, 230, 230, 230));
ob_start();
imagepng($image);
$png = ob_get_clean();
imagedestroy($image);
file_put_contents($temp.'/input.png', $png.'SECRET_METADATA<script>payload</script>');
$upload = fn () => new UploadedFile($temp.'/input.png', 'private-original-name.png', 'image/png', null, true);
$session = app('session')->driver();
$session->start();
$request = function (array $payload, ?UploadedFile $file = null) use ($app, $session): Request {
    $request = Request::create('/chat/send', 'POST', $payload, [], $file ? ['screenshot' => $file] : []);
    $request->headers->set('Accept', 'application/json');
    $request->setLaravelSession($session);
    $app->instance('request', $request);

    return $request;
};
$controller = app(ChatController::class);
$support = app(SupportChatService::class);
$screenshots = app(SupportScreenshotService::class);
try {
    $response = $controller->store($request(['name' => 'Guest', 'email' => 'guest@example.test'], $upload()), $support, $screenshots)->getData(true);
    $message = ChatMessage::findOrFail($response['chat']['id']);
    $check($response['success'] && $response['chat']['has_screenshot'] && $response['chat']['screenshot_url'] === '/chat/'.$message->id.'/screenshot', 'screenshot-only support request is saved with protected link');
    $check(! str_contains(json_encode($response), $message->screenshot_path) && ! array_key_exists('diagnostic_summary', $response['chat']), 'private filename and internal diagnostic notes are excluded');
    $check($message->status === 'pending' && $message->diagnostic_status === 'needs_review', 'screenshot case remains pending for human review');
    $check(str_contains($message->admin_reply, 'image has not been analysed automatically') && ! str_contains($message->admin_reply, 'minutes'), 'reply is transparent about review without a false deadline');
    $fileResponse = $controller->screenshot($message->id, $screenshots);
    $path = $fileResponse->getFile()->getPathname();
    $bytes = file_get_contents($path);
    $check(str_starts_with($path, $temp.'/app/private/support-screenshots/') && ! str_contains($path, '/public/'), 'sanitized image is stored outside public storage');
    $check(! str_contains($bytes, 'SECRET_METADATA') && ! str_contains($bytes, '<script>') && getimagesize($path)[0] === 40, 'fresh GD encoding removes original metadata and appended payload');
    $check((fileperms($path) & 0077) === 0, 'image filesystem permissions are private');
    $check(str_contains($fileResponse->headers->get('Cache-Control'), 'no-store') && $fileResponse->headers->get('X-Content-Type-Options') === 'nosniff', 'private image response cannot be cached or MIME-sniffed');
    $check($fileResponse->headers->get('Content-Type') === 'image/png', 'attachment is served only as its sanitized image type');
    $guestSession = $session->getId();
    $session->setId(Str::random(40));
    try {
        $controller->screenshot($message->id, $screenshots);
        $check(false, 'another guest must not view screenshot');
    } catch (HttpException $exception) {
        $check($exception->getStatusCode() === 404, 'another guest cannot discover private attachment');
    }
    $session->setId($guestSession);

    DB::table('users')->insert([['id' => 1, 'name' => 'Member', 'email' => 'member@example.test'], ['id' => 2, 'name' => 'Other', 'email' => 'other@example.test']]);
    auth()->setUser(User::findOrFail(1));
    $member = $controller->store($request(['message' => 'Search is broken SECRET_CUSTOMER_BODY'], $upload()), $support, $screenshots)->getData(true)['chat'];
    $check($controller->screenshot($member['id'], $screenshots)->getStatusCode() === 200, 'member can access own screenshot');
    auth()->setUser(User::findOrFail(2));
    try {
        $controller->screenshot($member['id'], $screenshots);
        $check(false, 'different member must not access screenshot');
    } catch (HttpException $exception) {
        $check($exception->getStatusCode() === 404, 'different member cannot access screenshot');
    }
    auth()->forgetUser();
    DB::table('companies')->insert(['id' => 1, 'name' => 'Organiser', 'email' => 'organiser@example.test']);
    auth('company')->setUser(Company::findOrFail(1));
    $company = $controller->store($request(['message' => 'The page is blank'], $upload()), $support, $screenshots)->getData(true)['chat'];
    $check($controller->screenshot($company['id'], $screenshots)->getStatusCode() === 200, 'organisation can access own screenshot');
    try {
        $controller->screenshot($member['id'], $screenshots);
        $check(false, 'organisation cannot access another account');
    } catch (HttpException $exception) {
        $check($exception->getStatusCode() === 404, 'organisation cannot access member attachment');
    }
    auth('company')->forgetUser();
    auth('admin')->setUser((new Admin)->forceFill(['id' => 99, 'name' => 'Reviewer', 'email' => 'reviewer@example.test']));
    $check($controller->screenshot($member['id'], $screenshots)->getStatusCode() === 200, 'authenticated support admin can review attachment');
    $original = $message->screenshot_path;
    $message->update(['screenshot_path' => '../../.env']);
    try {
        $controller->screenshot($message->id, $screenshots);
        $check(false, 'path traversal must be rejected');
    } catch (HttpException $exception) {
        $check($exception->getStatusCode() === 404, 'stored path traversal cannot expose another file');
    }
    $message->update(['screenshot_path' => $original]);
    $incidents = json_encode(DB::table('operations_incidents')->get());
    $check(DB::table('operations_incidents')->count() === 3 && ! str_contains($incidents, 'SECRET_CUSTOMER_BODY') && ! str_contains($incidents, '@example.test') && ! str_contains($incidents, 'private-original-name'), 'diagnostic incidents contain case references without customer content');

    $invalid = [
        'svg.png' => '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
        'broken.png' => 'not an image', 'huge.png' => $png.str_repeat('x', SupportScreenshotService::MAX_BYTES),
    ];
    $bomb = substr_replace($png, pack('N', 5000).pack('N', 3000), 16, 8);
    $bomb = substr_replace($bomb, hash('crc32b', substr($bomb, 12, 17), true), 29, 4);
    $invalid['pixels.png'] = $bomb;
    foreach ($invalid as $name => $content) {
        file_put_contents($temp.'/'.$name, $content);
        try {
            $screenshots->store(new UploadedFile($temp.'/'.$name, $name, 'image/png', null, true));
            $check(false, 'unsafe screenshot must be rejected');
        } catch (ValidationException $exception) {
            $check(isset($exception->errors()['screenshot']), 'unsafe/oversize screenshot rejected: '.$name);
        }
    }
    $check(count(Http::recorded()) === 0, 'no screenshot or message is sent to an external image or vision provider');
    $check(! str_contains(file_get_contents($root.'/public/js/support-chat.js'), 'innerHTML'), 'conversation rendering does not interpret message HTML');
    $check(substr_count(file_get_contents($root.'/resources/views/layouts/app.blade.php'), "@include('components.support-chat')") === 1 && substr_count(file_get_contents($root.'/resources/views/layouts/company.blade.php'), "@include('components.support-chat')") === 1 && substr_count(file_get_contents($root.'/resources/views/welcome.blade.php'), "@include('components.support-chat')") === 1, 'landing, public and organisation views share one chat component');
    echo "PASS {$checks} private screenshot checks. Memory database, array mail and private temporary files only.\n";
} finally {
    (new Filesystem)->deleteDirectory($temp);
}
