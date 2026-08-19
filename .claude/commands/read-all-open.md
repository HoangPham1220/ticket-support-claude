---
description: Quét toàn bộ ticket Open của agent, cập nhật RP cần thiết, trả bảng tổng hợp
argument-hint: "[--agent-id=ID]"
allowed-tools: Bash(php /var/www/html/ticket-support-claude/bin/read-all-open.php:*), Bash(php /var/www/html/ticket-support-claude/bin/read-ticket.php:*), Read, Write, Edit, Glob, Grep
---

Chạy sweep toàn bộ ticket Open theo skill `ticket-sweep`. Tham số thêm:
`$ARGUMENTS`

Chỉ xử lý ticket có trong mảng `results`. Ticket `report_needs_update = false`
thì dùng RP hiện có để tóm tắt, không sửa và không mark.

Kết thúc bằng bảng tổng hợp đầy đủ cột và một note gộp về dữ liệu chưa
đọc/không thể đọc.
