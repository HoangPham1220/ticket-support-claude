---
description: Tạo và activate workspace module Customize cho một ticket
argument-hint: "<ticket_id> <ModuleName> [--site=alias]"
allowed-tools: Bash(php /var/www/html/ticket-support-claude/bin/customize.php:*), Bash(php /var/www/html/*/bin/magento:*), Read, Glob
---

Chạy shortcut `create-custom` theo skill `magento-customize`. Tham số:
`$ARGUMENTS`

Vendor mặc định `Mageplaza`, `<ModuleName>` phải khớp `^[A-Z][A-Za-z0-9]*Custom$`.
Không tự thêm dependency. Workspace đã tồn tại thì dùng lại nguyên trạng.

`app/code/<Vendor>/<ModuleName>` là thư mục thật thay vì symlink → dừng và báo
rõ, không tự adopt.

Kết thúc bằng xác minh `customize.php status` + `magento module:status` và báo
đủ 4 mục: workspace mới/dùng lại, symlink trỏ đâu, trạng thái module, workspace
ticket cũ có giữ nguyên không.
