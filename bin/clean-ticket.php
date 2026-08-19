<?php

declare(strict_types=1);

require_once __DIR__ . '/read-ticket.php';
require_once __DIR__ . '/customize.php';

const CLEAN_TICKET_CLOSED_STATUS = 5;

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    exit(cleanTicketMain($argv));
}

function cleanTicketMain(array $argv): int
{
    $options = parseCleanTicketArguments($argv);
    if ($options['help']) {
        printCleanTicketHelp();
        return 0;
    }

    $dataPaths = supportDataPaths($options['data_dir']);
    $paths = [
        'pdf' => $dataPaths['pdf'],
        'rp' => $dataPaths['rp'],
        'tickets' => $dataPaths['tickets'],
        'customize' => $dataPaths['customize'],
    ];
    foreach ($paths as $path) {
        if (!is_dir($path)) {
            fwrite(STDERR, "Error: Không tìm thấy thư mục: {$path}\n");
            return 1;
        }
    }

    $ticketSources = findTicketSources($paths);
    if ($ticketSources === []) {
        outputJson(buildCleanTicketOutput($options['dry_run'], [], []));
        return 0;
    }

    $domain = normalizeFreshdeskDomain();
    $keyFile = $options['key_file']
        ?? (getenv('FRESHDESK_API_KEY_FILE') ?: supportDefaultApiKeyFile());
    $apiKey = loadApiKey((string) $keyFile);

    $lockPath = sys_get_temp_dir() . '/codex-clean-ticket-' . hash('sha256', $dataPaths['root']) . '.lock';
    $lock = fopen($lockPath, 'c');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        if (is_resource($lock)) {
            fclose($lock);
        }
        fwrite(STDERR, "Error: Một tiến trình clean-tk khác đang chạy cho thư mục support này.\n");
        return 1;
    }

    $results = [];
    $hasFailure = false;
    foreach ($ticketSources as $ticketId => $sources) {
        $status = null;
        try {
            $ticket = fetchTicketForCleanup($domain, $ticketId, $apiKey);
            $status = filter_var($ticket['status'] ?? null, FILTER_VALIDATE_INT);
            if ($status === false) {
                throw new RuntimeException('Freshdesk không trả về status hợp lệ.');
            }

            if ($status !== CLEAN_TICKET_CLOSED_STATUS) {
                $results[] = [
                    'ticket_id' => $ticketId,
                    'discovered_from' => $sources['discovered_from'],
                    'freshdesk_status' => $status,
                    'result' => 'kept',
                    'moved' => [],
                    'message' => 'Ticket chưa Closed; giữ nguyên dữ liệu.',
                ];
                continue;
            }

            if ($sources['customize'] !== []) {
                assertCustomizeTicketInactive($dataPaths, $ticketId);
            }
            $moves = buildArchiveMoves($paths, $sources);
            assertArchiveDestinationsAvailable($moves);
            $moved = $options['dry_run'] ? describeMoves($moves) : executeArchiveMoves($moves);
            $results[] = [
                'ticket_id' => $ticketId,
                'discovered_from' => $sources['discovered_from'],
                'freshdesk_status' => $status,
                'result' => $options['dry_run'] ? 'would_archive' : 'archived',
                'moved' => $moved,
                'message' => $moves === []
                    ? 'Ticket Closed nhưng không có dữ liệu nguồn để chuyển.'
                    : ($options['dry_run'] ? 'Đã kiểm tra, chưa thay đổi file.' : 'Đã chuyển dữ liệu vào các thư mục done.'),
            ];
        } catch (Throwable $exception) {
            $hasFailure = true;
            $results[] = [
                'ticket_id' => $ticketId,
                'discovered_from' => $sources['discovered_from'],
                'freshdesk_status' => $status,
                'result' => 'error',
                'moved' => [],
                'message' => $exception->getMessage(),
            ];
        }
    }

    flock($lock, LOCK_UN);
    fclose($lock);
    outputJson(buildCleanTicketOutput($options['dry_run'], $results, $ticketSources));
    return $hasFailure ? 1 : 0;
}

function parseCleanTicketArguments(array $argv): array
{
    $result = [
        'dry_run' => false,
        'key_file' => null,
        'data_dir' => null,
        'help' => false,
    ];

    foreach (array_slice($argv, 1) as $argument) {
        if ($argument === '--dry-run') {
            $result['dry_run'] = true;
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
        fail('Tham số không hợp lệ: ' . $argument);
    }

    return $result;
}

function printCleanTicketHelp(): void
{
    echo <<<'HELP'
Dọn dữ liệu của các ticket Freshdesk đã Closed vào thư mục done.

Usage:
  php bin/clean-ticket.php [--dry-run] [--key-file=/path/to/key] [--data-dir=/path]

Options:
  --dry-run        Gọi API và kiểm tra xung đột nhưng không chuyển file.
  --key-file=PATH  Dùng file API key khác file mặc định.
  --data-dir=PATH  Dùng thư mục ticket data khác thư mục mặc định.

Environment:
  FRESHDESK_DOMAIN        Mặc định: mageplaza.freshdesk.com
  FRESHDESK_API_KEY_FILE  Mặc định: <tool-root>/.freshdesk_api_key
  SUPPORT_DATA_DIR        Mặc định: config/local.php hoặc <tool-root>/data

Quét lần lượt PDF, RP, ticket cache và Customize workspace ở cấp đầu;
không quét các thư mục done.
Freshdesk status 5 được xem là Closed.

HELP;
}

/**
 * @param array{pdf: string, rp: string, tickets: string, customize: string} $paths
 * @return array<int, array{
 *     discovered_from: list<string>,
 *     pdf: list<string>,
 *     rp: list<string>,
 *     ticket_cache: list<string>,
 *     customize: list<string>
 * }>
 */
function findTicketSources(array $paths): array
{
    $tickets = [];

    // Thứ tự merge này cũng là thứ tự ticket được xử lý.
    mergeTicketSources($tickets, findTicketFileSources($paths['pdf'], '/^([1-9][0-9]*)_print\.pdf$/i'), 'pdf');
    mergeTicketSources($tickets, findTicketFileSources($paths['rp'], '/^([1-9][0-9]*)_rp\.md$/i'), 'rp');
    mergeTicketSources($tickets, findTicketCacheSources($paths['tickets']), 'ticket_cache');
    mergeTicketSources($tickets, findCustomizeSources($paths['customize']), 'customize');

    return $tickets;
}

/**
 * @return array<int, list<string>>
 */
function findTicketFileSources(string $directory, string $pattern): array
{
    $sources = [];
    foreach (new DirectoryIterator($directory) as $item) {
        if (!$item->isFile() || !preg_match($pattern, $item->getFilename(), $matches)) {
            continue;
        }
        $sources[(int) $matches[1]][] = $item->getPathname();
    }

    ksort($sources, SORT_NUMERIC);
    foreach ($sources as &$files) {
        sort($files, SORT_STRING);
    }
    unset($files);
    return $sources;
}

/**
 * @return array<int, list<string>>
 */
function findTicketCacheSources(string $ticketsDir): array
{
    $sources = [];
    foreach (new DirectoryIterator($ticketsDir) as $item) {
        if (!$item->isDir() || $item->isDot() || $item->isLink()
            || !preg_match('/^([1-9][0-9]*)$/', $item->getFilename(), $matches)
        ) {
            continue;
        }
        $sources[(int) $matches[1]][] = $item->getPathname();
    }
    ksort($sources, SORT_NUMERIC);
    return $sources;
}

/**
 * @return array<int, list<string>>
 */
function findCustomizeSources(string $customizeDir): array
{
    $sources = [];
    foreach (new DirectoryIterator($customizeDir) as $item) {
        if (!$item->isDir() || $item->isDot() || $item->isLink()
            || !preg_match('/^([1-9][0-9]*)$/', $item->getFilename(), $matches)
        ) {
            continue;
        }
        $sources[(int) $matches[1]][] = $item->getPathname();
    }
    ksort($sources, SORT_NUMERIC);
    return $sources;
}

/**
 * @param array<int, array{
 *     discovered_from: list<string>,
 *     pdf: list<string>,
 *     rp: list<string>,
 *     ticket_cache: list<string>,
 *     customize: list<string>
 * }> $tickets
 * @param array<int, list<string>> $sources
 */
function mergeTicketSources(array &$tickets, array $sources, string $type): void
{
    foreach ($sources as $ticketId => $paths) {
        if (!isset($tickets[$ticketId])) {
            $tickets[$ticketId] = [
                'discovered_from' => [],
                'pdf' => [],
                'rp' => [],
                'ticket_cache' => [],
                'customize' => [],
            ];
        }
        $tickets[$ticketId]['discovered_from'][] = $type;
        $tickets[$ticketId][$type] = $paths;
    }
}

function normalizeFreshdeskDomain(): string
{
    $domain = getenv('FRESHDESK_DOMAIN') ?: DEFAULT_FRESHDESK_DOMAIN;
    $domain = preg_replace('#^https?://#', '', trim($domain));
    $domain = rtrim((string) $domain, '/');
    if ($domain === '' || str_contains($domain, '/')) {
        fail('FRESHDESK_DOMAIN không hợp lệ.');
    }
    return $domain;
}

function fetchTicketForCleanup(string $domain, int $ticketId, string $apiKey): array
{
    $url = sprintf('https://%s/api/v2/tickets/%d', $domain, $ticketId);
    $lastError = 'Không rõ lỗi.';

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
        $statusCode = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $curlError = curl_error($curl);
        curl_close($curl);

        if ($body !== false && $statusCode >= 200 && $statusCode < 300) {
            $ticket = json_decode($body, true);
            if (!is_array($ticket) || (int) ($ticket['id'] ?? 0) !== $ticketId) {
                throw new RuntimeException('Freshdesk trả về ticket không hợp lệ hoặc sai ID.');
            }
            return $ticket;
        }

        $lastError = $curlError !== '' ? $curlError : summarizeApiError((string) $body);
        $retryable = $statusCode === 429 || $statusCode >= 500 || $statusCode === 0;
        if (!$retryable || $attempt === 3) {
            throw new RuntimeException(sprintf('Freshdesk API lỗi HTTP %d: %s', $statusCode, $lastError));
        }
        $retryAfter = isset($headers['retry-after']) ? (int) $headers['retry-after'] : $attempt;
        sleep(max(1, min($retryAfter, 10)));
    }

    throw new RuntimeException('Freshdesk API không phản hồi: ' . $lastError);
}

/**
 * @param array{pdf: string, rp: string, tickets: string, customize: string} $paths
 * @param array{
 *     discovered_from: list<string>,
 *     pdf: list<string>,
 *     rp: list<string>,
 *     ticket_cache: list<string>,
 *     customize: list<string>
 * } $sources
 * @return list<array{source: string, destination: string, type: string}>
 */
function buildArchiveMoves(array $paths, array $sources): array
{
    $moves = [];
    foreach ($sources['pdf'] as $pdfFile) {
        if (is_file($pdfFile)) {
            $moves[] = [
                'source' => $pdfFile,
                'destination' => $paths['pdf'] . '/done/' . basename($pdfFile),
                'type' => 'pdf',
            ];
        }
    }

    foreach ($sources['rp'] as $report) {
        if (is_file($report)) {
            $moves[] = [
                'source' => $report,
                'destination' => $paths['rp'] . '/done/' . basename($report),
                'type' => 'rp',
            ];
        }
    }

    foreach ($sources['ticket_cache'] as $ticketCache) {
        if (is_dir($ticketCache) && !is_link($ticketCache)) {
            $moves[] = [
                'source' => $ticketCache,
                'destination' => $paths['tickets'] . '/done/' . basename($ticketCache),
                'type' => 'ticket_cache',
            ];
        }
    }

    foreach ($sources['customize'] as $customizeWorkspace) {
        if (is_dir($customizeWorkspace) && !is_link($customizeWorkspace)) {
            $moves[] = [
                'source' => $customizeWorkspace,
                'destination' => $paths['customize'] . '/done/' . basename($customizeWorkspace),
                'type' => 'customize',
            ];
        }
    }
    return $moves;
}

/**
 * @param list<array{source: string, destination: string, type: string}> $moves
 */
function assertArchiveDestinationsAvailable(array $moves): void
{
    foreach ($moves as $move) {
        if (file_exists($move['destination']) || is_link($move['destination'])) {
            throw new RuntimeException('Đích đã tồn tại; không chuyển dữ liệu để tránh ghi đè: ' . $move['destination']);
        }
        $destinationDir = dirname($move['destination']);
        if (!is_dir($destinationDir)) {
            throw new RuntimeException('Thiếu thư mục đích: ' . $destinationDir);
        }
    }
}

/**
 * @param list<array{source: string, destination: string, type: string}> $moves
 * @return list<array{type: string, from: string, to: string}>
 */
function executeArchiveMoves(array $moves): array
{
    $completed = [];
    foreach ($moves as $move) {
        if (!@rename($move['source'], $move['destination'])) {
            $rollbackErrors = [];
            foreach (array_reverse($completed) as $completedMove) {
                if (!@rename($completedMove['destination'], $completedMove['source'])) {
                    $rollbackErrors[] = $completedMove['destination'];
                }
            }
            $message = 'Không thể chuyển: ' . $move['source'];
            if ($rollbackErrors !== []) {
                $message .= '. Rollback thất bại cho: ' . implode(', ', $rollbackErrors);
            }
            throw new RuntimeException($message);
        }
        $completed[] = $move;
    }
    return describeMoves($completed);
}

/**
 * @param list<array{source: string, destination: string, type: string}> $moves
 * @return list<array{type: string, from: string, to: string}>
 */
function describeMoves(array $moves): array
{
    return array_map(
        static fn(array $move): array => [
            'type' => $move['type'],
            'from' => $move['source'],
            'to' => $move['destination'],
        ],
        $moves
    );
}

function buildCleanTicketOutput(bool $dryRun, array $results, array $ticketSources): array
{
    $count = static fn(string $result): int => count(array_filter(
        $results,
        static fn(array $item): bool => ($item['result'] ?? null) === $result
    ));
    return [
        'dry_run' => $dryRun,
        'closed_status_id' => CLEAN_TICKET_CLOSED_STATUS,
        'scan_order' => ['pdf', 'rp', 'ticket_cache', 'customize'],
        'sources_found' => [
            'pdf' => count(array_filter($ticketSources, static fn(array $sources): bool => $sources['pdf'] !== [])),
            'rp' => count(array_filter($ticketSources, static fn(array $sources): bool => $sources['rp'] !== [])),
            'ticket_cache' => count(array_filter(
                $ticketSources,
                static fn(array $sources): bool => $sources['ticket_cache'] !== []
            )),
            'customize' => count(array_filter(
                $ticketSources,
                static fn(array $sources): bool => $sources['customize'] !== []
            )),
        ],
        'tickets_scanned' => count($ticketSources),
        'archived' => $count('archived'),
        'would_archive' => $count('would_archive'),
        'kept' => $count('kept'),
        'errors' => $count('error'),
        'results' => $results,
    ];
}
