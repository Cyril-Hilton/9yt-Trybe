<?php
// Isolated mailbox failure modes. Namespace-local shims keep the production IMAP
// extension installed or absent and never open a socket.
namespace App\Services {
    function imap_timeout(...$args) { return true; }
    function imap_open(...$args) { return $GLOBALS['fixture'] === 'login' ? false : new \stdClass; }
    function imap_close(...$args) { $GLOBALS['closed']++; return true; }
    function imap_search(...$args) { $GLOBALS['searched'] = true; return in_array($GLOBALS['fixture'], ['empty', 'read'], true) ? false : [1]; }
    function imap_errors() { return $GLOBALS['fixture'] === 'read' && $GLOBALS['searched'] ? ['private upstream error'] : false; }
    function imap_fetch_overview(...$args) {
        return $GLOBALS['fixture'] === 'overview' ? false : [(object) ['subject' => 'Ticket question', 'from' => 'sender@example.test', 'message_id' => '<customer@fixture.test>']];
    }
    function imap_mime_header_decode($value) { return [(object)['text'=>$value,'charset'=>'default']]; }
    function imap_rfc822_parse_adrlist(...$args) { return [(object) ['mailbox' => 'sender', 'host' => 'example.test']]; }
    function imap_fetchheader(...$args) { return $GLOBALS['fixture'] === 'headers' ? false : 'Subject: Ticket question'; }
    function imap_fetchstructure(...$args) { return $GLOBALS['fixture'] === 'structure' ? false : (object)['subtype'=>'plain','type'=>0]; }
    function imap_body(...$args) { return $GLOBALS['fixture'] === 'body' ? false : 'Where are my tickets?'; }
}
namespace {
    use App\Models\SupportInboxMessage;
    use App\Services\SupportInboxService;
    use Illuminate\Contracts\Console\Kernel;
    use Illuminate\Support\Facades\DB;
    use Illuminate\Support\Facades\Http;

    require dirname(__DIR__, 2).'/vendor/autoload.php';
    $app = require dirname(__DIR__, 2).'/bootstrap/app.php'; $app->make(Kernel::class)->bootstrap();
    set_exception_handler(static function (Throwable $failure) { fwrite(STDERR, $failure->getMessage()."\n"); exit(1); });
    foreach (['IMAP_OPENTIMEOUT', 'IMAP_READTIMEOUT', 'IMAP_WRITETIMEOUT', 'IMAP_CLOSETIMEOUT', 'OP_READONLY', 'SE_UID', 'FT_UID'] as $name) {
        if (!defined($name)) define($name, 1);
    }
    config(['database.default'=>'sqlite','database.connections.sqlite.database'=>':memory:', 'cache.default'=>'array','mail.default'=>'array','mail.from.address'=>'support@example.test']);
    DB::purge(); Http::preventStrayRequests();
    (require database_path('migrations/2026_09_16_170000_create_support_inbox_messages_table.php'))->up();
    $service = new class(app(App\Services\SupportKnowledgeService::class)) extends SupportInboxService {
        public function replyTo(SupportInboxMessage $message): bool {
            if ($GLOBALS['fixture'] === 'send') { $message->update(['status' => 'reply_failed']); return false; }
            throw new \RuntimeException('Unexpected mail attempt');
        }
    };
    $process = new ReflectionMethod($service, 'processMailbox');
    foreach (['empty'=>'ok', 'login'=>'connection_failed', 'read'=>'read_failed', 'overview'=>'read_failed', 'headers'=>'read_failed', 'structure'=>'read_failed', 'body'=>'read_failed','send'=>'reply_failure'] as $fixture => $expected) {
        $GLOBALS['searched'] = false; $GLOBALS['closed'] = 0;
        $result = $process->invoke($service, false);
        if ($result['outcome'] !== $expected || $result['failed'] !== (int)($fixture === 'send') || $GLOBALS['closed'] !== (int)($fixture !== 'login') || str_contains(json_encode($result),'private upstream')) throw new RuntimeException('Incorrect mailbox outcome for '.$fixture);
    }
    echo "PASS 8 isolated mailbox-poll scenarios; no live inbox or mail.\n";
}
