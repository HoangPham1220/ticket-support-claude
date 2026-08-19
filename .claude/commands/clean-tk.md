---
description: Archive dữ liệu ticket đã Closed sang thư mục done
argument-hint: "[--dry-run]"
allowed-tools: Bash(php /var/www/html/ticket-support-claude/bin/clean-ticket.php:*), Read
---

Chạy cleanup theo skill `ticket-cleanup`. Tham số: `$ARGUMENTS`

Không có tham số thì chạy `--dry-run` trước và hỏi user xác nhận trước khi
chuyển thật.
