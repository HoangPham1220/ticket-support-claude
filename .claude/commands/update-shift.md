---
description: Kéo lại lịch trực 3 tháng (trước, hiện tại, sau) từ Google Sheet vào file shift.json
argument-hint: "[--anchor=YYYY-MM]"
allowed-tools: Bash(php /var/www/html/ticket-support-claude/bin/shift.php:*), Read
---

Cập nhật data phân ca theo skill `ticket-kpi`, mục *Lịch trực và điểm ca*.
Tham số: `$ARGUMENTS`

Chạy:

```bash
php /var/www/html/ticket-support-claude/bin/shift.php update $ARGUMENTS
```

Script tự lấy tab `Bảng phân ca` từ Google Sheet đã khai trong
`config/local.php` và ghi đè
`/var/www/html/ce249b/ticket-data/shift/shift.json` với đúng ba tháng: tháng
trước, tháng hiện tại, tháng sau. Không có `--anchor` thì mốc là tháng hiện tại.

Báo lại cho user: `fetched_at`, danh sách `months` và `days_per_month`. Tháng
nào có `0` ngày thì nói rõ là sheet chưa phân ca cho tháng đó, **không** suy
diễn thay.
