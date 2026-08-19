---
description: Cập nhật RP hiện có từ file PDF ticket mới
argument-hint: "<pdf_path>"
allowed-tools: Read, Write, Edit, Glob, Grep, Bash(php /var/www/html/ticket-support-claude/bin/read-ticket.php:*)
---

Cập nhật RP từ PDF: `$1`

Theo skill `ticket-rp`, biến thể `update-rp`:

- Đọc PDF và RP hiện tại tại `/var/www/html/ce249b/ticket-data/rp/<ticket_id>_rp.md`.
- RP chưa tồn tại → xử lý như `create-rp`.
- Tự xác định phản hồi/log mới thuộc issue nào, append vào đúng flow kèm thời
  gian update.
- Không xoá lịch sử cũ.
- Phản hồi mới sinh vấn đề mới **do khách nêu** → tạo issue ID kế tiếp.
- Cập nhật lại phần tóm tắt và phần handoff.
