<?php

declare(strict_types=1);

function supportToolRoot(): string
{
    return dirname(__DIR__);
}

/**
 * @return array{data_dir?: string, api_key_file?: string, default_site?: string, sites?: array<string, string>}
 */
function supportLocalConfig(): array
{
    static $config;
    if ($config !== null) {
        return $config;
    }

    $path = supportToolRoot() . '/config/local.php';
    if (!is_file($path)) {
        return $config = [];
    }

    $loaded = require $path;
    if (!is_array($loaded)) {
        throw new RuntimeException('config/local.php phải return một array.');
    }
    return $config = $loaded;
}

function resolveSupportDataDir(?string $dataDir = null): string
{
    $configured = $dataDir;
    if ($configured === null) {
        $environmentValue = getenv('SUPPORT_DATA_DIR');
        $configured = $environmentValue === false ? null : $environmentValue;
    }
    if ($configured === null) {
        $configured = supportLocalConfig()['data_dir'] ?? (supportToolRoot() . '/data');
    }

    $configured = trim((string) $configured);
    if ($configured === '') {
        throw new InvalidArgumentException('SUPPORT_DATA_DIR không được để trống.');
    }
    if (!str_starts_with($configured, '/')) {
        $configured = supportToolRoot() . '/' . $configured;
    }

    $resolved = normalizeSupportPath($configured);
    $toolRoot = normalizeSupportPath(supportToolRoot());
    if ($resolved === '/' || $resolved === $toolRoot) {
        throw new InvalidArgumentException(
            'Thư mục ticket data phải là thư mục chuyên biệt, không được là filesystem root hoặc tool root.'
        );
    }
    return $resolved;
}

/**
 * @return array{root: string, pdf: string, rp: string, tickets: string, customize: string, kpi: string, shift: string, state: string}
 */
function supportDataPaths(?string $dataDir = null): array
{
    $root = resolveSupportDataDir($dataDir);
    return [
        'root' => $root,
        'pdf' => $root . '/pdf',
        'rp' => $root . '/rp',
        'tickets' => $root . '/tickets',
        'customize' => $root . '/customize',
        'kpi' => $root . '/kpi',
        'shift' => $root . '/shift',
        'state' => $root . '/state',
    ];
}

function supportDefaultApiKeyFile(): string
{
    $environmentValue = getenv('FRESHDESK_API_KEY_FILE');
    if ($environmentValue !== false && trim($environmentValue) !== '') {
        return normalizeSupportConfiguredPath($environmentValue);
    }
    $configured = supportLocalConfig()['api_key_file'] ?? (supportToolRoot() . '/.freshdesk_api_key');
    return normalizeSupportConfiguredPath((string) $configured);
}

/** @return array<string, string> */
function supportConfiguredSites(): array
{
    $configured = supportLocalConfig()['sites'] ?? [];
    if (!is_array($configured)) {
        throw new RuntimeException('config/local.php: sites phải là array.');
    }

    $sites = [];
    foreach ($configured as $alias => $root) {
        if (!is_string($alias) || !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]*$/', $alias)) {
            throw new RuntimeException('Site alias không hợp lệ trong config/local.php.');
        }
        if (!is_string($root) || trim($root) === '') {
            throw new RuntimeException('Magento root không hợp lệ cho site ' . $alias . '.');
        }
        $sites[$alias] = resolveMagentoRootPath($root);
    }
    return $sites;
}

/**
 * @return array{alias: string, root: string}
 */
function resolveSupportSite(?string $site = null, ?string $magentoRoot = null): array
{
    $explicitRoot = $magentoRoot ?? supportEnvironmentValue('SUPPORT_MAGENTO_ROOT');
    $site = $site ?? supportEnvironmentValue('SUPPORT_SITE');
    $sites = supportConfiguredSites();

    if ($explicitRoot !== null) {
        $root = resolveMagentoRootPath($explicitRoot);
        $alias = $site ?? supportSiteAliasForRoot($root, $sites) ?? basename($root);
        assertSupportSiteAlias($alias);
        return ['alias' => $alias, 'root' => $root];
    }

    $site ??= isset(supportLocalConfig()['default_site'])
        ? trim((string) supportLocalConfig()['default_site'])
        : null;
    if ($site === null || $site === '') {
        throw new InvalidArgumentException(
            'Thiếu Magento site. Dùng --site=<alias>, --magento-root=<path> hoặc SUPPORT_SITE.'
        );
    }
    assertSupportSiteAlias($site);
    if (!isset($sites[$site])) {
        throw new InvalidArgumentException('Site chưa được khai báo trong config/local.php: ' . $site);
    }
    return ['alias' => $site, 'root' => $sites[$site]];
}

function assertSupportSiteAlias(string $alias): void
{
    if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]*$/', $alias)) {
        throw new InvalidArgumentException('Site alias không hợp lệ: ' . $alias);
    }
}

function resolveMagentoRootPath(string $path): string
{
    $path = normalizeSupportConfiguredPath($path);
    $resolved = realpath($path);
    if ($resolved === false || !is_dir($resolved)) {
        throw new InvalidArgumentException('Magento root không tồn tại: ' . $path);
    }
    foreach (['app/code', 'app/etc', 'bin/magento'] as $required) {
        if (!file_exists($resolved . '/' . $required)) {
            throw new InvalidArgumentException('Magento root thiếu ' . $required . ': ' . $resolved);
        }
    }
    return $resolved;
}

/** @param array<string, string> $sites */
function supportSiteAliasForRoot(string $root, array $sites): ?string
{
    foreach ($sites as $alias => $configuredRoot) {
        if ($configuredRoot === $root) {
            return $alias;
        }
    }
    return null;
}

function supportSiteStateFile(array $paths, string $siteAlias): string
{
    return $paths['state'] . '/sites/' . $siteAlias . '/current.json';
}

function supportDefaultSiteStateFile(array $paths): string
{
    return $paths['customize'] . '/current.json';
}

function normalizeSupportConfiguredPath(string $path): string
{
    $path = trim($path);
    if ($path === '') {
        throw new InvalidArgumentException('Đường dẫn cấu hình không được để trống.');
    }
    return str_starts_with($path, '/') ? $path : supportToolRoot() . '/' . $path;
}

function normalizeSupportPath(string $path): string
{
    $path = rtrim($path, '/');
    $path = $path === '' ? '/' : $path;
    return realpath($path) ?: $path;
}

function supportEnvironmentValue(string $name): ?string
{
    $value = getenv($name);
    return $value === false || trim($value) === '' ? null : trim($value);
}

/**
 * @param array{root: string, pdf: string, rp: string, tickets: string, customize: string, kpi: string, shift: string, state: string} $paths
 */
function ensureSupportDataLayout(array $paths): void
{
    $directories = [
        $paths['root'],
        $paths['pdf'],
        $paths['pdf'] . '/done',
        $paths['rp'],
        $paths['rp'] . '/done',
        $paths['tickets'],
        $paths['tickets'] . '/done',
        $paths['customize'],
        $paths['customize'] . '/done',
        $paths['kpi'],
        $paths['shift'],
        $paths['state'],
        $paths['state'] . '/sites',
    ];

    foreach ($directories as $directory) {
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Không thể tạo thư mục ticket data: ' . $directory);
        }
    }
}

/**
 * Slug KPI => giá trị custom field `Rocket Agent` trên Freshdesk.
 *
 * Danh sách lấy từ `GET /api/v2/ticket_fields` (field `rocket_agent`), giữ đúng
 * thứ tự Freshdesk trả về. Quy ước slug: phần tên trước dấu ngoặc, bỏ dấu,
 * viết thường — khớp với 4 slug đã dùng từ trước (`steve`, `tony`, `logan`,
 * `dat`) nên không phá tên file KPI cũ.
 *
 * Ghi đè hoặc bổ sung bằng khoá `rocket_agents` trong config/local.php.
 *
 * @return array<string, string>
 */
function supportRocketAgents(): array
{
    $defaults = [
        'nghia' => 'Nghĩa (Karlis)',
        'logan' => 'Logan (An)',
        'steve' => 'Steve (Hoàng)',
        'tony' => 'Tony (Hữu)',
        'cs-team' => 'CS Team',
        'tram' => 'Trâm (Anna)',
        'chuc' => 'Chức (Neil)',
        'ha' => 'Hà (Elle)',
        'brian' => 'Brian',
        'nga' => 'Nga (Summer)',
        'jacker' => 'Jacker',
        'linh' => 'Linh (Luna)',
        'thai' => 'Thai (Eric)',
        'dev' => 'Dev',
        'trung' => 'Trung (Prime)',
        'dung' => 'Dũng (Hank)',
        'nam' => 'Nam (Masu)',
        'phu' => 'Phú (Onesh)',
        'chien' => 'Chiến(Lee)',
        'quang' => 'Quang (Ares)',
        'hieu' => 'Hiếu (Titan)',
        'dat' => 'Đạt (Ace)',
        'nhat' => 'Nhật (Dom)',
        'giap' => 'Giáp (Shox)',
    ];

    $configured = supportLocalConfig()['rocket_agents'] ?? [];
    if (!is_array($configured) || $configured === []) {
        return $defaults;
    }

    return array_merge($defaults, array_map(static fn($v): string => trim((string) $v), $configured));
}
