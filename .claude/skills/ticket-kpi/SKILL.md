---
name: ticket-kpi
description: Tính KPI ticket Freshdesk theo tháng cho Rocket Agent steve hoặc tony, cộng điểm ca trực từ sheet phân ca, xuất CSV và RP. Dùng khi user gõ kpi-<month>-<agent>, kpi-magento-<month>-<agent>, kpi-shopify-<month>-<agent>, update-shift, hoặc yêu cầu "tính KPI tháng X", "cập nhật lịch trực".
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
| `^update-shift$` | `php /var/www/html/ticket-support-claude/bin/shift.php update` |

`<month>` là tháng trong **năm hiện tại**. Chuẩn hoá `08` → `8` khi truyền tham
số; thư mục và tên file dùng `MM` hai chữ số.

Slug → Rocket Agent: `steve` = `Steve (Hoàng)`, `tony` = `Tony (Hữu)`.

## Luật lọc ticket (cả hai nền tảng)

- Group đúng nền tảng, status `Closed`, `closed_at` nằm trong tháng được chọn.
- Custom field **Rocket Agent** phải khớp agent.
- **Không** dùng `responder_id`, Freshdesk Agent hay người gửi reply để thay cho
  trường `Rocket Agent`.

Chi tiết tính điểm: `/var/www/html/ticket-support-claude/.claude/skills/ticket-kpi/references/magento.md`, `/var/www/html/ticket-support-claude/.claude/skills/ticket-kpi/references/shopify.md`, `/var/www/html/ticket-support-claude/.claude/skills/ticket-kpi/references/shift.md`.

## Lịch trực và điểm ca

Ngoài ticket, KPI còn cộng điểm ca trực: **ca tối T2–T6 = 150**, **ca cuối
tuần T7/CN = 300**, **ca ngày lễ = 600**. Ngày lễ được xét trước nên lễ rơi vào
T7/CN vẫn ăn giá lễ. Chi tiết công thức: `references/shift.md`.

Data ca lấy từ tab `Bảng phân ca` của Google Sheet, snapshot xuống
`/var/www/html/ce249b/ticket-data/shift/shift.json` gồm đúng ba tháng: tháng
trước, tháng hiện tại, tháng sau.

| Lệnh | Việc |
|---|---|
| `php .../bin/shift.php update [--anchor=YYYY-MM]` | Kéo lại sheet, ghi đè file |
| `php .../bin/shift.php status` | Xem đã lưu tháng nào, có cần update không |
| `php .../bin/shift.php kpi <month> [agent]` | Điểm ca của một tháng, đọc file, không gọi mạng |

**Luật cập nhật — data không tự làm mới:**

1. Chỉ chạy `update` khi user gõ `update-shift` / `/update-shift`, hoặc khi user
   đồng ý sau khi được hỏi.
2. Trước khi tính KPI tổng, chạy `shift.php status`. `needs_update = true` thì
   **hỏi user** có muốn chạy `update-shift` không, rồi mới làm tiếp. Không tự ý
   gọi mạng.
3. User từ chối update thì vẫn tính KPI ticket bình thường, ghi rõ điểm ca là
   `0` vì thiếu data — không đoán số ca.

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

`kpi-total.php` chạy cả hai script, cộng điểm ticket rồi cộng tiếp điểm ca đọc
từ `shift.json`. Với lệnh này **không in bảng chi tiết**, chỉ trả:

- Tổng point Magento
- Tổng point Shopify
- `ticket_points` = Magento + Shopify
- `shift_points` kèm số ca tối và số ca cuối tuần
- `total_points` = `ticket_points` + `shift_points`
- Số ticket mỗi nền tảng
- Link RP Magento và Shopify đã tạo/cập nhật

`shift.status` khác `ok` thì nói rõ điểm ca đang là `0` do thiếu data tháng đó,
và hỏi user có chạy `update-shift` không.
