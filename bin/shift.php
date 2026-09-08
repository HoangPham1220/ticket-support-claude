<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/paths.php';

const KPI_SHIFT_SHEET_ID = '1VTF5fRFAYdkodu12GhJMGADffDkK05m20hmLd6N5ocY';
const KPI_SHIFT_SHEET_TAB = 'Bảng phân ca';
const KPI_SHIFT_POINT_EVENING = 150;
const KPI_SHIFT_POINT_WEEKEND = 300;
const KPI_SHIFT_POINT_HOLIDAY = 600;

/** Cột trong tab `Bảng phân ca`, đếm từ 0. */
const KPI_SHIFT_COL_DATE = 0;
const KPI_SHIFT_COL_DAY = 1;
const KPI_SHIFT_COL_MORNING = 6;
const KPI_SHIFT_COL_EVENING = 7;
const KPI_SHIFT_COL_WEEKEND = 8;
const KPI_SHIFT_COL_HOLIDAY = 9;

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    kpiShiftMain($argv);
}

function kpiShiftMain(array $argv): void
{
    $command = $argv[1] ?? null;
    $options = kpiShiftOptions(array_slice($argv, 2));
    switch ($command) {
        case 'update':
            echo kpiShiftJson(kpiShiftUpdate($options['anchor'] ?? null));
            return;
        case 'status':
            echo kpiShiftJson(kpiShiftStatus($options['anchor'] ?? null));
            return;
        case 'kpi':
            $month = $argv[2] ?? null;
            $agent = strtolower($argv[3] ?? 'steve');
            echo kpiShiftJson(kpiShiftKpiCommand($month, $agent));
            return;
        default:
            kpiShiftFail(
                "Cú pháp:\n"
                . "  php bin/shift.php update [--anchor=YYYY-MM]\n"
                . "  php bin/shift.php status [--anchor=YYYY-MM]\n"
                . "  php bin/shift.php kpi <month> [steve|tony]"
            );
    }
}

/**
 * @param array<int, string> $arguments
 * @return array<string, string>
 */
function kpiShiftOptions(array $arguments): array
{
    $options = [];
    foreach ($arguments as $argument) {
        if (preg_match('/^--anchor=(\d{4})-(0[1-9]|1[0-2])$/', $argument, $matches) === 1) {
            $options['anchor'] = $matches[1] . '-' . $matches[2];
            continue;
        }
        if (str_starts_with($argument, '--')) {
            kpiShiftFail('Option không hợp lệ: ' . $argument);
        }
    }
    return $options;
}

/** @return array{sheet_id: string, tab: string, agents: array<string, string>, points: array{evening: int, weekend: int, holiday: int}} */
function kpiShiftConfig(): array
{
    $configured = supportLocalConfig()['shift'] ?? [];
    if (!is_array($configured)) {
        throw new RuntimeException('config/local.php: shift phải là array.');
    }
    $sheetId = trim((string) ($configured['sheet_id'] ?? KPI_SHIFT_SHEET_ID));
    if (preg_match('/^[A-Za-z0-9_-]{20,}$/', $sheetId) !== 1) {
        kpiShiftFail('shift.sheet_id không hợp lệ trong config/local.php.');
    }
    $tab = trim((string) ($configured['tab'] ?? KPI_SHIFT_SHEET_TAB));
    if ($tab === '') {
        kpiShiftFail('shift.tab không được để trống.');
    }
    $agents = $configured['agents'] ?? ['steve' => 'Hoàng PH', 'tony' => 'Hữu HH'];
    if (!is_array($agents) || $agents === []) {
        kpiShiftFail('shift.agents phải là map slug => tên trong sheet.');
    }
    $points = $configured['points'] ?? [];
    return [
        'sheet_id' => $sheetId,
        'tab' => $tab,
        'agents' => array_map(static fn($name): string => trim((string) $name), $agents),
        'points' => [
            'evening' => (int) ($points['evening'] ?? KPI_SHIFT_POINT_EVENING),
            'weekend' => (int) ($points['weekend'] ?? KPI_SHIFT_POINT_WEEKEND),
            'holiday' => (int) ($points['holiday'] ?? KPI_SHIFT_POINT_HOLIDAY),
        ],
    ];
}

function kpiShiftTimezone(): DateTimeZone
{
    return new DateTimeZone(getenv('SUPPORT_TIMEZONE') ?: 'Asia/Ho_Chi_Minh');
}

function kpiShiftStorePath(): string
{
    return resolveSupportDataDir() . '/shift/shift.json';
}

/**
 * Tháng trước, tháng hiện tại, tháng sau — tính theo anchor hoặc theo `now`.
 *
 * @return array<int, string>
 */
function kpiShiftTargetMonths(?string $anchor = null): array
{
    $timezone = kpiShiftTimezone();
    $base = $anchor === null
        ? new DateTimeImmutable('now', $timezone)
        : new DateTimeImmutable($anchor . '-01', $timezone);
    $current = $base->modify('first day of this month');
    return [
        $current->modify('-1 month')->format('Y-m'),
        $current->format('Y-m'),
        $current->modify('+1 month')->format('Y-m'),
    ];
}

function kpiShiftCurrentMonthKey(?string $anchor = null): string
{
    return kpiShiftTargetMonths($anchor)[1];
}

function kpiShiftSheetUrl(string $sheetId, string $tab): string
{
    return sprintf(
        'https://docs.google.com/spreadsheets/d/%s/gviz/tq?tqx=out:csv&sheet=%s',
        $sheetId,
        rawurlencode($tab)
    );
}

function kpiShiftFetch(string $url): string
{
    $handle = curl_init($url);
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => ['Accept: text/csv'],
    ]);
    $body = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
    $error = curl_error($handle);
    curl_close($handle);
    if ($body === false) {
        kpiShiftFail('Không gọi được Google Sheets: ' . $error);
    }
    if ($status < 200 || $status >= 300) {
        kpiShiftFail("Google Sheets trả HTTP {$status}. Kiểm tra sheet còn chia sẻ link công khai không.");
    }
    $body = (string) $body;
    if ($body === '' || str_starts_with(ltrim($body), '<')) {
        kpiShiftFail('Google Sheets trả HTML thay vì CSV. Sheet không public hoặc tên tab sai.');
    }
    return $body;
}

/**
 * @return array<int, array<int, string>>
 */
function kpiShiftParseCsv(string $csv): array
{
    $stream = fopen('php://temp', 'r+');
    if ($stream === false) {
        kpiShiftFail('Không mở được buffer để đọc CSV.');
    }
    fwrite($stream, $csv);
    rewind($stream);
    $rows = [];
    while (($row = fgetcsv($stream)) !== false) {
        if ($row === [null] || $row === false) {
            continue;
        }
        $rows[] = array_map(static fn($cell): string => trim((string) $cell), $row);
    }
    fclose($stream);
    if ($rows === []) {
        kpiShiftFail('CSV rỗng, không có dòng nào để đọc.');
    }
    return $rows;
}

/**
 * Layout của tab có thể bị đổi. Kiểm tra header trước khi tin vào chỉ số cột.
 *
 * @param array<int, array<int, string>> $rows
 */
function kpiShiftAssertLayout(array $rows): void
{
    foreach (array_slice($rows, 0, 5) as $row) {
        $morning = kpiShiftFlatten($row[KPI_SHIFT_COL_MORNING] ?? '');
        $evening = kpiShiftFlatten($row[KPI_SHIFT_COL_EVENING] ?? '');
        if (str_contains($morning, 'Ca sáng thứ 7') && str_contains($evening, 'Ca tối')) {
            return;
        }
    }
    kpiShiftFail(
        'Không tìm thấy header quen thuộc ở cột G/H (`TS - Ca sáng thứ 7/lễ`, `TS - Ca tối`). '
        . 'Layout tab đã đổi, cập nhật lại KPI_SHIFT_COL_* trước khi chạy tiếp.'
    );
}

function kpiShiftFlatten(string $value): string
{
    return trim(preg_replace('/\s+/u', ' ', $value) ?? '');
}

/**
 * @return array{date: string, weekday: string, morning: string, evening: string, weekend: bool, holiday: bool}|null
 */
function kpiShiftRow(array $row): ?array
{
    $rawDate = $row[KPI_SHIFT_COL_DATE] ?? '';
    if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $rawDate, $matches) !== 1) {
        return null;
    }
    $date = sprintf('%04d-%02d-%02d', (int) $matches[3], (int) $matches[1], (int) $matches[2]);
    if (!checkdate((int) $matches[1], (int) $matches[2], (int) $matches[3])) {
        return null;
    }
    return [
        'date' => $date,
        'weekday' => $row[KPI_SHIFT_COL_DAY] ?? '',
        'morning' => $row[KPI_SHIFT_COL_MORNING] ?? '',
        'evening' => $row[KPI_SHIFT_COL_EVENING] ?? '',
        'weekend' => strtoupper($row[KPI_SHIFT_COL_WEEKEND] ?? '') === 'TRUE',
        'holiday' => strtoupper($row[KPI_SHIFT_COL_HOLIDAY] ?? '') === 'TRUE',
    ];
}

/**
 * Bậc giá của một ngày trực. Ngày lễ ăn giá riêng và được xét trước, vì lễ rơi vào
 * T7/CN thì vẫn tính giá lễ. T7/CN hoặc ngày được đánh cờ Weekend ăn giá cuối tuần.
 * Ngày thường trả `null`: chỉ ca tối được tính, theo giá ca tối.
 *
 * @return 'holiday'|'weekend'|null
 */
function kpiShiftDayTier(array $day): ?string
{
    if ((bool) $day['holiday']) {
        return 'holiday';
    }
    $weekday = strtolower(substr(trim((string) $day['weekday']), 0, 3));
    if (in_array($weekday, ['sat', 'sun'], true) || (bool) $day['weekend']) {
        return 'weekend';
    }
    return null;
}

function kpiShiftUpdate(?string $anchor = null): array
{
    $config = kpiShiftConfig();
    $months = kpiShiftTargetMonths($anchor);
    $url = kpiShiftSheetUrl($config['sheet_id'], $config['tab']);
    $rows = kpiShiftParseCsv(kpiShiftFetch($url));
    kpiShiftAssertLayout($rows);

    $days = [];
    $skipped = 0;
    foreach ($rows as $row) {
        $day = kpiShiftRow($row);
        if ($day === null) {
            $skipped++;
            continue;
        }
        if (!in_array(substr($day['date'], 0, 7), $months, true)) {
            continue;
        }
        $days[$day['date']] = $day;
    }
    ksort($days);

    $buckets = array_fill_keys($months, []);
    foreach ($days as $date => $day) {
        $buckets[substr($date, 0, 7)][] = $day;
    }

    $now = new DateTimeImmutable('now', kpiShiftTimezone());
    $store = [
        'source' => [
            'sheet_id' => $config['sheet_id'],
            'tab' => $config['tab'],
            'url' => $url,
        ],
        'fetched_at' => $now->format('Y-m-d H:i'),
        'timezone' => $now->getTimezone()->getName(),
        'points' => $config['points'],
        'agents' => $config['agents'],
        'months' => $months,
        'current_month' => $months[1],
        'days' => $buckets,
    ];
    kpiShiftWriteStore($store);

    $counts = [];
    foreach ($months as $month) {
        $counts[$month] = count($buckets[$month]);
    }
    return [
        'status' => 'success',
        'action' => 'update',
        'file' => kpiShiftStorePath(),
        'fetched_at' => $store['fetched_at'],
        'months' => $months,
        'days_per_month' => $counts,
        'total_days' => count($days),
        'rows_ignored' => $skipped,
    ];
}

function kpiShiftWriteStore(array $store): void
{
    $path = kpiShiftStorePath();
    $directory = dirname($path);
    if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
        kpiShiftFail('Không thể tạo thư mục shift: ' . $directory);
    }
    $json = json_encode($store, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false || file_put_contents($path, $json . PHP_EOL) === false) {
        kpiShiftFail('Không thể ghi file shift: ' . $path);
    }
}

/** @return array|null null khi chưa từng chạy `update`. */
function kpiShiftLoadStore(): ?array
{
    $path = kpiShiftStorePath();
    if (!is_file($path)) {
        return null;
    }
    $decoded = json_decode((string) file_get_contents($path), true);
    if (!is_array($decoded) || !isset($decoded['days']) || !is_array($decoded['days'])) {
        kpiShiftFail('File shift hỏng, chạy lại `php bin/shift.php update`: ' . $path);
    }
    return $decoded;
}

/**
 * Trạng thái data đã lưu. `needs_update` = true thì Claude phải hỏi user trước
 * khi gọi `update`, không tự chạy.
 */
function kpiShiftStatus(?string $anchor = null): array
{
    $store = kpiShiftLoadStore();
    $currentMonth = kpiShiftCurrentMonthKey($anchor);
    if ($store === null) {
        return [
            'status' => 'success',
            'action' => 'status',
            'file' => kpiShiftStorePath(),
            'data' => 'missing',
            'current_month' => $currentMonth,
            'has_current_month' => false,
            'needs_update' => true,
            'reason' => 'Chưa có file shift, cần chạy update-shift.',
        ];
    }
    $stored = array_keys($store['days']);
    $daysCurrent = count($store['days'][$currentMonth] ?? []);
    $hasCurrent = $daysCurrent > 0;
    return [
        'status' => 'success',
        'action' => 'status',
        'file' => kpiShiftStorePath(),
        'data' => 'ok',
        'fetched_at' => $store['fetched_at'] ?? null,
        'months' => $stored,
        'days_per_month' => array_map('count', $store['days']),
        'current_month' => $currentMonth,
        'has_current_month' => $hasCurrent,
        'needs_update' => !$hasCurrent,
        'reason' => $hasCurrent
            ? 'Tháng hiện tại đã có trong data đã lưu.'
            : 'Tháng hiện tại chưa có ngày nào trong data đã lưu, cần hỏi user có update-shift không.',
    ];
}

/**
 * Điểm ca của một người trong một tháng, đọc từ file đã lưu. Không gọi mạng.
 *
 * @return array{status: string, month: string, person: string, evening_shifts: int, weekend_shifts: int, holiday_shifts: int, evening_points: int, weekend_points: int, holiday_points: int, points: int, detail: array<string, array<int, string>>}
 */
function kpiShiftPoints(?array $store, string $monthKey, string $person): array
{
    $empty = [
        'status' => 'missing_data',
        'month' => $monthKey,
        'person' => $person,
        'evening_shifts' => 0,
        'weekend_shifts' => 0,
        'holiday_shifts' => 0,
        'evening_points' => 0,
        'weekend_points' => 0,
        'holiday_points' => 0,
        'points' => 0,
        'detail' => ['evening' => [], 'weekend' => [], 'holiday' => []],
    ];
    if ($store === null) {
        return $empty;
    }
    $days = $store['days'][$monthKey] ?? null;
    if (!is_array($days) || $days === []) {
        return ['status' => 'missing_month'] + $empty;
    }
    $rates = [
        'evening' => (int) ($store['points']['evening'] ?? KPI_SHIFT_POINT_EVENING),
        'weekend' => (int) ($store['points']['weekend'] ?? KPI_SHIFT_POINT_WEEKEND),
        'holiday' => (int) ($store['points']['holiday'] ?? KPI_SHIFT_POINT_HOLIDAY),
    ];
    $detail = ['evening' => [], 'weekend' => [], 'holiday' => []];
    foreach ($days as $day) {
        $tier = kpiShiftDayTier($day);
        $suffix = $tier === 'holiday' ? ' lễ' : ' T7/CN';
        if (trim((string) $day['morning']) === $person) {
            // Ca sáng chỉ được xếp vào ngày lễ / cuối tuần; ngày thường lỡ có thì giữ giá cuối tuần.
            $detail[$tier ?? 'weekend'][] = $day['date'] . ' sáng' . $suffix;
        }
        if (trim((string) $day['evening']) === $person) {
            $detail[$tier ?? 'evening'][] = $day['date'] . ($tier === null ? ' tối' : ' chiều' . $suffix);
        }
    }
    $shifts = array_map('count', $detail);
    $points = [];
    foreach ($shifts as $tier => $count) {
        $points[$tier] = $count * $rates[$tier];
    }
    return [
        'status' => 'ok',
        'month' => $monthKey,
        'person' => $person,
        'evening_shifts' => $shifts['evening'],
        'weekend_shifts' => $shifts['weekend'],
        'holiday_shifts' => $shifts['holiday'],
        'evening_points' => $points['evening'],
        'weekend_points' => $points['weekend'],
        'holiday_points' => $points['holiday'],
        'points' => array_sum($points),
        'detail' => $detail,
    ];
}

/** Slug KPI (`steve`, `tony`) → tên hiển thị trong sheet phân ca. */
function kpiShiftPersonForAgent(string $slug): string
{
    $agents = kpiShiftConfig()['agents'];
    if (!isset($agents[$slug])) {
        kpiShiftFail('Agent chưa được map sang tên trong sheet phân ca: ' . $slug);
    }
    return $agents[$slug];
}

/** Tháng KPI (1..12) của năm hiện tại → khoá `YYYY-MM`. */
function kpiShiftMonthKeyForKpi(int $month): string
{
    $now = new DateTimeImmutable('now', kpiShiftTimezone());
    return sprintf('%04d-%02d', (int) $now->format('Y'), $month);
}

function kpiShiftKpiCommand(?string $month, string $agent): array
{
    if ($month === null || preg_match('/^(0?[1-9]|1[0-2])$/', $month) !== 1) {
        kpiShiftFail('Cú pháp: php bin/shift.php kpi <month> [steve|tony], month từ 1 đến 12.');
    }
    $person = kpiShiftPersonForAgent($agent);
    $store = kpiShiftLoadStore();
    $result = kpiShiftPoints($store, kpiShiftMonthKeyForKpi((int) $month), $person);
    return [
        'status' => 'success',
        'action' => 'kpi',
        'agent' => $agent,
        'shift' => $result,
        'file' => kpiShiftStorePath(),
        'fetched_at' => $store['fetched_at'] ?? null,
    ];
}

function kpiShiftJson(array $payload): string
{
    return json_encode(
        $payload,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION
    ) . PHP_EOL;
}

function kpiShiftFail(string $message): never
{
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
}
