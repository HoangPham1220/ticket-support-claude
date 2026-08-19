---
description: Đồng bộ một ticket Freshdesk và tạo/cập nhật RP
argument-hint: "<ticket_id> [--force]"
allowed-tools: Bash(php /var/www/html/ticket-support-claude/bin/read-ticket.php:*), Read, Write, Edit, Glob, Grep
---

Xử lý ticket `$ARGUMENTS` theo skill `ticket-rp`.

Chạy đúng flow: đồng bộ → kiểm tra `report_needs_update` → nếu cần thì đọc toàn
bộ transcript + state + RP hiện có → kiểm kê dữ liệu kèm theo → viết RP →
`--mark-reported`.

Nếu `report_needs_update = false`, dừng lại và báo ticket chưa có cập nhật mới.
Không sửa RP, không mark.
