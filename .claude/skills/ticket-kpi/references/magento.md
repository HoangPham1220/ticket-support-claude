# KPI Magento

Script: `php /var/www/html/ticket-support-claude/bin/kpi-magento.php <month> <steve|tony>`

Group `Magento TS` (group_id `6000128465`), status `5` (Closed), `closed_at`
trong tháng, custom field Rocket Agent khớp agent.

## Điểm cơ bản theo Type

| Type | Point |
|---|---:|
| `Question` | 10 |
| `Issue` | 20 |
| `Problem` | tra classification |
| `Installation` | tra classification |

Classification lấy từ
`/var/www/html/ce249b/ticket-data/kpi/TS Formula KPI - Extension Classification.csv`.

## Bonus

Rule tại `/var/www/html/ce249b/ticket-data/kpi/magento_point_rules.md`:

- Chỉ lấy bonus có rate **cao nhất**, không cộng dồn nhiều bonus.
- `Refund`, `reopen` và `ticket_reopen` nhận **0 điểm**.

## Extension chưa có trong classification

Không tự đoán. Ghi trạng thái `Chưa phân loại` và **tách khỏi tổng điểm đã
chốt**. Báo user danh sách extension cần bổ sung vào file classification.

## Thứ tự sắp xếp bảng chi tiết

`Problem` / `Installation` trước → `Issue` → `Question` → các Type khác sau
cùng.
