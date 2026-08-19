---
description: Tạo RP từ file PDF ticket
argument-hint: "<pdf_path>"
allowed-tools: Read, Write, Edit, Glob, Grep, Bash(php /var/www/html/ticket-support-claude/bin/read-ticket.php:*)
---

Tạo RP từ PDF: `$1`

Theo skill `ticket-rp`, biến thể `create-rp`:

- Đọc **toàn bộ** PDF.
- Lấy ticket ID từ tên file nếu có (`178622_print.pdf` → `178622`).
- Ghi vào `/var/www/html/ce249b/ticket-data/rp/<ticket_id>_rp.md` theo đúng format bắt buộc.
- RP đã tồn tại → đọc trước, cập nhật thay vì ghi đè mù; format cũ sai chuẩn thì
  sửa lại format.
- Mỗi vấn đề còn lại là một flow riêng.
- Ghi thời gian cập nhật theo timezone môi trường, format `YYYY-MM-DD HH:mm`.
