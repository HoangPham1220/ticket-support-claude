<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/paths.php';

const DEFAULT_FRESHDESK_DOMAIN = 'mageplaza.freshdesk.com';
const DEFAULT_SUPPORT_TIMEZONE = 'Asia/Ho_Chi_Minh';
const MAX_PAGES = 300;
const PER_PAGE = 100;

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    main($argv);
}

function main(array $argv): void
{
    $options = parseArguments($argv);

    if ($options['help']) {
        printHelp();
        return;
    }

    $ticketId = $options['ticket_id'];
    $dataPaths = supportDataPaths($options['data_dir']);
    ensureSupportDataLayout($dataPaths);
    $cacheDir = $dataPaths['tickets'] . '/' . $ticketId;
    $stateFile = $cacheDir . '/state.json';
    $reportStateFile = $cacheDir . '/report-state.json';
    $reportFile = $dataPaths['rp'] . '/' . $ticketId . '_rp.md';

    if ($options['mark_reported']) {
        markReported($ticketId, $stateFile, $reportStateFile, $reportFile);
        return;
    }

    $domain = getenv('FRESHDESK_DOMAIN') ?: DEFAULT_FRESHDESK_DOMAIN;
    $domain = preg_replace('#^https?://#', '', trim($domain));
    $domain = rtrim((string) $domain, '/');
    if ($domain === '') {
        fail('FRESHDESK_DOMAIN không hợp lệ.');
    }

    $keyFile = $options['key_file']
        ?? (getenv('FRESHDESK_API_KEY_FILE') ?: supportDefaultApiKeyFile());
    $apiKey = loadApiKey((string) $keyFile);

    ensureDirectory($cacheDir);
    $previousState = readJsonFile($stateFile);
    $ticketUrl = sprintf('https://%s/api/v2/tickets/%d', $domain, $ticketId);
    $baseTicket = requestJson($ticketUrl, $apiKey);
    if (!is_array($baseTicket) || !isset($baseTicket['id'])) {
        fail('Freshdesk trả về dữ liệu ticket không hợp lệ.');
    }

    $checkedAt = localNow();
    $ticketUpdatedAt = isset($baseTicket['updated_at']) ? (string) $baseTicket['updated_at'] : '';
    $hasUsableCache = is_file($cacheDir . '/conversations.json')
        && is_file($cacheDir . '/transcript.md')
        && isset($previousState['conversations_sha256']);
    $ticketUnchanged = !$options['force']
        && $hasUsableCache
        && ($previousState['ticket_updated_at'] ?? null) === $ticketUpdatedAt;

    if ($ticketUnchanged) {
        $cachedTicket = readJsonFile($cacheDir . '/ticket.json');
        $ticket = array_replace($cachedTicket, $baseTicket);
        atomicWriteJson($cacheDir . '/ticket.json', $ticket);
        $state = $previousState;
        $state['last_checked_at'] = $checkedAt;
        $state['fetch_status'] = 'unchanged';
        atomicWriteJson($stateFile, $state);
    } else {
        $detailedTicketUrl = $ticketUrl . '?' . http_build_query([
            'include' => 'requester,company,stats',
        ]);
        $ticket = requestJson($detailedTicketUrl, $apiKey);
        if (!is_array($ticket) || !isset($ticket['id'])) {
            fail('Freshdesk trả về dữ liệu ticket chi tiết không hợp lệ.');
        }
        atomicWriteJson($cacheDir . '/ticket.json', $ticket);
        $conversations = fetchAllConversations($domain, $ticketId, $apiKey);
        usort($conversations, static function (array $left, array $right): int {
            $dateComparison = strcmp((string) ($left['created_at'] ?? ''), (string) ($right['created_at'] ?? ''));
            return $dateComparison !== 0
                ? $dateComparison
                : ((int) ($left['id'] ?? 0) <=> (int) ($right['id'] ?? 0));
        });

        $conversationJson = json_encode($conversations, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($conversationJson === false) {
            fail('Không thể mã hóa conversations để tạo checksum.');
        }
        $conversationHash = hash('sha256', $conversationJson);
        $lastConversationAt = getLastConversationTimestamp($conversations);
        $changed = ($previousState['conversations_sha256'] ?? null) !== $conversationHash
            || ($previousState['ticket_updated_at'] ?? null) !== $ticketUpdatedAt;

        $conversationPayload = [
            'ticket_id' => $ticketId,
            'fetched_at' => $checkedAt,
            'count' => count($conversations),
            'conversations' => $conversations,
        ];
        atomicWriteJson($cacheDir . '/conversations.json', $conversationPayload);
        atomicWrite(
            $cacheDir . '/transcript.md',
            buildTranscript($ticket, $conversations, $domain, $checkedAt)
        );

        $state = [
            'ticket_id' => $ticketId,
            'domain' => $domain,
            'ticket_updated_at' => $ticketUpdatedAt,
            'previous_ticket_updated_at' => $previousState['ticket_updated_at'] ?? null,
            'conversations_count' => count($conversations),
            'conversations_sha256' => $conversationHash,
            'last_conversation_at' => $lastConversationAt,
            'last_checked_at' => $checkedAt,
            'last_changed_at' => $changed
                ? $checkedAt
                : ($previousState['last_changed_at'] ?? $checkedAt),
            'fetch_status' => $hasUsableCache ? ($changed ? 'updated' : 'unchanged') : 'created',
        ];
        atomicWriteJson($stateFile, $state);
    }

    $reportState = readJsonFile($reportStateFile);
    $reportNeedsUpdate = !is_file($reportFile)
        || ($reportState['ticket_updated_at'] ?? null) !== ($state['ticket_updated_at'] ?? null)
        || ($reportState['conversations_sha256'] ?? null) !== ($state['conversations_sha256'] ?? null);

    outputJson([
        'ticket_id' => $ticketId,
        'data_dir' => $dataPaths['root'],
        'fetch_status' => $state['fetch_status'],
        'report_exists' => is_file($reportFile),
        'report_needs_update' => $reportNeedsUpdate,
        'ticket_updated_at' => $state['ticket_updated_at'] ?? null,
        'conversations_count' => $state['conversations_count'] ?? null,
        'last_conversation_at' => $state['last_conversation_at'] ?? null,
        'cache_dir' => $cacheDir,
        'ticket_file' => $cacheDir . '/ticket.json',
        'conversations_file' => $cacheDir . '/conversations.json',
        'transcript_file' => $cacheDir . '/transcript.md',
        'state_file' => $stateFile,
        'report_file' => $reportFile,
    ]);
}

function parseArguments(array $argv): array
{
    $result = [
        'ticket_id' => 0,
        'force' => false,
        'mark_reported' => false,
        'key_file' => null,
        'data_dir' => null,
        'help' => false,
    ];

    foreach (array_slice($argv, 1) as $argument) {
        if ($argument === '--force') {
            $result['force'] = true;
            continue;
        }
        if ($argument === '--mark-reported') {
            $result['mark_reported'] = true;
            continue;
        }
        if ($argument === '--help' || $argument === '-h') {
            $result['help'] = true;
            continue;
        }
        if (str_starts_with($argument, '--key-file=')) {
            $keyFile = trim(substr($argument, strlen('--key-file=')));
            if ($keyFile === '') {
                fail('--key-file không được để trống.');
            }
            $result['key_file'] = $keyFile;
            continue;
        }
        if (str_starts_with($argument, '--data-dir=')) {
            $dataDir = trim(substr($argument, strlen('--data-dir=')));
            if ($dataDir === '') {
                fail('--data-dir không được để trống.');
            }
            $result['data_dir'] = $dataDir;
            continue;
        }
        if (preg_match('/^[1-9][0-9]*$/', $argument)) {
            if ($result['ticket_id'] !== 0) {
                fail('Chỉ được truyền một ticket ID.');
            }
            $result['ticket_id'] = (int) $argument;
            continue;
        }
        fail('Tham số không hợp lệ: ' . $argument);
    }

    if (!$result['help'] && $result['ticket_id'] === 0) {
        fail('Thiếu ticket ID. Ví dụ: php bin/read-ticket.php 179450');
    }

    return $result;
}

function printHelp(): void
{
    echo <<<'HELP'
Đồng bộ ticket và toàn bộ conversations từ Freshdesk.

Usage:
  php bin/read-ticket.php <ticket_id> [--force] [--key-file=/path/to/key] [--data-dir=/path]
  php bin/read-ticket.php <ticket_id> --mark-reported [--data-dir=/path]

Options:
  --force          Tải lại toàn bộ conversations dù ticket.updated_at không đổi.
  --key-file=PATH  Dùng file API key khác file mặc định.
  --data-dir=PATH  Dùng thư mục ticket data khác thư mục mặc định.
  --mark-reported  Đánh dấu state hiện tại đã được đưa vào RP thành công.

Environment:
  FRESHDESK_DOMAIN        Mặc định: mageplaza.freshdesk.com
  FRESHDESK_API_KEY_FILE  Mặc định: <tool-root>/.freshdesk_api_key
  SUPPORT_DATA_DIR        Mặc định: config/local.php hoặc <tool-root>/data
  SUPPORT_TIMEZONE        Mặc định: Asia/Ho_Chi_Minh

HELP;
}

function loadApiKey(string $keyFile): string
{
    if (!is_file($keyFile)) {
        fail(
            "Chưa có Freshdesk API key. Hãy tạo file {$keyFile}, chỉ ghi API key trên một dòng, "
            . 'sau đó chạy: chmod 600 ' . $keyFile
        );
    }

    $apiKey = trim((string) file_get_contents($keyFile));
    if ($apiKey === '' || $apiKey === 'paste_your_freshdesk_api_key_here') {
        fail('Freshdesk API key đang trống hoặc vẫn là placeholder: ' . $keyFile);
    }

    $permissions = @fileperms($keyFile);
    if ($permissions !== false && (($permissions & 077) !== 0)) {
        fwrite(STDERR, "Cảnh báo: nên giới hạn quyền file API key bằng chmod 600 {$keyFile}\n");
    }

    return $apiKey;
}

function fetchAllConversations(string $domain, int $ticketId, string $apiKey): array
{
    $all = [];
    for ($page = 1; $page <= MAX_PAGES; $page++) {
        $url = sprintf(
            'https://%s/api/v2/tickets/%d/conversations?%s',
            $domain,
            $ticketId,
            http_build_query(['per_page' => PER_PAGE, 'page' => $page])
        );
        $items = requestJson($url, $apiKey);
        if (!is_array($items)) {
            fail("Dữ liệu conversations ở page {$page} không hợp lệ.");
        }

        foreach ($items as $item) {
            if (is_array($item)) {
                $all[] = $item;
            }
        }

        if (count($items) < PER_PAGE) {
            return $all;
        }
    }

    fail('Đã chạm giới hạn ' . MAX_PAGES . ' pages khi tải conversations.');
}

function requestJson(string $url, string $apiKey): mixed
{
    $lastError = '';
    for ($attempt = 1; $attempt <= 3; $attempt++) {
        $headers = [];
        $curl = curl_init($url);
        if ($curl === false) {
            fail('Không thể khởi tạo cURL.');
        }

        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_USERPWD => $apiKey . ':X',
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_HEADERFUNCTION => static function ($curlHandle, string $line) use (&$headers): int {
                $length = strlen($line);
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return $length;
            },
        ]);

        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $curlError = curl_error($curl);
        curl_close($curl);

        if ($body !== false && $status >= 200 && $status < 300) {
            $decoded = json_decode($body, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                fail('Freshdesk trả về JSON không hợp lệ cho URL: ' . redactUrl($url));
            }
            return $decoded;
        }

        $lastError = $curlError !== '' ? $curlError : summarizeApiError((string) $body);
        $retryable = $status === 429 || $status >= 500 || $status === 0;
        if (!$retryable || $attempt === 3) {
            fail(sprintf(
                'Freshdesk API lỗi HTTP %d tại %s: %s',
                $status,
                redactUrl($url),
                $lastError
            ));
        }

        $retryAfter = isset($headers['retry-after']) ? (int) $headers['retry-after'] : $attempt;
        sleep(max(1, min($retryAfter, 10)));
    }

    fail('Freshdesk API không phản hồi: ' . $lastError);
}

function summarizeApiError(string $body): string
{
    $decoded = json_decode($body, true);
    if (is_array($decoded)) {
        foreach (['description', 'message', 'error'] as $key) {
            if (isset($decoded[$key]) && is_scalar($decoded[$key])) {
                return (string) $decoded[$key];
            }
        }
    }

    $plain = trim(strip_tags($body));
    return $plain === '' ? 'Không có error body' : mb_substr($plain, 0, 500);
}

function redactUrl(string $url): string
{
    return preg_replace('/([?&](?:api_?key|token)=)[^&]+/i', '$1[REDACTED]', $url) ?: $url;
}

function buildTranscript(
    array $ticket,
    array $conversations,
    string $domain,
    string $fetchedAt
): string {
    $ticketId = (int) $ticket['id'];
    $lines = [
        '# Freshdesk Ticket ' . $ticketId,
        '',
        '- URL: https://' . $domain . '/a/tickets/' . $ticketId,
        '- Đồng bộ lúc: ' . $fetchedAt,
        '- Ticket updated_at (UTC): ' . ($ticket['updated_at'] ?? 'Unknown'),
        '- Tổng conversations: ' . count($conversations),
        '- Raw data đầy đủ: `ticket.json` và `conversations.json` cùng thư mục.',
        '',
        '## Thông tin ticket',
        '',
        '- Subject: ' . inlineText($ticket['subject'] ?? ''),
        '- Status: ' . jsonValue($ticket['status'] ?? null),
        '- Priority: ' . jsonValue($ticket['priority'] ?? null),
        '- Type: ' . inlineText($ticket['type'] ?? ''),
        '- Requester ID: ' . jsonValue($ticket['requester_id'] ?? null),
        '- Responder ID: ' . jsonValue($ticket['responder_id'] ?? null),
        '- Group ID: ' . jsonValue($ticket['group_id'] ?? null),
        '- Created at (UTC): ' . inlineText($ticket['created_at'] ?? ''),
        '- Due by (UTC): ' . inlineText($ticket['due_by'] ?? ''),
        '- Tags: ' . jsonValue($ticket['tags'] ?? []),
        '- Custom fields: ' . jsonValue($ticket['custom_fields'] ?? []),
        '',
        '### Requester',
        '',
        '```json',
        prettyJson($ticket['requester'] ?? null),
        '```',
        '',
        '### Mô tả ban đầu',
        '',
        normalizedBody($ticket['description_text'] ?? null, $ticket['description'] ?? null),
        '',
    ];

    appendAttachments($lines, $ticket['attachments'] ?? []);
    $lines[] = '## Hội thoại';
    $lines[] = '';

    foreach ($conversations as $index => $conversation) {
        $conversationId = $conversation['id'] ?? 'Unknown';
        $lines[] = sprintf('### %d. Conversation %s', $index + 1, $conversationId);
        $lines[] = '';
        $lines[] = '- Created at (UTC): ' . inlineText($conversation['created_at'] ?? '');
        $lines[] = '- Updated at (UTC): ' . inlineText($conversation['updated_at'] ?? '');
        $lines[] = '- Incoming: ' . jsonValue($conversation['incoming'] ?? null);
        $lines[] = '- Private note: ' . jsonValue($conversation['private'] ?? null);
        $lines[] = '- Source: ' . jsonValue($conversation['source'] ?? null);
        $lines[] = '- User ID: ' . jsonValue($conversation['user_id'] ?? null);
        $lines[] = '- From: ' . inlineText($conversation['from_email'] ?? '');
        $lines[] = '- To: ' . jsonValue($conversation['to_emails'] ?? []);
        $lines[] = '- CC: ' . jsonValue($conversation['cc_emails'] ?? []);
        $lines[] = '- BCC: ' . jsonValue($conversation['bcc_emails'] ?? []);
        $lines[] = '';
        $lines[] = normalizedBody($conversation['body_text'] ?? null, $conversation['body'] ?? null);
        $lines[] = '';
        appendAttachments($lines, $conversation['attachments'] ?? []);
        $lines[] = '---';
        $lines[] = '';
    }

    return rtrim(implode("\n", $lines)) . "\n";
}

function appendAttachments(array &$lines, mixed $attachments): void
{
    if (!is_array($attachments) || $attachments === []) {
        return;
    }

    $lines[] = '**Attachments:**';
    $lines[] = '';
    foreach ($attachments as $attachment) {
        if (!is_array($attachment)) {
            continue;
        }
        $name = inlineText($attachment['name'] ?? $attachment['file_name'] ?? 'attachment');
        $url = inlineText($attachment['attachment_url'] ?? '');
        $size = jsonValue($attachment['size'] ?? null);
        $contentType = inlineText($attachment['content_type'] ?? '');
        $lines[] = sprintf('- %s | type: %s | size: %s | URL: %s', $name, $contentType, $size, $url);
    }
    $lines[] = '';
}

function normalizedBody(mixed $plainBody, mixed $htmlBody): string
{
    $plain = trim((string) $plainBody);
    if ($plain !== '') {
        return normalizeWhitespace(html_entity_decode($plain, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    $html = (string) $htmlBody;
    $html = preg_replace('#<(br|/p|/div|/li|/tr|/h[1-6])\b[^>]*>#i', "\n", $html) ?? $html;
    $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return normalizeWhitespace($text);
}

function normalizeWhitespace(string $text): string
{
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    $text = preg_replace('/[ \t]+\n/', "\n", $text) ?? $text;
    $text = preg_replace('/\n{3,}/', "\n\n", $text) ?? $text;
    return trim($text);
}

function inlineText(mixed $value): string
{
    $text = normalizeWhitespace((string) $value);
    return str_replace("\n", ' ', $text);
}

function jsonValue(mixed $value): string
{
    $encoded = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return $encoded === false ? 'null' : $encoded;
}

function prettyJson(mixed $value): string
{
    $encoded = json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return $encoded === false ? 'null' : $encoded;
}

function getLastConversationTimestamp(array $conversations): ?string
{
    $timestamps = [];
    foreach ($conversations as $conversation) {
        foreach (['updated_at', 'created_at'] as $key) {
            if (!empty($conversation[$key])) {
                $timestamps[] = (string) $conversation[$key];
            }
        }
    }
    if ($timestamps === []) {
        return null;
    }
    sort($timestamps, SORT_STRING);
    return end($timestamps) ?: null;
}

function markReported(int $ticketId, string $stateFile, string $reportStateFile, string $reportFile): void
{
    $state = readJsonFile($stateFile);
    if ($state === []) {
        fail('Chưa có state để đánh dấu. Hãy đồng bộ ticket trước.');
    }
    if (!is_file($reportFile)) {
        fail('Chưa có RP để đánh dấu: ' . $reportFile);
    }

    $reportState = [
        'ticket_id' => $ticketId,
        'ticket_updated_at' => $state['ticket_updated_at'] ?? null,
        'conversations_sha256' => $state['conversations_sha256'] ?? null,
        'marked_at' => localNow(),
        'report_file' => $reportFile,
    ];
    atomicWriteJson($reportStateFile, $reportState);
    outputJson([
        'ticket_id' => $ticketId,
        'report_marked' => true,
        'ticket_updated_at' => $reportState['ticket_updated_at'],
        'report_state_file' => $reportStateFile,
    ]);
}

function localNow(): string
{
    $timezoneName = getenv('SUPPORT_TIMEZONE') ?: DEFAULT_SUPPORT_TIMEZONE;
    try {
        $timezone = new DateTimeZone($timezoneName);
    } catch (Exception) {
        fail('SUPPORT_TIMEZONE không hợp lệ: ' . $timezoneName);
    }
    return (new DateTimeImmutable('now', $timezone))->format(DateTimeInterface::ATOM);
}

function readJsonFile(string $path): array
{
    if (!is_file($path)) {
        return [];
    }
    $decoded = json_decode((string) file_get_contents($path), true);
    return is_array($decoded) ? $decoded : [];
}

function atomicWriteJson(string $path, mixed $data): void
{
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json === false) {
        fail('Không thể mã hóa JSON cho file: ' . $path);
    }
    atomicWrite($path, $json . "\n");
}

function atomicWrite(string $path, string $content): void
{
    ensureDirectory(dirname($path));
    $temporary = $path . '.tmp.' . getmypid();
    if (file_put_contents($temporary, $content, LOCK_EX) === false) {
        @unlink($temporary);
        fail('Không thể ghi file tạm: ' . $temporary);
    }
    @chmod($temporary, 0600);
    if (!rename($temporary, $path)) {
        @unlink($temporary);
        fail('Không thể ghi file: ' . $path);
    }
    @chmod($path, 0600);
}

function ensureDirectory(string $path): void
{
    if (!is_dir($path) && !mkdir($path, 0700, true) && !is_dir($path)) {
        fail('Không thể tạo thư mục: ' . $path);
    }
}

function outputJson(array $data): void
{
    echo prettyJson($data) . "\n";
}

function fail(string $message): never
{
    fwrite(STDERR, "Error: {$message}\n");
    exit(1);
}
