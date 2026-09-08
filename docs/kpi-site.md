# kpi-site.php — dựng trang KPI tĩnh

Gom RP KPI đã có trong data root thành **một file HTML tự chứa**: chọn tháng,
chọn agent, xem bảng ticket Magento/Shopify và điểm ca trực. Không cần server,
mở bằng browser hoặc publish thành Artifact.

```bash
php /var/www/html/ticket-support-claude/bin/kpi-site.php \
    [--months=7,8,9] [--agents=steve,tony] [--out=/path/file.html] [--refresh]
```

Output JSON ra stdout, lỗi ra stderr với exit code khác 0.

## Option

| Option | Mặc định | Ý nghĩa |
|---|---|---|
| `--months` | tháng hiện tại và hai tháng trước | Danh sách tháng `1..12`, ngăn bằng dấu phẩy. Luôn là năm hiện tại. |
| `--agents` | `steve,tony` | Slug phải có trong `config/local.php` khoá `shift.agents`. |
| `--out` | `<data-root>/kpi/site/kpi-site.html` | Đường dẫn file HTML. Thư mục cha được tạo nếu thiếu. |
| `--refresh` | tắt | Chạy lại `kpi-magento.php` + `kpi-shopify.php` cho từng tháng × agent **trước khi** dựng trang. Đây là bước duy nhất chạm mạng. |

## Nguồn data

| Phần | Đọc từ |
|---|---|
| Bảng ticket, điểm base/bonus, đếm theo Type | `<data-root>/kpi/<year>_<mm>/{magento,shopify}_*_rp.md` |
| Tag ticket (`mp_cloud`, `after-hours`…) | `<data-root>/kpi/<year>_<mm>/{magento,shopify}_*.csv` |
| Điểm ca, ca cuối tuần/lễ | `<data-root>/shift/shift.json` qua `kpiShiftPoints()` |
| Đơn giá ca | `config/local.php` khoá `shift.points` |

Script **không** gọi `shift.php update`. Thiếu lịch trực thì điểm ca là `0` và
trang hiện ô trống nói rõ đó là dữ kiện, đúng luật bất biến số 8.

Tháng chưa có RP nào bị **bỏ qua**, liệt kê trong `skipped` của JSON output —
không dựng bảng rỗng gây hiểu nhầm là agent không có ticket nào. Muốn có tháng
đó thì chạy `--refresh`, hoặc chạy `kpi-magento.php`/`kpi-shopify.php` trước.

## Không hardcode

Template `templates/kpi-site.html` chỉ có duy nhất placeholder `__PAYLOAD__`.
Mọi thứ dưới đây sinh lúc build, nên sang tháng mới chỉ cần chạy lại lệnh:

- Danh sách tháng trong bộ chọn — từ `PAYLOAD.months`.
- Danh sách agent trong bộ chọn — từ `PAYLOAD.agents`.
- Đơn giá ca tối / cuối tuần / lễ — từ `config/local.php`.
- Mốc `Cập nhật`, ngày hôm nay, tháng hiện tại, mốc snapshot `shift.json`.
- Khoảng `closed_at` của query Freshdesk in ở footer.

## Quy trình thường dùng

```bash
# Đầu tháng: chốt lại 3 tháng gần nhất rồi dựng trang
php bin/kpi-site.php --refresh

# Chỉ dựng lại trang từ RP có sẵn, không chạm mạng
php bin/kpi-site.php

# Xem lại nửa đầu năm
php bin/kpi-site.php --months=1,2,3,4,5,6
```

## Kiểm tra sau khi dựng

- `months` trong JSON output đúng số tháng mong đợi, `skipped` rỗng.
- Đối chiếu vài con số với `kpi-total.php <month> <agent>` — hai đường phải
  khớp vì cùng đọc một RP.
- Mở file, đổi tháng và đổi agent một lượt xem có tháng nào rơi vào ô trống
  "chưa có lịch phân ca" ngoài dự kiến không.
