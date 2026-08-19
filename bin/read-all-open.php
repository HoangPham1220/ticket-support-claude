<?php

declare(strict_types=1);

require_once __DIR__ . '/read-ticket.php';

const READ_ALL_OPEN_DEFAULT_AGENT = 'Steve';
const READ_ALL_OPEN_DEFAULT_AGENT_ID = 24040487905;
const READ_ALL_OPEN_STATUS = 2;
const READ_ALL_OPEN_SEARCH_MAX_PAGES = 10;

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    readAllOpenMain($argv);
}

function readAllOpenMain(array $argv): void
{
    $options = parseReadAllOpenArguments($argv);

    if ($options['help']) {
        printReadAllOpenHelp();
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
    $configuredAgentId = $options['agent_id']
        ?? (getenv('FRESHDESK_STEVE_AGENT_ID') ?: READ_ALL_OPEN_DEFAULT_AGENT_ID);
    $agentId = (int) $configuredAgentId;
    if ($agentId <= 0) {
        fail('Agent ID của Steve không hợp lệ.');
    }
    $tickets = fetchOpenTicketsForAgent($domain, $agentId, $apiKey);

    usort($tickets, static function (array $left, array $right): int {
        $updatedComparison = strcmp(
            (string) ($right['updated_at'] ?? ''),
            (string) ($left['updated_at'] ?? '')
        );
        return $updatedComparison !== 0
            ? $updatedComparison
            : ((int) ($right['id'] ?? 0) <=> (int) ($left['id'] ?? 0));
    });

    $results = [];
    foreach ($tickets as $ticket) {
        $ticketId = (int) ($ticket['id'] ?? 0);
        if ($ticketId <= 0) {
            continue;
        }

        $syncResult = runReadTicket($ticketId, (string) $keyFile, $options['data_dir']);
        $results[] = array_merge([
            'ticket_id' => $ticketId,
            'subject' => (string) ($ticket['subject'] ?? ''),
            'status' => (int) ($ticket['status'] ?? READ_ALL_OPEN_STATUS),
            'responder_id' => isset($ticket['responder_id']) ? (int) $ticket['responder_id'] : null,
            'listed_updated_at' => $ticket['updated_at'] ?? null,
        ], $syncResult);
    }

    outputJson([
        'agent' => [
            'id' => $agentId,
            'name' => (string) $options['agent'],
        ],
        'status' => [
            'id' => READ_ALL_OPEN_STATUS,
            'name' => 'Open',
        ],
        'tickets_found' => count($tickets),
        'tickets_synced' => count(array_filter(
            $results,
            static fn(array $result): bool => ($result['sync_status'] ?? null) === 'success'
        )),
        'tickets_failed' => count(array_filter(
            $results,
            static fn(array $result): bool => ($result['sync_status'] ?? null) === 'error'
        )),
        'results' => $results,
    ]);
}

function parseReadAllOpenArguments(array $argv): array
{
    $result = [
        'agent' => READ_ALL_OPEN_DEFAULT_AGENT,
        'agent_id' => null,
        'key_file' => null,
        'data_dir' => null,
        'help' => false,
    ];

    foreach (array_slice($argv, 1) as $argument) {
        if ($argument === '--help' || $argument === '-h') {
            $result['help'] = true;
            continue;
        }
        if (str_starts_with($argument, '--agent=')) {
            $agent = trim(substr($argument, strlen('--agent=')));
            if ($agent === '') {
                fail('--agent không được để trống.');
            }
            $result['agent'] = $agent;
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

function printReadAllOpenHelp(): void
{
    echo <<<'HELP'
Đồng bộ tất cả ticket Open được gán cho một agent Freshdesk.

Usage:
  php bin/read-all-open.php [--agent=Steve] [--agent-id=24040487905] [--key-file=/path/to/key] [--data-dir=/path]

Options:
  --agent=NAME     Tên agent hiển thị trong output. Mặc định: Steve.
  --agent-id=ID    Freshdesk agent ID. Mặc định: 24040487905.
  --key-file=PATH  Dùng file API key khác file mặc định.
  --data-dir=PATH  Dùng thư mục ticket data khác thư mục mặc định.

Script chỉ đồng bộ cache bằng read-ticket.php; không tự cập nhật hoặc mark RP.

HELP;
}

function fetchOpenTicketsForAgent(string $domain, int $agentId, string $apiKey): array
{
    $all = [];
    $seenIds = [];
    $total = null;
    $query = sprintf('"agent_id:%d AND status:%d"', $agentId, READ_ALL_OPEN_STATUS);

    for ($page = 1; $page <= READ_ALL_OPEN_SEARCH_MAX_PAGES; $page++) {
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
            if ((int) ($ticket['status'] ?? 0) !== READ_ALL_OPEN_STATUS
                || (int) ($ticket['responder_id'] ?? 0) !== $agentId
            ) {
                continue;
            }
            $seenIds[$ticketId] = true;
            $all[] = $ticket;
        }

        if ($payload['results'] === [] || ($total !== null && count($all) >= $total)) {
            break;
        }
    }

    if ($total !== null && count($all) < $total) {
        fail(sprintf(
            'Freshdesk báo có %d ticket nhưng Search API chỉ cho đọc tối đa %d pages; '
            . 'không tiếp tục để tránh bỏ sót ticket.',
            $total,
            READ_ALL_OPEN_SEARCH_MAX_PAGES
        ));
    }

    return $all;
}

function runReadTicket(int $ticketId, string $keyFile, ?string $dataDir = null): array
{
    $command = [
        PHP_BINARY,
        __DIR__ . '/read-ticket.php',
        (string) $ticketId,
        '--key-file=' . $keyFile,
    ];
    if ($dataDir !== null) {
        $command[] = '--data-dir=' . $dataDir;
    }
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = proc_open($command, $descriptors, $pipes, supportToolRoot());
    if (!is_resource($process)) {
        return [
            'sync_status' => 'error',
            'error' => 'Không thể khởi chạy read-ticket.php.',
        ];
    }

    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);

    if ($exitCode !== 0) {
        return [
            'sync_status' => 'error',
            'error' => trim($stderr) !== '' ? trim($stderr) : 'read-ticket.php thoát với mã ' . $exitCode,
        ];
    }

    $payload = json_decode((string) $stdout, true);
    if (!is_array($payload)) {
        return [
            'sync_status' => 'error',
            'error' => 'read-ticket.php không trả về JSON hợp lệ.',
        ];
    }

    unset($payload['ticket_id']);
    return ['sync_status' => 'success'] + $payload;
}
