<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/paths.php';

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    exit(customizeMain($argv));
}

function customizeMain(array $argv): int
{
    try {
        $arguments = parseCustomizeArguments($argv);
        if ($arguments['command'] === 'help') {
            printCustomizeHelp();
            return 0;
        }

        $paths = supportDataPaths($arguments['data_dir']);
        ensureSupportDataLayout($paths);
        $site = resolveSupportSite($arguments['site'], $arguments['magento_root']);
        setCustomizeSiteContext($site);

        return match ($arguments['command']) {
            'create' => createCustomizeWorkspace($arguments, $paths),
            'adopt' => adoptCustomizeWorkspace($arguments, $paths),
            'activate' => activateCustomizeWorkspace($arguments, $paths),
            'deactivate' => deactivateCustomizeWorkspace($arguments, $paths),
            'focus' => focusCustomizeWorkspace($arguments, $paths),
            'status' => showCustomizeStatus($arguments, $paths),
            'archive' => archiveCustomizeWorkspace($arguments, $paths),
            default => throw new InvalidArgumentException('Lệnh customize không hợp lệ.'),
        };
    } catch (Throwable $exception) {
        fwrite(STDERR, 'Error: ' . $exception->getMessage() . PHP_EOL);
        return 1;
    }
}

/**
 * @return array{
 *     command: string,
 *     ticket_id: int|null,
 *     module: string|null,
 *     from: string|null,
 *     depends: string|null,
 *     data_dir: string|null,
 *     site: string|null,
 *     magento_root: string|null
 * }
 */
function parseCustomizeArguments(array $argv): array
{
    $arguments = array_slice($argv, 1);
    $command = array_shift($arguments) ?? 'help';
    if ($command === '--help' || $command === '-h') {
        $command = 'help';
    }

    $result = [
        'command' => $command,
        'ticket_id' => null,
        'module' => null,
        'from' => null,
        'depends' => null,
        'data_dir' => null,
        'site' => null,
        'magento_root' => null,
    ];
    $positionals = [];

    foreach ($arguments as $argument) {
        if (str_starts_with($argument, '--from=')) {
            $result['from'] = requireCustomizeOptionValue($argument, '--from=');
            continue;
        }
        if (str_starts_with($argument, '--depends=')) {
            $result['depends'] = requireCustomizeOptionValue($argument, '--depends=');
            continue;
        }
        if (str_starts_with($argument, '--data-dir=')) {
            $result['data_dir'] = requireCustomizeOptionValue($argument, '--data-dir=');
            continue;
        }
        if (str_starts_with($argument, '--site=')) {
            $result['site'] = requireCustomizeOptionValue($argument, '--site=');
            continue;
        }
        if (str_starts_with($argument, '--magento-root=')) {
            $result['magento_root'] = requireCustomizeOptionValue($argument, '--magento-root=');
            continue;
        }
        if ($argument === '--help' || $argument === '-h') {
            $result['command'] = 'help';
            continue;
        }
        if (str_starts_with($argument, '--')) {
            throw new InvalidArgumentException('Option không hợp lệ: ' . $argument);
        }
        $positionals[] = $argument;
    }

    if ($result['command'] === 'help') {
        return $result;
    }

    $commandsWithTicketAndModule = ['create', 'adopt', 'activate'];
    if (in_array($result['command'], $commandsWithTicketAndModule, true)) {
        if (count($positionals) !== 2) {
            throw new InvalidArgumentException(
                sprintf('%s cần <ticket_id> và <Vendor/Module>.', $result['command'])
            );
        }
        $result['ticket_id'] = parseCustomizeTicketId($positionals[0]);
        $result['module'] = normalizeCustomizeModule($positionals[1]);
        return $result;
    }

    if ($result['command'] === 'archive') {
        if (count($positionals) !== 1) {
            throw new InvalidArgumentException('archive cần <ticket_id>.');
        }
        $result['ticket_id'] = parseCustomizeTicketId($positionals[0]);
        return $result;
    }

    if (in_array($result['command'], ['deactivate', 'focus'], true)) {
        if (count($positionals) !== 1) {
            throw new InvalidArgumentException($result['command'] . ' cần <Vendor/Module>.');
        }
        $result['module'] = normalizeCustomizeModule($positionals[0]);
        return $result;
    }

    if ($result['command'] === 'status') {
        if (count($positionals) > 1) {
            throw new InvalidArgumentException('status chỉ nhận tối đa một <Vendor/Module>.');
        }
        $result['module'] = isset($positionals[0]) ? normalizeCustomizeModule($positionals[0]) : null;
        return $result;
    }

    throw new InvalidArgumentException('Lệnh không hợp lệ: ' . $result['command']);
}

function requireCustomizeOptionValue(string $argument, string $prefix): string
{
    $value = trim(substr($argument, strlen($prefix)));
    if ($value === '') {
        throw new InvalidArgumentException($prefix . ' không được để trống.');
    }
    return $value;
}

function parseCustomizeTicketId(string $value): int
{
    if (!preg_match('/^[1-9][0-9]*$/', $value)) {
        throw new InvalidArgumentException('Ticket ID phải là số nguyên dương.');
    }
    return (int) $value;
}

function normalizeCustomizeModule(string $module): string
{
    $module = trim(str_replace('\\', '/', $module), '/');
    if (!preg_match('/^[A-Z][A-Za-z0-9]*\/[A-Z][A-Za-z0-9]*$/', $module)) {
        throw new InvalidArgumentException('Module phải có format Vendor/Module, ví dụ Mageplaza/ProductFeedCustom.');
    }
    return $module;
}

/**
 * @param array{ticket_id: int, module: string, from: string|null, depends: string|null} $arguments
 * @param array{customize: string} $paths
 */
function createCustomizeWorkspace(array $arguments, array $paths): int
{
    $workspace = customizeWorkspaceModulePath($paths, $arguments['ticket_id'], $arguments['module']);
    assertCustomizeWorkspaceAvailable($workspace);
    ensureCustomizeDirectory(dirname($workspace));

    try {
        if ($arguments['from'] !== null) {
            $source = resolveCustomizeSourcePath($arguments['from']);
            copyCustomizeDirectory($source, $workspace);
        } else {
            scaffoldCustomizeModule($workspace, $arguments['module'], $arguments['depends']);
        }
        validateCustomizeModuleIdentity($workspace, $arguments['module']);
        ensureCustomizeWebAccess($paths, $arguments['ticket_id'], $workspace);
    } catch (Throwable $exception) {
        removeCustomizeDirectory($workspace);
        throw $exception;
    }
    updateCustomizeMetadata($paths, $arguments['ticket_id'], $arguments['module'], 'inactive');
    outputCustomizeJson([
        'result' => 'created',
        'ticket_id' => $arguments['ticket_id'],
        'module' => $arguments['module'],
        'workspace' => $workspace,
        'active' => false,
    ]);
    return 0;
}

/**
 * @param array{ticket_id: int, module: string} $arguments
 * @param array{customize: string} $paths
 */
function adoptCustomizeWorkspace(array $arguments, array $paths): int
{
    $appCodeModule = customizeAppCodeModulePath($arguments['module']);
    if (is_link($appCodeModule)) {
        throw new RuntimeException('Module trong app/code đã là symlink; dùng status hoặc activate.');
    }
    if (!is_dir($appCodeModule)) {
        throw new RuntimeException('Không tìm thấy module thật để adopt: ' . $appCodeModule);
    }

    validateCustomizeModuleIdentity($appCodeModule, $arguments['module']);
    $workspace = customizeWorkspaceModulePath($paths, $arguments['ticket_id'], $arguments['module']);
    assertCustomizeWorkspaceAvailable($workspace);
    ensureCustomizeDirectory(dirname($workspace));

    if (!rename($appCodeModule, $workspace)) {
        throw new RuntimeException('Không thể chuyển module vào workspace: ' . $workspace);
    }

    try {
        ensureCustomizeWebAccess($paths, $arguments['ticket_id'], $workspace);
        createCustomizeSymlink($workspace, $appCodeModule);
    } catch (Throwable $exception) {
        if (!rename($workspace, $appCodeModule)) {
            throw new RuntimeException(
                $exception->getMessage() . '; rollback cũng thất bại, module đang tại: ' . $workspace
            );
        }
        throw $exception;
    }

    updateCustomizeMetadata($paths, $arguments['ticket_id'], $arguments['module'], 'active');
    setCurrentCustomizeWorkspace($paths, $arguments['ticket_id'], $arguments['module'], $workspace);
    outputCustomizeJson([
        'result' => 'adopted',
        'ticket_id' => $arguments['ticket_id'],
        'module' => $arguments['module'],
        'workspace' => $workspace,
        'app_code_link' => $appCodeModule,
        'active' => true,
    ]);
    return 0;
}

/**
 * @param array{ticket_id: int, module: string} $arguments
 * @param array{customize: string} $paths
 */
function activateCustomizeWorkspace(array $arguments, array $paths): int
{
    $workspace = customizeWorkspaceModulePath($paths, $arguments['ticket_id'], $arguments['module']);
    if (!is_dir($workspace)) {
        throw new RuntimeException('Workspace không tồn tại: ' . $workspace);
    }
    validateCustomizeModuleIdentity($workspace, $arguments['module']);
    assertCustomizeWorkspaceNotActiveElsewhere($workspace, $arguments['module']);
    ensureCustomizeWebAccess($paths, $arguments['ticket_id'], $workspace);

    $appCodeModule = customizeAppCodeModulePath($arguments['module']);
    $previousTarget = null;
    if (is_link($appCodeModule)) {
        $currentTarget = realpath($appCodeModule);
        if ($currentTarget !== false && $currentTarget === realpath($workspace)) {
            updateCustomizeMetadata($paths, $arguments['ticket_id'], $arguments['module'], 'active');
            setCurrentCustomizeWorkspace($paths, $arguments['ticket_id'], $arguments['module'], $workspace);
            outputCustomizeJson([
                'result' => 'already_active',
                'ticket_id' => $arguments['ticket_id'],
                'module' => $arguments['module'],
                'workspace' => $workspace,
                'app_code_link' => $appCodeModule,
                'active' => true,
            ]);
            return 0;
        }
        $previousTarget = readlink($appCodeModule);
        if ($previousTarget === false || !unlink($appCodeModule)) {
            throw new RuntimeException('Không thể gỡ symlink hiện tại: ' . $appCodeModule);
        }
    } elseif (file_exists($appCodeModule)) {
        throw new RuntimeException(
            'Đích app/code đang là file hoặc thư mục thật; không ghi đè: ' . $appCodeModule
        );
    }

    try {
        createCustomizeSymlink($workspace, $appCodeModule);
    } catch (Throwable $exception) {
        if ($previousTarget !== null) {
            @symlink($previousTarget, $appCodeModule);
        }
        throw $exception;
    }

    markPreviousCustomizeTargetInactive($paths, $previousTarget, dirname($appCodeModule));
    updateCustomizeMetadata($paths, $arguments['ticket_id'], $arguments['module'], 'active');
    setCurrentCustomizeWorkspace($paths, $arguments['ticket_id'], $arguments['module'], $workspace);
    outputCustomizeJson([
        'result' => 'activated',
        'ticket_id' => $arguments['ticket_id'],
        'module' => $arguments['module'],
        'workspace' => $workspace,
        'app_code_link' => $appCodeModule,
        'active' => true,
    ]);
    return 0;
}

/**
 * @param array{module: string} $arguments
 * @param array{customize: string} $paths
 */
function deactivateCustomizeWorkspace(array $arguments, array $paths): int
{
    $appCodeModule = customizeAppCodeModulePath($arguments['module']);
    if (!is_link($appCodeModule)) {
        if (file_exists($appCodeModule)) {
            throw new RuntimeException('Đích là file hoặc thư mục thật; từ chối xóa: ' . $appCodeModule);
        }
        throw new RuntimeException('Module không có symlink active: ' . $appCodeModule);
    }

    $target = realpath($appCodeModule);
    $customizeRoot = realpath($paths['customize']);
    if ($target === false || $customizeRoot === false || !pathIsInside($target, $customizeRoot)) {
        throw new RuntimeException('Symlink không trỏ vào ticket-data/customize; từ chối gỡ.');
    }
    if (!unlink($appCodeModule)) {
        throw new RuntimeException('Không thể gỡ symlink: ' . $appCodeModule);
    }

    markCustomizeTargetInactive($paths, $target);
    clearCurrentCustomizeWorkspace($paths, $arguments['module'], $target);
    outputCustomizeJson([
        'result' => 'deactivated',
        'module' => $arguments['module'],
        'previous_workspace' => $target,
        'active' => false,
    ]);
    return 0;
}

/**
 * @param array{module: string} $arguments
 * @param array{customize: string} $paths
 */
function focusCustomizeWorkspace(array $arguments, array $paths): int
{
    $appCodeModule = customizeAppCodeModulePath($arguments['module']);
    if (!is_link($appCodeModule)) {
        throw new RuntimeException('Module không có symlink active để focus: ' . $appCodeModule);
    }
    $target = realpath($appCodeModule);
    $ticketId = $target !== false ? customizeTicketIdFromTarget($paths, $target) : null;
    if ($target === false || $ticketId === null) {
        throw new RuntimeException('Symlink không trỏ vào một Customize workspace hợp lệ.');
    }

    setCurrentCustomizeWorkspace($paths, $ticketId, $arguments['module'], $target);
    outputCustomizeJson([
        'result' => 'focused',
        'ticket_id' => $ticketId,
        'module' => $arguments['module'],
        'workspace' => $target,
        'active' => true,
        'current' => true,
    ]);
    return 0;
}

/**
 * @param array{module: string|null} $arguments
 * @param array{customize: string} $paths
 */
function showCustomizeStatus(array $arguments, array $paths): int
{
    $modules = [];
    if ($arguments['module'] !== null) {
        $modules[] = $arguments['module'];
    } else {
        $pattern = customizeSiteContext()['root'] . '/app/code/*/*';
        foreach (glob($pattern) ?: [] as $candidate) {
            if (is_link($candidate)) {
                $modules[] = basename(dirname($candidate)) . '/' . basename($candidate);
            }
        }
        $modules = array_values(array_unique($modules));
        sort($modules, SORT_STRING);
    }

    $active = [];
    foreach ($modules as $module) {
        $link = customizeAppCodeModulePath($module);
        if (!is_link($link)) {
            if ($arguments['module'] !== null) {
                $active[] = [
                    'module' => $module,
                    'active' => false,
                    'app_code_path' => $link,
                ];
            }
            continue;
        }
        $target = realpath($link);
        $active[] = [
            'module' => $module,
            'active' => $target !== false,
            'app_code_path' => $link,
            'workspace' => $target !== false ? $target : readlink($link),
            'ticket_id' => $target !== false ? customizeTicketIdFromTarget($paths, $target) : null,
        ];
    }

    outputCustomizeJson([
        'customize_root' => $paths['customize'],
        'current' => readCurrentCustomizeWorkspace($paths),
        'active_modules' => $active,
        'count' => count(array_filter($active, static fn(array $item): bool => $item['active'])),
    ]);
    return 0;
}

/**
 * @param array{ticket_id: int} $arguments
 * @param array{customize: string} $paths
 */
function archiveCustomizeWorkspace(array $arguments, array $paths): int
{
    $source = $paths['customize'] . '/' . $arguments['ticket_id'];
    $destination = $paths['customize'] . '/done/' . $arguments['ticket_id'];
    if (!is_dir($source) || is_link($source)) {
        throw new RuntimeException('Workspace ticket không tồn tại: ' . $source);
    }
    assertCustomizeTicketInactive($paths, $arguments['ticket_id']);
    if (file_exists($destination) || is_link($destination)) {
        throw new RuntimeException('Workspace archive đã tồn tại: ' . $destination);
    }
    if (!rename($source, $destination)) {
        throw new RuntimeException('Không thể archive workspace: ' . $source);
    }

    outputCustomizeJson([
        'result' => 'archived',
        'ticket_id' => $arguments['ticket_id'],
        'from' => $source,
        'to' => $destination,
    ]);
    return 0;
}

/**
 * @param array{customize: string} $paths
 */
function customizeWorkspaceModulePath(array $paths, int $ticketId, string $module): string
{
    return $paths['customize'] . '/' . $ticketId . '/app/code/' . $module;
}

function customizeAppCodeModulePath(string $module): string
{
    return customizeSiteContext()['root'] . '/app/code/' . $module;
}

function assertCustomizeWorkspaceAvailable(string $workspace): void
{
    if (file_exists($workspace) || is_link($workspace)) {
        throw new RuntimeException('Workspace đã tồn tại; không ghi đè: ' . $workspace);
    }
}

function ensureCustomizeDirectory(string $directory): void
{
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Không thể tạo thư mục: ' . $directory);
    }
}

/**
 * Cấp quyền tối thiểu để PHP-FPM/web server đọc module qua symlink, nhưng không
 * mở quyền đọc cho các phần dữ liệu support khác trong ticket-data.
 *
 * @param array{customize: string} $paths
 */
function ensureCustomizeWebAccess(array $paths, int $ticketId, string $workspace): void
{
    $webUser = getenv('SUPPORT_CUSTOMIZE_WEB_USER');
    $webUser = $webUser === false || trim($webUser) === '' ? 'www-data' : trim($webUser);
    if (!preg_match('/^[A-Za-z_][A-Za-z0-9_.-]*[$]?$/', $webUser)) {
        throw new RuntimeException('SUPPORT_CUSTOMIZE_WEB_USER không phải username hợp lệ.');
    }

    $customizeRoot = realpath($paths['customize']);
    $workspaceRoot = realpath($workspace);
    if ($customizeRoot === false
        || $workspaceRoot === false
        || !pathIsInside($workspaceRoot, $customizeRoot)
    ) {
        throw new RuntimeException('Workspace không nằm trong Customize root; từ chối cấp ACL.');
    }

    $ticketRoot = $customizeRoot . '/' . $ticketId;
    if (!pathIsInside($workspaceRoot, $ticketRoot)) {
        throw new RuntimeException('Workspace không khớp ticket; từ chối cấp ACL.');
    }

    $traversePaths = [dirname($customizeRoot), $customizeRoot];
    $relativeWorkspace = ltrim(substr($workspaceRoot, strlen($customizeRoot)), '/');
    $segments = explode('/', $relativeWorkspace);
    array_pop($segments);
    $currentPath = $customizeRoot;
    foreach ($segments as $segment) {
        $currentPath .= '/' . $segment;
        $traversePaths[] = $currentPath;
    }
    foreach ($traversePaths as $path) {
        if (!is_dir($path)) {
            throw new RuntimeException('Không tìm thấy thư mục để cấp ACL: ' . $path);
        }
    }

    runCustomizeProcess(['setfacl', '-R', '-b', $workspaceRoot]);

    $directories = [$workspaceRoot];
    $workspaceEntries = [$workspaceRoot];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($workspaceRoot, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($iterator as $item) {
        if ($item->isLink()) {
            continue;
        }
        $workspaceEntries[] = $item->getPathname();
        if ($item->isDir() && !$item->isLink()) {
            $directories[] = $item->getPathname();
        }
    }
    foreach ($workspaceEntries as $entry) {
        $permissions = fileperms($entry);
        if ($permissions === false || !chmod($entry, ($permissions & 0777) & ~0022)) {
            throw new RuntimeException('Không thể bỏ quyền ghi group/other: ' . $entry);
        }
    }

    runCustomizeProcess(array_merge(
        ['setfacl', '-m', 'u:' . $webUser . ':--x,g::---,m::--x,o::---'],
        array_values(array_unique($traversePaths))
    ));
    runCustomizeProcess(['setfacl', '-R', '-m', 'u:' . $webUser . ':r-X', $workspaceRoot]);

    foreach (array_chunk($directories, 100) as $directoryChunk) {
        runCustomizeProcess(array_merge(['setfacl', '-k'], $directoryChunk));
        runCustomizeProcess(array_merge(
            ['setfacl', '-m', 'd:u:' . $webUser . ':r-x'],
            $directoryChunk
        ));
    }
}

/**
 * @param list<string> $command
 */
function runCustomizeProcess(array $command): void
{
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = @proc_open($command, $descriptors, $pipes, customizeSiteContext()['root']);
    if (!is_resource($process)) {
        throw new RuntimeException('Không thể chạy command: ' . $command[0]);
    }

    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    if ($exitCode !== 0) {
        $message = trim((string) $stderr);
        if ($message === '') {
            $message = trim((string) $stdout);
        }
        throw new RuntimeException(
            'Command ' . $command[0] . ' thất bại'
            . ($message !== '' ? ': ' . $message : ' với exit code ' . $exitCode)
        );
    }
}

function resolveCustomizeSourcePath(string $source): string
{
    if (!str_starts_with($source, '/')) {
        $source = customizeSiteContext()['root'] . '/' . $source;
    }
    $resolved = realpath($source);
    if ($resolved === false || !is_dir($resolved) || is_link($source)) {
        throw new RuntimeException('Source phải là thư mục thật đang tồn tại: ' . $source);
    }
    return $resolved;
}

function scaffoldCustomizeModule(string $workspace, string $module, ?string $depends): void
{
    [$vendor, $moduleName] = explode('/', $module, 2);
    $componentName = $vendor . '_' . $moduleName;
    if ($depends !== null && !preg_match('/^[A-Z][A-Za-z0-9]*_[A-Z][A-Za-z0-9]*$/', $depends)) {
        throw new InvalidArgumentException('--depends phải có format Vendor_Module.');
    }

    ensureCustomizeDirectory($workspace . '/etc');
    $registration = <<<PHP
<?php

use Magento\\Framework\\Component\\ComponentRegistrar;

ComponentRegistrar::register(
    ComponentRegistrar::MODULE,
    '{$componentName}',
    __DIR__
);
PHP;
    $sequence = $depends === null
        ? ''
        : "\n        <sequence>\n            <module name=\"{$depends}\"/>\n        </sequence>";
    $moduleXml = <<<XML
<?xml version="1.0"?>
<config xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
        xsi:noNamespaceSchemaLocation="urn:magento:framework:Module/etc/module.xsd">
    <module name="{$componentName}">{$sequence}
    </module>
</config>
XML;
    writeCustomizeFile($workspace . '/registration.php', $registration . PHP_EOL);
    writeCustomizeFile($workspace . '/etc/module.xml', $moduleXml . PHP_EOL);
}

function writeCustomizeFile(string $file, string $content): void
{
    if (file_put_contents($file, $content, LOCK_EX) === false) {
        throw new RuntimeException('Không thể ghi file: ' . $file);
    }
}

function copyCustomizeDirectory(string $source, string $destination): void
{
    ensureCustomizeDirectory($destination);
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    try {
        foreach ($iterator as $item) {
            $relative = substr($item->getPathname(), strlen($source) + 1);
            $target = $destination . '/' . $relative;
            if ($item->isLink()) {
                throw new RuntimeException('Không copy symlink trong source module: ' . $item->getPathname());
            }
            if ($item->isDir()) {
                ensureCustomizeDirectory($target);
            } elseif (!copy($item->getPathname(), $target)) {
                throw new RuntimeException('Không thể copy file: ' . $item->getPathname());
            }
        }
    } catch (Throwable $exception) {
        removeCustomizeDirectory($destination);
        throw $exception;
    }
}

function removeCustomizeDirectory(string $directory): void
{
    if (!is_dir($directory) || is_link($directory)) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $item) {
        $item->isDir() && !$item->isLink()
            ? rmdir($item->getPathname())
            : unlink($item->getPathname());
    }
    rmdir($directory);
}

function validateCustomizeModuleIdentity(string $directory, string $module): void
{
    [$vendor, $moduleName] = explode('/', $module, 2);
    $componentName = $vendor . '_' . $moduleName;
    $registrationFile = $directory . '/registration.php';
    $moduleXmlFile = $directory . '/etc/module.xml';
    if (!is_file($registrationFile) || !is_file($moduleXmlFile)) {
        throw new RuntimeException('Module thiếu registration.php hoặc etc/module.xml: ' . $directory);
    }
    if (!str_contains((string) file_get_contents($registrationFile), $componentName)
        || !str_contains((string) file_get_contents($moduleXmlFile), $componentName)
    ) {
        throw new RuntimeException('Tên component trong module không khớp ' . $componentName . '.');
    }
}

function createCustomizeSymlink(string $workspace, string $link): void
{
    ensureCustomizeDirectory(dirname($link));
    $relativeTarget = customizeRelativePath(dirname($link), $workspace);
    if (!symlink($relativeTarget, $link)) {
        throw new RuntimeException('Không thể tạo symlink: ' . $link);
    }
}

function customizeRelativePath(string $fromDirectory, string $toPath): string
{
    $from = explode('/', trim((string) realpath($fromDirectory), '/'));
    $toRealPath = realpath($toPath);
    if ($toRealPath === false) {
        throw new RuntimeException('Không resolve được workspace: ' . $toPath);
    }
    $to = explode('/', trim($toRealPath, '/'));
    while ($from !== [] && $to !== [] && $from[0] === $to[0]) {
        array_shift($from);
        array_shift($to);
    }
    return implode('/', array_merge(array_fill(0, count($from), '..'), $to));
}

/**
 * @param array{customize: string} $paths
 */
function updateCustomizeMetadata(array $paths, int $ticketId, string $module, string $status): void
{
    $ticketRoot = $paths['customize'] . '/' . $ticketId;
    ensureCustomizeDirectory($ticketRoot);
    ensureCustomizeDirectory($ticketRoot . '/artifacts');
    $metadataFile = $ticketRoot . '/metadata.json';
    $metadata = [];
    if (is_file($metadataFile)) {
        $decoded = json_decode((string) file_get_contents($metadataFile), true);
        $metadata = is_array($decoded) ? $decoded : [];
    }
    $now = date('Y-m-d H:i');
    $metadata['ticket_id'] = $ticketId;
    $metadata['created_at'] = $metadata['created_at'] ?? $now;
    $metadata['updated_at'] = $now;
    $metadata['modules'] = isset($metadata['modules']) && is_array($metadata['modules'])
        ? $metadata['modules']
        : [];
    $metadata['modules'][$module] = [
        'module' => str_replace('/', '_', $module),
        'workspace' => customizeWorkspaceModulePath($paths, $ticketId, $module),
        'status' => $status,
        'updated_at' => $now,
    ];
    $json = json_encode($metadata, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json === false) {
        throw new RuntimeException('Không thể mã hóa metadata.');
    }
    $temporary = $metadataFile . '.tmp.' . getmypid();
    if (file_put_contents($temporary, $json . PHP_EOL, LOCK_EX) === false
        || !rename($temporary, $metadataFile)
    ) {
        @unlink($temporary);
        throw new RuntimeException('Không thể ghi metadata: ' . $metadataFile);
    }
}

/**
 * @param array{customize: string} $paths
 */
function setCurrentCustomizeWorkspace(
    array $paths,
    int $ticketId,
    string $module,
    string $workspace
): void {
    $payload = [
        'ticket_id' => $ticketId,
        'module' => $module,
        'workspace' => $workspace,
        'updated_at' => (new DateTimeImmutable(
            'now',
            new DateTimeZone(getenv('SUPPORT_TIMEZONE') ?: 'Asia/Ho_Chi_Minh')
        ))->format('Y-m-d H:i'),
    ];
    $file = supportSiteStateFile($paths, customizeSiteContext()['alias']);
    ensureCustomizeDirectory(dirname($file));
    writeCustomizeJsonFile($file, $payload);
}

/**
 * @param array{customize: string} $paths
 * @return array<string, mixed>|null
 */
function readCurrentCustomizeWorkspace(array $paths): ?array
{
    $file = supportSiteStateFile($paths, customizeSiteContext()['alias']);
    $defaultSite = supportLocalConfig()['default_site'] ?? null;
    if (!is_file($file) && customizeSiteContext()['alias'] === $defaultSite) {
        // Phase 1 compatibility for the single-site state used before extraction.
        $file = supportDefaultSiteStateFile($paths);
    }
    if (!is_file($file)) {
        return null;
    }
    $decoded = json_decode((string) file_get_contents($file), true);
    if (!is_array($decoded)
        || !isset($decoded['ticket_id'], $decoded['module'], $decoded['workspace'])
        || !is_int($decoded['ticket_id'])
        || !is_string($decoded['module'])
        || !is_string($decoded['workspace'])
    ) {
        return null;
    }

    $link = customizeAppCodeModulePath($decoded['module']);
    $activeTarget = is_link($link) ? realpath($link) : false;
    $workspace = realpath($decoded['workspace']);
    $decoded['active'] = $activeTarget !== false
        && $workspace !== false
        && $activeTarget === $workspace;
    return $decoded;
}

/**
 * @param array{customize: string} $paths
 */
function clearCurrentCustomizeWorkspace(array $paths, string $module, string $workspace): void
{
    $current = readCurrentCustomizeWorkspace($paths);
    if ($current === null
        || ($current['module'] ?? null) !== $module
        || realpath((string) ($current['workspace'] ?? '')) !== realpath($workspace)
    ) {
        return;
    }
    $file = supportSiteStateFile($paths, customizeSiteContext()['alias']);
    if (is_file($file) && !unlink($file)) {
        throw new RuntimeException('Không thể xóa current Customize state: ' . $file);
    }
}

function writeCustomizeJsonFile(string $file, array $payload): void
{
    $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json === false) {
        throw new RuntimeException('Không thể mã hóa Customize JSON.');
    }
    $temporary = $file . '.tmp.' . getmypid();
    if (file_put_contents($temporary, $json . PHP_EOL, LOCK_EX) === false
        || !rename($temporary, $file)
    ) {
        @unlink($temporary);
        throw new RuntimeException('Không thể ghi file: ' . $file);
    }
}

/**
 * @param array{customize: string} $paths
 */
function markPreviousCustomizeTargetInactive(array $paths, ?string $target, string $linkDirectory): void
{
    if ($target === null) {
        return;
    }
    $absoluteTarget = str_starts_with($target, '/')
        ? $target
        : $linkDirectory . '/' . $target;
    $resolved = realpath($absoluteTarget);
    if ($resolved !== false) {
        markCustomizeTargetInactive($paths, $resolved);
    }
}

/**
 * @param array{customize: string} $paths
 */
function markCustomizeTargetInactive(array $paths, string $target): void
{
    $ticketId = customizeTicketIdFromTarget($paths, $target);
    if ($ticketId === null) {
        return;
    }
    $relative = substr($target, strlen(realpath($paths['customize']) ?: $paths['customize']) + 1);
    $parts = explode('/', $relative);
    $appCodeIndex = array_search('code', $parts, true);
    if ($appCodeIndex === false || !isset($parts[$appCodeIndex + 1], $parts[$appCodeIndex + 2])) {
        return;
    }
    updateCustomizeMetadata(
        $paths,
        $ticketId,
        $parts[$appCodeIndex + 1] . '/' . $parts[$appCodeIndex + 2],
        'inactive'
    );
}

/**
 * @param array{customize: string} $paths
 */
function customizeTicketIdFromTarget(array $paths, string $target): ?int
{
    $root = realpath($paths['customize']);
    if ($root === false || !pathIsInside($target, $root)) {
        return null;
    }
    $relative = substr($target, strlen($root) + 1);
    $ticketId = explode('/', $relative, 2)[0] ?? '';
    return preg_match('/^[1-9][0-9]*$/', $ticketId) ? (int) $ticketId : null;
}

function pathIsInside(string $path, string $root): bool
{
    return $path === $root || str_starts_with($path, rtrim($root, '/') . '/');
}

/**
 * @param array{customize: string} $paths
 */
function assertCustomizeTicketInactive(array $paths, int $ticketId): void
{
    $ticketRoot = realpath($paths['customize'] . '/' . $ticketId);
    if ($ticketRoot === false) {
        return;
    }
    $sites = supportConfiguredSites();
    $current = $GLOBALS['support_customize_site_context'] ?? null;
    if (is_array($current) && isset($current['alias'], $current['root'])) {
        $sites[$current['alias']] = $current['root'];
    }
    foreach ($sites as $siteAlias => $magentoRoot) {
        foreach (glob($magentoRoot . '/app/code/*/*') ?: [] as $candidate) {
            if (!is_link($candidate)) {
                continue;
            }
            $target = realpath($candidate);
            if ($target !== false && pathIsInside($target, $ticketRoot)) {
                throw new RuntimeException(
                    'Ticket đang active trên site ' . $siteAlias . ' qua symlink ' . $candidate
                    . '; hãy deactivate trước khi archive.'
                );
            }
        }
    }
}

/** @param array{alias: string, root: string} $site */
function setCustomizeSiteContext(array $site): void
{
    $GLOBALS['support_customize_site_context'] = $site;
}

/** @return array{alias: string, root: string} */
function customizeSiteContext(): array
{
    $site = $GLOBALS['support_customize_site_context'] ?? null;
    if (!is_array($site) || !isset($site['alias'], $site['root'])) {
        throw new RuntimeException('Customize command chưa resolve Magento site.');
    }
    return $site;
}

function assertCustomizeWorkspaceNotActiveElsewhere(string $workspace, string $module): void
{
    $workspace = realpath($workspace) ?: $workspace;
    $current = customizeSiteContext();
    foreach (supportConfiguredSites() as $siteAlias => $magentoRoot) {
        if ($magentoRoot === $current['root']) {
            continue;
        }
        $candidate = $magentoRoot . '/app/code/' . $module;
        $target = is_link($candidate) ? realpath($candidate) : false;
        if ($target !== false && $target === $workspace) {
            throw new RuntimeException(
                'Workspace đang active trên site ' . $siteAlias . ': ' . $candidate
            );
        }
    }
}

function outputCustomizeJson(array $payload): void
{
    $site = $GLOBALS['support_customize_site_context'] ?? null;
    if (is_array($site) && isset($site['alias'], $site['root'])) {
        $payload = ['site' => $site['alias'], 'magento_root' => $site['root']] + $payload;
    }
    $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json === false) {
        throw new RuntimeException('Không thể tạo JSON output.');
    }
    echo $json . PHP_EOL;
}

function printCustomizeHelp(): void
{
    echo <<<'HELP'
Quản lý module Customize tách riêng theo từng ticket.

Usage:
  php bin/customize.php create <ticket_id> <Vendor/Module> --site=ALIAS [--from=PATH] [--depends=Vendor_Module]
  php bin/customize.php adopt <ticket_id> <Vendor/Module> --site=ALIAS
  php bin/customize.php activate <ticket_id> <Vendor/Module> --site=ALIAS
  php bin/customize.php deactivate <Vendor/Module> --site=ALIAS
  php bin/customize.php focus <Vendor/Module> --site=ALIAS
  php bin/customize.php status [Vendor/Module] --site=ALIAS
  php bin/customize.php archive <ticket_id> --site=ALIAS

Options:
  --from=PATH       Copy một module hiện có vào workspace mới.
  --depends=MODULE  Thêm dependency khi scaffold module mới, format Vendor_Module.
  --data-dir=PATH   Override thư mục ticket data.
  --site=ALIAS      Chọn Magento site trong config/local.php.
  --magento-root=PATH  Dùng Magento root trực tiếp thay cho site registry.

Environment:
  SUPPORT_SITE                Magento site alias mặc định.
  SUPPORT_MAGENTO_ROOT        Magento root override.
  SUPPORT_CUSTOMIZE_WEB_USER  Web/PHP-FPM user được cấp ACL đọc module.
                              Mặc định: www-data.

Nguyên tắc an toàn:
  - Không ghi đè workspace đã tồn tại.
  - Không ghi đè file hoặc thư mục thật trong app/code.
  - Chỉ deactivate symlink trỏ vào ticket-data/customize.
  - Không archive workspace đang active.
  - Chỉ cấp ACL traverse trên đường dẫn cha và read trên Customize module.
  - Bỏ quyền ghi group/other trong source module trước khi cấp ACL.

Module được adopt, activate hoặc focus gần nhất được ghi là current để shortcut
swap biết module nào cần chuyển khi có nhiều component active.

HELP;
}
