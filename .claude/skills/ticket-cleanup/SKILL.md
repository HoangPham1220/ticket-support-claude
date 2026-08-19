---
name: ticket-cleanup
description: Archive dữ liệu của ticket đã Closed (PDF, RP, cache, Customize workspace) sang thư mục done. Dùng khi user gõ clean-tk, hoặc yêu cầu "dọn ticket đã đóng", "archive ticket closed".
---

# Ticket cleanup

```bash
php /var/www/html/ticket-support-claude/bin/clean-ticket.php --dry-run   # xem trước
php /var/www/html/ticket-support-claude/bin/clean-ticket.php             # chuyển thật
```

Mặc định chạy `--dry-run` trước khi user chưa nói rõ. `--dry-run` vẫn gọi API và
kiểm tra xung đột, chỉ không chuyển file.

## Script làm gì

Quét dữ liệu **cấp đầu** theo thứ tự PDF → RP → ticket cache → Customize
workspace:

| Loại | Nguồn | Đích khi Closed |
|---|---|---|
| PDF | `pdf/<ticket_id>_print.pdf` | `pdf/done/` |
| RP | `rp/<ticket_id>_rp.md` | `rp/done/` |
| Cache | `tickets/<ticket_id>/` | `tickets/done/` |
| Customize | `customize/<ticket_id>/` | `customize/done/` |

Không quét các thư mục `done`. RP hoặc cache **không có PDF tương ứng vẫn được
kiểm tra**. Ticket ID được gom xuyên suốt ba bước để mỗi ticket chỉ gọi Freshdesk
đúng một lần trong toàn bộ lần chạy.

## Điều kiện archive

- Chỉ khi Freshdesk trả `status = 5` (`Closed`).
- **Không** suy luận trạng thái từ RP hoặc cache.
- API lỗi, hoặc response sai ticket ID/status → không chuyển dữ liệu ticket đó.
- Customize workspace đang active qua symlink trong `app/code` → **không**
  archive ticket đó. Yêu cầu user deactivate hoặc chuyển active sang ticket khác
  trước.
- Đường dẫn đích đã tồn tại → không ghi đè, không gộp. Script kiểm tra toàn bộ
  đích trước và rollback các bước đã chuyển nếu một bước sau đó lỗi.

## Báo cáo

Đọc JSON stdout, báo ngắn gọn: tổng ticket đã quét, đã archive, giữ nguyên, lỗi.
Ticket bị giữ lại vì đang active hoặc vì lỗi API phải liệt kê rõ kèm lý do.
