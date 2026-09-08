# Điểm ca trực

Nguồn: tab `Bảng phân ca` của Google Sheet lịch trực, khai trong
`config/local.php` khoá `shift`. Data được **snapshot** xuống
`/var/www/html/ce249b/ticket-data/shift/shift.json`, không gọi mạng khi tính
KPI.

## Cột được đọc

| Cột | Chỉ số | Ý nghĩa |
|---|---:|---|
| Date | 0 | `M/D/YYYY` |
| Day | 1 | `Mon`…`Sun` |
| TS - Ca sáng thứ 7/lễ (8h - 16h) | 6 | Giá theo bậc của ngày (cuối tuần hoặc lễ) |
| TS - Ca tối (t2 - t6) / Ca chiều thứ 7/lễ | 7 | Giá tuỳ ngày |
| Weekend | 8 | `TRUE`/`FALSE` |
| Holiday | 9 | `TRUE`/`FALSE` |

Cột 2–5 (ca CS) hiện trống toàn bộ nên không tính. `shift.php` kiểm tra header
cột 6 và 7 trước khi parse; layout đổi thì script dừng với lỗi rõ ràng thay vì
tính sai.

## Công thức

| Loại ca | Point |
|---|---:|
| Ca tối T2–T6 (19h–24h) | 150 |
| Ca cuối tuần (T7/CN) | 300 |
| Ca ngày lễ | 600 |

`kpiShiftDayTier()` xếp bậc giá của một ngày, **theo đúng thứ tự này**:

1. `Holiday = TRUE` → bậc `holiday`. Xét trước nên ngày lễ rơi vào T7/CN vẫn ăn
   giá lễ, không bị hạ xuống giá cuối tuần.
2. `Day` là `Sat`/`Sun`, **hoặc** `Weekend = TRUE` → bậc `weekend`.
3. Còn lại là ngày thường, bậc `evening`.

- Cột 6 có tên → +1 ca theo bậc của ngày. Ca sáng chỉ được xếp vào ngày lễ /
  cuối tuần; ngày thường lỡ có tên thì vẫn giữ giá cuối tuần.
- Cột 7 có tên → +1 ca theo bậc của ngày; ngày thường thì đó là ca tối.
- Một người trực cả cột 6 lẫn cột 7 trong cùng ngày thì tính **2 ca**.

Đơn giá đổi được qua `config/local.php` khoá `shift.points`, gồm ba khoá
`evening`, `weekend`, `holiday`.

## Map agent

`config/local.php` khoá `shift.agents`: `steve` = `Hoàng PH`,
`tony` = `Hữu HH`. Đây là tên trong sheet phân ca, **khác** với custom field
Rocket Agent của Freshdesk (`Steve (Hoàng)`, `Tony (Hữu)`). Không dùng lẫn.

## Ba tháng được lưu

`shift.php update` luôn ghi đè đúng ba tháng: tháng trước, tháng hiện tại,
tháng sau — tính theo `--anchor=YYYY-MM` nếu có, mặc định là tháng hiện tại.
Tháng nào sheet chưa phân ca thì `days_per_month` là `0`; đó là dữ kiện, không
phải lỗi.

`kpiShiftPoints()` trả `status`:

| status | Nghĩa |
|---|---|
| `ok` | Có data tháng đó |
| `missing_month` | File có nhưng tháng đó rỗng |
| `missing_data` | Chưa từng chạy `update` |

Cả hai trạng thái thiếu đều cho `points = 0`. Không tự bịa điểm ca.
