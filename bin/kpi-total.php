<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/paths.php';

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    kpiTotalMain($argv);
}

function kpiTotalMain(array $argv): void
{
    $month = $argv[1] ?? null;
    $agent = $argv[2] ?? 'steve';
    if ($month === null || !preg_match('/^(0?[1-9]|1[0-2])$/', $month)) {
        fwrite(STDERR, "Cú pháp: php bin/kpi-total.php <month> [steve|tony], month từ 1 đến 12.\n");
        exit(1);
    }
    if (!in_array($agent, ['steve', 'tony'], true)) {
        fwrite(STDERR, "Agent không hợp lệ. Chỉ hỗ trợ: steve, tony.\n");
        exit(1);
    }
    $toolRoot = supportToolRoot();
    $results = [];
    foreach (['magento' => 'kpi-magento.php', 'shopify' => 'kpi-shopify.php'] as $name => $script) {
        [$output, $exitCode] = kpiTotalRun(PHP_BINARY, $toolRoot . '/bin/' . $script, $month, $agent, $toolRoot);
        if ($exitCode !== 0) {
            fwrite(STDERR, $output);
            exit($exitCode ?: 1);
        }
        $result = json_decode($output, true);
        if (!is_array($result) || ($result['status'] ?? null) !== 'success') {
            fwrite(STDERR, "Kết quả {$name} không hợp lệ.\n");
            exit(1);
        }
        $results[$name] = $result;
    }
    echo json_encode([
        'status' => 'success',
        'scope' => $results['magento']['scope'],
        'magento_points' => $results['magento']['total_points'],
        'shopify_points' => $results['shopify']['total_points'],
        'total_points' => $results['magento']['total_points'] + $results['shopify']['total_points'],
        'magento_tickets' => $results['magento']['tickets'],
        'shopify_tickets' => $results['shopify']['tickets'],
        'magento_report' => $results['magento']['report'],
        'shopify_report' => $results['shopify']['report'],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION) . PHP_EOL;
}

function kpiTotalRun(string $php, string $script, string $month, string $agent, string $cwd): array
{
    $command = escapeshellarg($php) . ' ' . escapeshellarg($script) . ' ' . escapeshellarg($month) . ' ' . escapeshellarg($agent);
    $descriptor = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $process = proc_open($command, $descriptor, $pipes, $cwd);
    if (!is_resource($process)) {
        return ['Không thể chạy KPI script.\n', 1];
    }
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    return [$exitCode === 0 ? $stdout : $stderr, $exitCode];
}
