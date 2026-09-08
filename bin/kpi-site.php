<?php

declare(strict_types=1);

/**
 * Dựng trang KPI tĩnh (một file HTML) từ RP KPI đã có trong data root.
 *
 * Script này **không** gọi Freshdesk trừ khi có `--refresh`, và **không bao giờ**
 * gọi `shift.php update` — điểm ca chỉ đọc từ snapshot `shift.json` sẵn có.
 * Danh sách tháng, đơn giá ca, mốc thời gian đều sinh lúc build, không hardcode
 * trong template.
 */

require_once __DIR__ . '/../config/paths.php';
require_once __DIR__ . '/shift.php';

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    kpiSiteMain($argv);
}

function kpiSiteMain(array $argv): void
{
    $options = kpiSiteOptions(array_slice($argv, 1));
    $timezone = kpiShiftTimezone();
    $now = new DateTimeImmutable('now', $timezone);
    $year = (int) $now->format('Y');
    $months = $options['months'] ?? kpiSiteDefaultMonths($now);
    $agents = $options['agents'];
    $dataDir = resolveSupportDataDir();
    $out = $options['out'] ?? ($dataDir . '/kpi/site/kpi-site.html');

    if ($options['refresh']) {
        foreach ($months as $month) {
            foreach ($agents as $slug) {
                kpiSiteRefresh($month, $slug);
            }
        }
    }

    $store = kpiShiftLoadStore();
    $rates = kpiShiftConfig()['points'];
    $built = [];
    $skipped = [];
    foreach ($months as $month) {
        $entry = kpiSiteMonth($dataDir, $year, $month, $agents, $store, $rates);
        if ($entry === null) {
            $skipped[] = sprintf('%04d-%02d', $year, $month);
            continue;
        }
        $built[sprintf('%04d-%02d', $year, $month)] = $entry;
    }
    if ($built === []) {
        kpiSiteFail('Không có tháng nào có RP KPI. Chạy kpi-magento.php/kpi-shopify.php trước, hoặc thêm --refresh.');
    }

    $payload = [
        'meta' => [
            'stamp' => $now->format('Y-m-d H:i'),
            'today' => $now->format('d/m'),
            'year' => $year,
            'currentMonth' => $now->format('Y-m'),
            'rates' => $rates,
            'shiftFetchedAt' => $store['fetched_at'] ?? null,
            'timezone' => $timezone->getName(),
        ],
        'agents' => array_map(
            static fn(string $slug): array => ['key' => $slug, 'label' => kpiSiteAgentLabel($slug)],
            $agents
        ),
        'months' => $built,
    ];

    $bytes = kpiSiteWrite($out, $payload);
    echo json_encode([
        'status' => 'success',
        'file' => $out,
        'bytes' => $bytes,
        'months' => array_keys($built),
        'skipped' => $skipped,
        'agents' => $agents,
        'refreshed' => $options['refresh'],
        'generated_at' => $now->format('Y-m-d H:i'),
        'shift_fetched_at' => $store['fetched_at'] ?? null,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
}

/**
 * @return array{months: ?list<int>, agents: list<string>, out: ?string, refresh: bool}
 */
function kpiSiteOptions(array $arguments): array
{
    $options = ['months' => null, 'agents' => ['steve', 'tony'], 'out' => null, 'refresh' => false];
    foreach ($arguments as $argument) {
        if ($argument === '--refresh') {
            $options['refresh'] = true;
            continue;
        }
        if (preg_match('/^--months=(.+)$/', $argument, $matches) === 1) {
            $months = [];
            foreach (explode(',', $matches[1]) as $raw) {
                $raw = trim($raw);
                if (preg_match('/^(0?[1-9]|1[0-2])$/', $raw) !== 1) {
                    kpiSiteFail('Tháng không hợp lệ: ' . $raw . '. Chỉ nhận 1..12.');
                }
                $months[] = (int) $raw;
            }
            $options['months'] = array_values(array_unique($months));
            sort($options['months']);
            continue;
        }
        if (preg_match('/^--agents=(.+)$/', $argument, $matches) === 1) {
            $agents = array_map('trim', explode(',', strtolower($matches[1])));
            foreach ($agents as $slug) {
                if (!isset(kpiShiftConfig()['agents'][$slug])) {
                    kpiSiteFail('Agent chưa khai trong config/local.php:shift.agents: ' . $slug);
                }
            }
            $options['agents'] = array_values(array_unique($agents));
            continue;
        }
        if (preg_match('/^--out=(.+)$/', $argument, $matches) === 1) {
            $options['out'] = normalizeSupportConfiguredPath($matches[1]);
            continue;
        }
        kpiSiteFail('Option không hợp lệ: ' . $argument);
    }
    return $options;
}

/** Mặc định: tháng hiện tại và hai tháng trước, cắt ở tháng 1 vì KPI luôn tính trong năm hiện tại. */
function kpiSiteDefaultMonths(DateTimeImmutable $now): array
{
    $current = (int) $now->format('n');
    $months = array_filter([$current - 2, $current - 1, $current], static fn(int $m): bool => $m >= 1);
    return array_values($months);
}

function kpiSiteAgentLabel(string $slug): string
{
    return ucfirst($slug);
}

/** Chạy lại KPI của một tháng/agent. Đây là bước duy nhất chạm mạng. */
function kpiSiteRefresh(int $month, string $slug): void
{
    $toolRoot = supportToolRoot();
    foreach (['kpi-magento.php', 'kpi-shopify.php'] as $script) {
        $command = sprintf(
            '%s %s %d %s',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($toolRoot . '/bin/' . $script),
            $month,
            escapeshellarg($slug)
        );
        $descriptor = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open($command, $descriptor, $pipes, $toolRoot);
        if (!is_resource($process)) {
            kpiSiteFail('Không chạy được ' . $script);
        }
        stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0) {
            kpiSiteFail($script . ' lỗi ở tháng ' . $month . '/' . $slug . ': ' . trim((string) $stderr));
        }
    }
}

/**
 * Gom data một tháng. Trả `null` nếu tháng đó chưa có RP nào — tháng bị bỏ qua
 * chứ không dựng bảng rỗng gây hiểu nhầm là agent không có ticket.
 */
function kpiSiteMonth(
    string $dataDir,
    int $year,
    int $month,
    array $agents,
    ?array $store,
    array $rates
): ?array {
    $mm = str_pad((string) $month, 2, '0', STR_PAD_LEFT);
    $dir = sprintf('%s/kpi/%04d_%s', $dataDir, $year, $mm);
    if (!is_dir($dir)) {
        return null;
    }

    $start = new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month));
    $end = $start->modify('+1 month');
    $entry = [
        'label' => sprintf('Tháng %d/%d', $month, $year),
        'month' => $month,
        'mm' => $mm,
        'year' => $year,
        'from' => $start->format('Y-m-d'),
        'to' => $end->format('Y-m-d'),
    ];

    $found = false;
    foreach ($agents as $slug) {
        $magentoRp = sprintf('%s/magento_%04d_%s_%s_rp.md', $dir, $year, $mm, $slug);
        $shopifyRp = sprintf('%s/shopify_%04d_%s_%s_rp.md', $dir, $year, $mm, $slug);
        if (!is_file($magentoRp) && !is_file($shopifyRp)) {
            continue;
        }
        $found = true;
        $entry[$slug] = kpiSiteAgent($dir, $year, $mm, $slug, $store, $rates);
    }
    return $found ? $entry : null;
}

function kpiSiteAgent(string $dir, int $year, string $mm, string $slug, ?array $store, array $rates): array
{
    $magentoMd = kpiSiteRead(sprintf('%s/magento_%04d_%s_%s_rp.md', $dir, $year, $mm, $slug));
    $shopifyMd = kpiSiteRead(sprintf('%s/shopify_%04d_%s_%s_rp.md', $dir, $year, $mm, $slug));
    $magentoTags = kpiSiteCsvTags(sprintf('%s/magento_%04d_%s_%s.csv', $dir, $year, $mm, $slug));
    $shopifyTags = kpiSiteCsvTags(sprintf('%s/shopify_%04d_%s_%s.csv', $dir, $year, $mm, $slug));

    $magentoRows = array_map(
        static function (array $row) use ($magentoTags): array {
            $row['tag'] = $magentoTags[$row['id']] ?? '';
            return $row;
        },
        kpiSiteRpRows($magentoMd)
    );
    $shopifyRows = array_map(
        static function (array $row) use ($shopifyTags): array {
            $tag = strtolower($shopifyTags[$row['id']] ?? '');
            return [
                'id' => $row['id'],
                'type' => $row['type'],
                'pt' => $row['pt'],
                'night' => str_contains($tag, 'after-hours') || str_contains($tag, 'after_hours'),
            ];
        },
        kpiSiteRpRows($shopifyMd)
    );

    $shift = $store === null
        ? ['status' => 'missing_data', 'points' => 0]
        : kpiShiftPoints($store, sprintf('%04d-%s', $year, $mm), kpiShiftPersonForAgent($slug));

    $magentoPoints = kpiSiteRpNumber($magentoMd, 'Tổng point');
    $shopifyPoints = kpiSiteRpNumber($shopifyMd, 'Tổng point');

    return [
        'name' => kpiSiteRocketAgent($magentoMd) ?? kpiSiteRocketAgent($shopifyMd) ?? $slug,
        'shiftPerson' => kpiShiftPersonForAgent($slug),
        'updated' => kpiSiteRpStamp($magentoMd) ?? kpiSiteRpStamp($shopifyMd),
        'magento' => [
            'tickets' => (int) kpiSiteRpNumber($magentoMd, 'Số ticket'),
            'points' => $magentoPoints,
            'base' => kpiSiteRpNumber($magentoMd, 'Điểm cơ bản'),
            'bonus' => kpiSiteRpNumber($magentoMd, 'Bonus'),
            'unclassified' => (int) kpiSiteRpNumber($magentoMd, 'Ticket chưa phân loại'),
            'zero' => (int) kpiSiteRpNumber($magentoMd, 'Ticket 0 điểm'),
            'types' => kpiSiteRpTypes($magentoMd),
            'rows' => $magentoRows,
        ],
        'shopify' => [
            'tickets' => (int) kpiSiteRpNumber($shopifyMd, 'Số ticket'),
            'points' => $shopifyPoints,
            'base' => kpiSiteRpNumber($shopifyMd, 'Điểm cơ bản'),
            'bonus' => kpiSiteRpNumber($shopifyMd, 'Bonus ngoài giờ'),
            'unclassified' => (int) kpiSiteRpNumber($shopifyMd, 'Ticket chưa phân loại'),
            'detail' => kpiSiteRpShopifyDetail($shopifyMd),
            'rows' => $shopifyRows,
        ],
        'shift' => [
            'status' => $shift['status'],
            'evening' => $shift['evening_shifts'] ?? 0,
            'weekend' => $shift['weekend_shifts'] ?? 0,
            'holiday' => $shift['holiday_shifts'] ?? 0,
            'eveningPts' => $shift['evening_points'] ?? 0,
            'weekendPts' => $shift['weekend_points'] ?? 0,
            'holidayPts' => $shift['holiday_points'] ?? 0,
            'points' => $shift['points'] ?? 0,
            'specialDays' => kpiSiteSpecialDays($shift, $rates),
        ],
        'ticketPoints' => $magentoPoints + $shopifyPoints,
        'total' => $magentoPoints + $shopifyPoints + ($shift['points'] ?? 0),
    ];
}

function kpiSiteRead(string $path): string
{
    return is_file($path) ? (string) file_get_contents($path) : '';
}

/** Bảng `## Kết quả` của RP: `| ID | Extension | Type | Point |`. */
function kpiSiteRpRows(string $markdown): array
{
    if (preg_match('/## Kết quả\R\R(.*?)\R\R/su', $markdown, $matches) !== 1) {
        return [];
    }
    $rows = [];
    foreach (explode("\n", trim($matches[1])) as $line) {
        if (preg_match('/^\|\s*(\d+)\s*\|(.*?)\|(.*?)\|\s*([\d.]+)\s*\|$/u', trim($line), $cells) !== 1) {
            continue;
        }
        $extension = trim($cells[2]);
        $rows[] = [
            'id' => (int) $cells[1],
            'ext' => ($extension === '-' || $extension === 'N/a') ? '' : $extension,
            'type' => trim($cells[3]),
            'pt' => 0 + $cells[4],
        ];
    }
    return $rows;
}

/** Nhãn số trong RP có hai dạng: `- Nhãn: **12**` và `- **Nhãn: 12**`. */
function kpiSiteRpNumber(string $markdown, string $label): float
{
    $pattern = '/' . preg_quote($label, '/') . ':\s*\*{0,2}([\d.]+)\*{0,2}/u';
    return preg_match($pattern, $markdown, $matches) === 1 ? 0 + $matches[1] : 0.0;
}

function kpiSiteRpStamp(string $markdown): ?string
{
    return preg_match('/Cập nhật:\s*`([^`]+)`/u', $markdown, $matches) === 1 ? $matches[1] : null;
}

function kpiSiteRocketAgent(string $markdown): ?string
{
    return preg_match('/Rocket Agent:\s*\*\*(.+?)\*\*/u', $markdown, $matches) === 1 ? $matches[1] : null;
}

/** Bảng `## Số lượng ticket theo Type`. */
function kpiSiteRpTypes(string $markdown): array
{
    if (preg_match('/## Số lượng ticket theo Type\R\R(.*?)\R\R/su', $markdown, $matches) !== 1) {
        return [];
    }
    $types = [];
    foreach (explode("\n", trim($matches[1])) as $line) {
        if (preg_match('/^\|\s*(Problem|Issue|Question)\s*\|\s*(\d+)\s*\|$/u', trim($line), $cells) === 1) {
            $types[$cells[1]] = (int) $cells[2];
        }
    }
    return $types;
}

/** Bảng `## Shopify Detail`: 6 cột đếm trước cột tổng. */
function kpiSiteRpShopifyDetail(string $markdown): array
{
    $keys = ['Question', 'Question Night', 'Issue', 'Issue Night', 'Problem', 'Problem Night'];
    if (preg_match('/^\|\s*[^|]*\([^|]*\)\s*\|(.+)\|$/mu', $markdown, $matches) !== 1) {
        return array_fill_keys($keys, 0);
    }
    $cells = array_map('trim', explode('|', $matches[1]));
    $detail = [];
    foreach ($keys as $index => $key) {
        $detail[$key] = (int) ($cells[$index] ?? 0);
    }
    return $detail;
}

/** Tag của từng ticket lấy từ CSV, dùng để gắn nhãn bonus và cờ ngoài giờ. */
function kpiSiteCsvTags(string $path): array
{
    if (!is_file($path) || ($handle = fopen($path, 'r')) === false) {
        return [];
    }
    fgetcsv($handle);
    $tags = [];
    while (($row = fgetcsv($handle)) !== false) {
        if (isset($row[0]) && ctype_digit((string) $row[0])) {
            $tags[(int) $row[0]] = trim((string) ($row[5] ?? ''));
        }
    }
    fclose($handle);
    return $tags;
}

/**
 * Ca cuối tuần và ngày lễ, đọc từ `detail` của `kpiShiftPoints()`.
 * Chuỗi có dạng `2026-09-01 chiều lễ`.
 */
function kpiSiteSpecialDays(array $shift, array $rates): array
{
    $weekdays = ['Mon' => 'T2', 'Tue' => 'T3', 'Wed' => 'T4', 'Thu' => 'T5', 'Fri' => 'T6', 'Sat' => 'T7', 'Sun' => 'CN'];
    $days = [];
    foreach (['holiday', 'weekend'] as $tier) {
        foreach ($shift['detail'][$tier] ?? [] as $entry) {
            if (preg_match('/^(\d{4})-(\d{2})-(\d{2})\s+(sáng|chiều|tối)/u', $entry, $matches) !== 1) {
                continue;
            }
            $date = new DateTimeImmutable("{$matches[1]}-{$matches[2]}-{$matches[3]}");
            $days[] = [
                'd' => $matches[3] . '/' . $matches[2],
                'w' => $weekdays[$date->format('D')] ?? $date->format('D'),
                'kind' => $tier === 'holiday' ? 'Lễ' : 'Cuối tuần',
                'slot' => 'Ca ' . $matches[4],
                'pt' => $rates[$tier],
            ];
        }
    }
    usort($days, static fn(array $a, array $b): int => strcmp($a['d'], $b['d']));
    return $days;
}

function kpiSiteWrite(string $out, array $payload): int
{
    $template = supportToolRoot() . '/templates/kpi-site.html';
    if (!is_file($template)) {
        kpiSiteFail('Thiếu template: ' . $template);
    }
    $json = json_encode(
        $payload,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_HEX_TAG
    );
    if ($json === false) {
        kpiSiteFail('Không encode được payload: ' . json_last_error_msg());
    }
    $html = str_replace('__PAYLOAD__', $json, (string) file_get_contents($template));
    if (str_contains($html, '__PAYLOAD__')) {
        kpiSiteFail('Template còn placeholder chưa thay.');
    }

    $directory = dirname($out);
    if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
        kpiSiteFail('Không tạo được thư mục output: ' . $directory);
    }
    if (file_put_contents($out, $html) === false) {
        kpiSiteFail('Không ghi được file: ' . $out);
    }
    return strlen($html);
}

function kpiSiteFail(string $message): never
{
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
}
