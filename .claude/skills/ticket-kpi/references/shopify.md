# KPI Shopify

Script: `php /var/www/html/ticket-support-claude/bin/kpi-shopify.php <month> <steve|tony>`

Group `Shopify TS`, status Closed, `closed_at` trong tháng, custom field Rocket
Agent khớp agent.

## Điểm cơ bản theo Type

| Type | Point |
|---|---:|
| `Question` | 8 |
| `Issue` | 15 |
| `Problem` | 25 |

Type không có rule → ghi `Chưa phân loại`, không tự đoán điểm.

## Bonus after hours

Tag `after_hours` hoặc `after-hours` cộng thêm **100% điểm cơ bản**.

## Bảng Shopify Detail

Bắt buộc có ở cuối RP, đúng thứ tự cột:

```markdown
| Agent | Question | Question Night | Issue | Issue Night | Problem | Problem Night | Shopify Total |
|---|---:|---:|---:|---:|---:|---:|---:|
```

- Cột Type: **số lượng ticket**.
- Cột `* Night`: số ticket có tag `after_hours` / `after-hours`.
- `Shopify Total`: **tổng point**, không phải tổng ticket.

## Thứ tự sắp xếp bảng chi tiết

`Problem` → `Issue` → `Question` → các Type khác.
