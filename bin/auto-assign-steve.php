<?php

declare(strict_types=1);

require_once __DIR__ . '/read-all-open.php';

const AUTO_ASSIGN_SEARCH_MAX_PAGES = 10;
const AUTO_ASSIGN_STATUS = READ_ALL_OPEN_STATUS; // 2 = Open

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    autoAssignSteveMain($argv);
}

function autoAssignSteveMain(array $argv): void
{
    $options = parseAutoAssignArguments($argv);

    if ($options['help']) {
        printAutoAssignHelp();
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

    $agentId = (int) ($options['agent_id']
        ?? (getenv('FRESHDESK_STEVE_AGENT_ID') ?: READ_ALL_OPEN_DEFAULT_AGENT_ID));
    if ($agentId <= 0) {
        fail('Agent ID của Steve không hợp lệ.');
    }

    $dataPaths = supportDataPaths($options['data_dir']);
    ensureSupportDataLayout($dataPaths);
    $stateFile = $dataPaths['state'] . '/auto-assign-steve.json';

    $runStartedAt = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $previousState = readJsonFile($stateFile);

    if (!isset($previousState['last_checked_epoch'])) {
        atomicWriteJson($stateFile, [
            'agent_id' => $agentId,
            'last_checked_epoch' => $runStartedAt->getTimestamp(),
            'last_run_at' => localNow(),
        ]);
        outputJson([
            'bootstrap' => true,
            'message' => 'Chưa có state trước đó. Đã ghi mốc thời gian bắt đầu theo dõi, '
                . 'chưa assign ticket nào ở lần chạy này để tránh gán hàng loạt ticket cũ.',
            'watching_from' => $runStartedAt->format(DateTimeInterface::ATOM),
            'state_file' => $stateFile,
        ]);
        return;
    }

    $sinceEpoch = (int) $previousState['last_checked_epoch'];
    $tickets = fetchOpenTicketsSince($domain, $apiKey, $sinceEpoch);

    usort($tickets, static fn(array $left, array $right): int => $left['_created_epoch'] <=> $right['_created_epoch']);

    $assigned = [];
    $errors = [];
    foreach ($tickets as $ticket) {
        $ticketId = (int) ($ticket['id'] ?? 0);
        if ($ticketId <= 0) {
            continue;
        }

        if ($options['dry_run']) {
            $assigned[] = [
                'ticket_id' => $ticketId,
                'subject' => (string) ($ticket['subject'] ?? ''),
                'created_at' => (string) ($ticket['created_at'] ?? ''),
                'dry_run' => true,
            ];
            continue;
        }

        try {
            requestJsonPut(
                sprintf('https://%s/api/v2/tickets/%d', $domain, $ticketId),
                $apiKey,
                ['responder_id' => $agentId]
            );
            $assigned[] = [
                'ticket_id' => $ticketId,
                'subject' => (string) ($ticket['subject'] ?? ''),
                'created_at' => (string) ($ticket['created_at'] ?? ''),
            ];
        } catch (RuntimeException $exception) {
            $errors[] = [
                'ticket_id' => $ticketId,
                'error' => $exception->getMessage(),
            ];
        }
    }

    atomicWriteJson($stateFile, [
        'agent_id' => $agentId,
        'last_checked_epoch' => $runStartedAt->getTimestamp(),
        'last_run_at' => localNow(),
        'last_assigned_count' => count($assigned),
        'last_error_count' => count($errors),
    ]);

    outputJson([
        'bootstrap' => false,
        'dry_run' => $options['dry_run'],
        'agent_id' => $agentId,
        'checked_since' => (new DateTimeImmutable('@' . $sinceEpoch))->format(DateTimeInterface::ATOM),
        'checked_at' => $runStartedAt->format(DateTimeInterface::ATOM),
        'candidates_found' => count($tickets),
        'assigned_count' => count($assigned),
        'error_count' => count($errors),
        'assigned' => $assigned,
        'errors' => $errors,
        'state_file' => $stateFile,
    ]);
}

function parseAutoAssignArguments(array $argv): array
{
    $result = [
        'agent_id' => null,
        'key_file' => null,
        'data_dir' => null,
        'dry_run' => false,
        'help' => false,
    ];

    foreach (array_slice($argv, 1) as $argument) {
        if ($argument === '--help' || $argument === '-h') {
            $result['help'] = true;
            continue;
        }
        if ($argument === '--dry-run') {
            $result['dry_run'] = true;
            continue;
        }
        if (str_starts_with($argument, '--agent-id=')) {
            $agentId = substr($argument, strlen('--agent-id='));
            if (!preg_match('/^[1-9][0-9]*$/', $agentId)) {
                fail('--agent-id phải là số nguyên dương.');
            }
            $result['agent_id'] = (int) $agentId;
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
        fail('Tham số không hợp lệ: ' . $argument);
    }

    return $result;
}

function printAutoAssignHelp(): void
{
    echo <<<'HELP'
Tìm ticket Open mới tạo (kể từ lần chạy trước) mà chưa có responder, rồi assign cho Steve.

Usage:
  php bin/auto-assign-steve.php [--agent-id=24040487905] [--dry-run] [--key-file=/path] [--data-dir=/path]

Options:
  --agent-id=ID    Freshdesk agent ID sẽ nhận ticket. Mặc định: Steve (24040487905).
  --dry-run        Chỉ liệt kê ticket sẽ assign, không gọi PUT thật.
  --key-file=PATH  Dùng file API key khác file mặc định.
  --data-dir=PATH  Dùng thư mục ticket data khác thư mục mặc định.

State (mốc thời gian đã check tới đâu) lưu ở <data_dir>/state/auto-assign-steve.json.
Lần chạy đầu tiên chỉ ghi mốc thời gian, không assign ticket cũ nào (tránh gán hàng loạt).
Ticket đã có responder (dù không phải Steve) sẽ được bỏ qua, không giành lại.

HELP;
}

/**
 * @return list<array<string, mixed>>
 */
function fetchOpenTicketsSince(string $domain, string $apiKey, int $sinceEpoch): array
{
    $candidates = [];
    $seenIds = [];
    $total = null;
    $query = sprintf('"status:%d"', AUTO_ASSIGN_STATUS);

    for ($page = 1; $page <= AUTO_ASSIGN_SEARCH_MAX_PAGES; $page++) {
        $url = sprintf(
            'https://%s/api/v2/search/tickets?%s',
            $domain,
            http_build_query(['query' => $query, 'page' => $page])
        );
        $payload = requestJson($url, $apiKey);
        if (!is_array($payload) || !isset($payload['results']) || !is_array($payload['results'])) {
            fail("Freshdesk trả về search ticket không hợp lệ ở page {$page}.");
        }

        if ($total === null && isset($payload['total'])) {
            $total = (int) $payload['total'];
        }

        foreach ($payload['results'] as $ticket) {
            if (!is_array($ticket)) {
                continue;
            }
            $ticketId = (int) ($ticket['id'] ?? 0);
            if ($ticketId <= 0 || isset($seenIds[$ticketId])) {
                continue;
            }
            $seenIds[$ticketId] = true;

            if ((int) ($ticket['status'] ?? 0) !== AUTO_ASSIGN_STATUS) {
                continue;
            }
            if ((int) ($ticket['responder_id'] ?? 0) > 0) {
                continue; // đã có agent nhận, không giành lại
            }

            $createdEpoch = strtotime((string) ($ticket['created_at'] ?? ''));
            if ($createdEpoch === false || $createdEpoch <= $sinceEpoch) {
                continue; // không phải ticket mới kể từ lần check trước
            }

            $ticket['_created_epoch'] = $createdEpoch;
            $candidates[] = $ticket;
        }

        if ($payload['results'] === [] || ($total !== null && count($seenIds) >= $total)) {
            break;
        }
    }

    return $candidates;
}

function requestJsonPut(string $url, string $apiKey, array $payload): mixed
{
    $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($body === false) {
        throw new RuntimeException('Không thể mã hóa payload PUT.');
    }

    $lastError = '';
    for ($attempt = 1; $attempt <= 3; $attempt++) {
        $headers = [];
        $curl = curl_init($url);
        if ($curl === false) {
            throw new RuntimeException('Không thể khởi tạo cURL.');
        }

        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_USERPWD => $apiKey . ':X',
            CURLOPT_CUSTOMREQUEST => 'PUT',
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json'],
            CURLOPT_HEADERFUNCTION => static function ($curlHandle, string $line) use (&$headers): int {
                $length = strlen($line);
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return $length;
            },
        ]);

        $responseBody = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $curlError = curl_error($curl);
        curl_close($curl);

        if ($responseBody !== false && $status >= 200 && $status < 300) {
            $decoded = json_decode($responseBody, true);
            return json_last_error() === JSON_ERROR_NONE ? $decoded : null;
        }

        $lastError = $curlError !== '' ? $curlError : summarizeApiError((string) $responseBody);
        $retryable = $status === 429 || $status >= 500 || $status === 0;
        if (!$retryable || $attempt === 3) {
            throw new RuntimeException(sprintf('Freshdesk API lỗi HTTP %d: %s', $status, $lastError));
        }

        $retryAfter = isset($headers['retry-after']) ? (int) $headers['retry-after'] : $attempt;
        sleep(max(1, min($retryAfter, 10)));
    }

    throw new RuntimeException('Freshdesk API không phản hồi: ' . $lastError);
}
