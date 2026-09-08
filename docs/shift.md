# `bin/shift.php`

Snapshot lịch trực từ Google Sheet xuống data root, và tính điểm ca từ snapshot
đó. Không có Freshdesk API key nào tham gia ở đây.

## Subcommand

```bash
php /var/www/html/ticket-support-claude/bin/shift.php update [--anchor=YYYY-MM]
php /var/www/html/ticket-support-claude/bin/shift.php status [--anchor=YYYY-MM]
php /var/www/html/ticket-support-claude/bin/shift.php kpi <month> [steve|tony]
```

| Subcommand | Gọi mạng | Việc |
|---|---|---|
| `update` | Có | Tải tab phân ca, ghi đè `shift.json` với đúng 3 tháng |
| `status` | Không | Báo đã lưu tháng nào, `needs_update` true/false |
| `kpi` | Không | Điểm ca của một agent trong một tháng của năm hiện tại |

`--anchor=YYYY-MM` đổi mốc "tháng hiện tại". Không có thì lấy tháng thật theo
`SUPPORT_TIMEZONE`.

## Nguồn dữ liệu

`config/local.php` khoá `shift`:

| Khoá | Mặc định | Ý nghĩa |
|---|---|---|
| `sheet_id` | ID sheet lịch trực | Phần `/d/<id>/` trong URL Google Sheets |
| `tab` | `Bảng phân ca` | Tên tab, được URL-encode khi gọi |
| `agents` | `steve` → `Hoàng PH`, `tony` → `Hữu HH` | Map slug KPI sang tên trong sheet |
| `points` | `evening` 150, `weekend` 300, `holiday` 600 | Đơn giá mỗi bậc ca |

Endpoint: `https://docs.google.com/spreadsheets/d/<id>/gviz/tq?tqx=out:csv&sheet=<tab>`.
Sheet phải đang chia sẻ link công khai; nếu không, Google trả HTML và script
dừng với thông báo rõ.

## File output

`/var/www/html/ce249b/ticket-data/shift/shift.json`, ghi đè mỗi lần `update`:

```json
{
  "source": { "sheet_id": "...", "tab": "Bảng phân ca", "url": "..." },
  "fetched_at": "2026-08-21 11:30",
  "points": { "evening": 150, "weekend": 300, "holiday": 600 },
  "months": ["2026-07", "2026-08", "2026-09"],
  "current_month": "2026-08",
  "days": {
    "2026-08": [
      { "date": "2026-08-01", "weekday": "Sat", "morning": "Hoàng PH",
        "evening": "Hữu HH", "weekend": false, "holiday": false }
    ]
  }
}
```

Tháng nào sheet chưa phân ca thì mảng rỗng, không phải lỗi.

## Điểm ca

Ca tối T2–T6 = 150, ca cuối tuần T7/CN = 300, ca ngày lễ = 600. Bậc lễ được
xét trước bậc cuối tuần. Luật đầy đủ và các cột được đọc:
`.claude/skills/ticket-kpi/references/shift.md`.

## Liên hệ với `kpi-total.php`

`kpi-total.php` `require_once` file này và gọi `kpiShiftPoints()` trên snapshot
đã lưu — nó **không** gọi mạng, không tự chạy `update`. Output thêm
`ticket_points`, `shift_points`, `shift{}` và `total_points` là tổng của cả hai.

Snapshot thiếu tháng đang tính thì `shift.status` là `missing_month` /
`missing_data` và điểm ca là `0`. Claude phải hỏi user có chạy `/update-shift`
không, không tự cập nhật.
