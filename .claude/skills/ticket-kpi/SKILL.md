---
name: ticket-kpi
description: Tính KPI ticket Freshdesk theo tháng cho Rocket Agent steve hoặc tony, xuất CSV và RP. Dùng khi user gõ kpi-<month>-<agent>, kpi-magento-<month>-<agent>, kpi-shopify-<month>-<agent>, hoặc yêu cầu "tính KPI tháng X".
---

# KPI ticket

Script tính, Claude kiểm tra và trình bày. **Không tính thủ công** nếu script
chạy thành công.

## Nhận lệnh

| Regex | Script |
|---|---|
| `^kpi-magento-(0?[1-9]\|1[0-2])-(steve\|tony)$` | `php /var/www/html/ticket-support-claude/bin/kpi-magento.php <month> <agent>` |
| `^kpi-shopify-(0?[1-9]\|1[0-2])-(steve\|tony)$` | `php /var/www/html/ticket-support-claude/bin/kpi-shopify.php <month> <agent>` |
| `^kpi-(0?[1-9]\|1[0-2])-(steve\|tony)$` | `php /var/www/html/ticket-support-claude/bin/kpi-total.php <month> <agent>` |

`<month>` là tháng trong **năm hiện tại**. Chuẩn hoá `08` → `8` khi truyền tham
số; thư mục và tên file dùng `MM` hai chữ số.

Slug → Rocket Agent: `steve` = `Steve (Hoàng)`, `tony` = `Tony (Hữu)`.

## Luật lọc ticket (cả hai nền tảng)

- Group đúng nền tảng, status `Closed`, `closed_at` nằm trong tháng được chọn.
- Custom field **Rocket Agent** phải khớp agent.
- **Không** dùng `responder_id`, Freshdesk Agent hay người gửi reply để thay cho
  trường `Rocket Agent`.

Chi tiết tính điểm: `/var/www/html/ticket-support-claude/.claude/skills/ticket-kpi/references/magento.md`, `/var/www/html/ticket-support-claude/.claude/skills/ticket-kpi/references/shopify.md`.

## Output

| Nền tảng | CSV | RP |
|---|---|---|
| Magento | `/var/www/html/ce249b/ticket-data/kpi/YYYY_MM/magento_YYYY_MM_<agent>.csv` | `..._rp.md` |
| Shopify | `/var/www/html/ce249b/ticket-data/kpi/YYYY_MM/shopify_YYYY_MM_<agent>.csv` | `..._rp.md` |

Bảng chi tiết trong RP, đúng thứ tự cột:

```markdown
| ID | Extension | Type | Point |
|---:|---|---|---:|
```

Sau bảng chi tiết phải có bảng `Type | Số lượng`, rồi tổng số ticket, tổng
point, số ticket 0 point và số ticket chưa phân loại. Ghi rõ Rocket Agent thực
tế trong phạm vi RP.

## Kiểm tra trước khi báo kết quả

1. Đối chiếu số dòng CSV với `tickets` trong JSON output của script.
2. Bảo đảm không có ticket của Rocket Agent khác lọt vào.
3. Ticket `Chưa phân loại` phải tách khỏi tổng điểm đã chốt, không tự đoán điểm.

## Lệnh tổng hợp `kpi-<month>-<agent>`

`kpi-total.php` chạy cả hai script rồi cộng. Với lệnh này **không in bảng chi
tiết**, chỉ trả:

- Tổng point Magento
- Tổng point Shopify
- Tổng point cộng chung
- Số ticket mỗi nền tảng
- Link RP Magento và Shopify đã tạo/cập nhật
