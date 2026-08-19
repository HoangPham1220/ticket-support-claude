---
description: Chuyển module Customize đang active sang workspace của ticket khác
argument-hint: "<ticket_id> [--site=alias]"
allowed-tools: Bash(php /var/www/html/ticket-support-claude/bin/customize.php:*), Bash(php /var/www/html/*/bin/magento:*), Read, Glob
---

Chạy shortcut `swap` theo skill `magento-customize`. Ticket đích: `$ARGUMENTS`

Đọc `current` từ `customize.php status` để xác định module cần chuyển. Nhiều
module managed active mà chưa có `current` → dừng, liệt kê, yêu cầu user chọn
bằng `focus`. Không tự suy đoán.

Giữ nguyên `Vendor/ModuleName`. Activate thẳng target, không deactivate source
trước. Workspace source luôn được giữ nguyên.
