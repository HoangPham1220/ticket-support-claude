# `clean-ticket.php`

Source: `bin/clean-ticket.php`

## 1. Mục đích

Quét dữ liệu ticket local và archive dữ liệu của ticket đã `Closed` trên
Freshdesk vào các thư mục `done`.

Script không dựa vào status trong RP hoặc cache. Mỗi ticket được xác minh bằng
Freshdesk API ngay trước quyết định archive.

## 2. Luồng đơn giản cho người mới

Luôn xem trước:

```bash
php bin/clean-ticket.php --dry-run
```

Luồng:

1. Quét PDF, RP, ticket cache và Customize workspace.
2. Gom các file/thư mục có cùng ticket ID.
3. Gọi Freshdesk một lần cho mỗi ticket ID.
4. Nếu status khác `5`, giữ nguyên.
5. Nếu status là `5`, kiểm tra:
   - Customize workspace không active.
   - Không có file/thư mục trùng ở đích `done`.
6. Dry-run chỉ báo “would archive”.
7. Chạy không có `--dry-run` mới thực sự `rename` dữ liệu.

Ví dụ chạy thật:

```bash
php bin/clean-ticket.php
```

## 3. Command và options

```text
php bin/clean-ticket.php [options]
```

| Option | Ý nghĩa |
|---|---|
| `--dry-run` | Vẫn gọi API và kiểm tra xung đột nhưng không move |
| `--key-file=PATH` | Override API key |
| `--data-dir=PATH` | Override ticket data root |
| `--help`, `-h` | Help |

## 4. Source discovery

Script chỉ quét cấp đầu:

| Loại | Pattern | Archive destination |
|---|---|---|
| PDF | `pdf/<id>_print.pdf` | `pdf/done/<id>_print.pdf` |
| RP | `rp/<id>_rp.md` | `rp/done/<id>_rp.md` |
| Ticket cache | `tickets/<id>/` | `tickets/done/<id>/` |
| Customize | `customize/<id>/` | `customize/done/<id>/` |

Quy tắc ID là số nguyên dương, không có leading restriction ngoài chữ số đầu
phải từ `1–9`.

Các thư mục `done`, `current.json` và item tên sai pattern không được xem là
ticket source. Symlink directory ở `tickets/`/`customize/` bị từ chối rõ ràng.
Với PDF/RP, code chỉ kiểm tra `isFile()` nên symlink tới file có thể được
discover tùy filesystem/PHP; nếu được discover thì `rename()` sẽ move chính
symlink, không move target.

Discovery order:

1. PDF.
2. RP.
3. Ticket cache.
4. Customize.

Mỗi nhóm được sort theo numeric ticket ID. Khi merge, ticket đã thấy trước giữ
vị trí insertion; do đó thứ tự xử lý tổng thể theo discovery, không nhất thiết
là một global numeric sort nếu ticket chỉ xuất hiện ở nhóm sau.

## 5. Gom dữ liệu theo ticket

Internal shape:

```php
[
    179450 => [
        'discovered_from' => ['pdf', 'rp', 'ticket_cache', 'customize'],
        'pdf' => ['/.../179450_print.pdf'],
        'rp' => ['/.../179450_rp.md'],
        'ticket_cache' => ['/.../tickets/179450'],
        'customize' => ['/.../customize/179450'],
    ],
]
```

PDF không bắt buộc. RP/cache/Customize không có PDF vẫn được xử lý.

## 6. Xác minh Freshdesk

Endpoint:

```text
GET /api/v2/tickets/<ticket_id>
```

`fetchTicketForCleanup()`:

- Basic Auth bằng API key.
- Không follow redirect.
- Connect timeout 15 giây.
- Total timeout 60 giây.
- Retry tối đa ba lần cho `429`, `5xx`, status `0`.
- Tôn trọng `Retry-After`, giới hạn 1–10 giây.
- Validate JSON object.
- Validate response `id` đúng ticket ID yêu cầu.

Chỉ numeric status `5` được coi là Closed. Mọi status khác đều `kept`.

## 7. Customize active protection

Nếu ticket Closed có Customize source, script gọi:

```php
assertCustomizeTicketInactive($dataPaths, $ticketId)
```

Hàm scan `app/code/*/*` của toàn bộ site trong `config/local.php`, tìm symlink
có real target nằm trong `ticket-data/customize/<ticket_id>`. Nếu có, ticket đó
nhận result `error` kèm site alias và không archive bất cứ dữ liệu nào.

Phải deactivate hoặc activate cùng component sang ticket khác trước.

Protection chỉ cần chạy ở nhánh Closed vì ticket không Closed vốn không được
move.

## 8. Preflight destination

`buildArchiveMoves()` tạo toàn bộ move plan của một ticket.

Trước move, `assertArchiveDestinationsAvailable()` kiểm tra tất cả destination:

- Không tồn tại file.
- Không tồn tại directory.
- Không tồn tại symlink, kể cả broken symlink.
- Parent `done` directory phải tồn tại.

Nếu một destination xung đột, toàn ticket không được move.

Script không merge và không overwrite archive cũ.

## 9. Move và rollback

`executeArchiveMoves()` dùng `rename()` theo thứ tự:

1. PDF.
2. RP.
3. Ticket cache.
4. Customize.

Nếu move sau lỗi:

1. Duyệt các move đã thành công theo thứ tự ngược.
2. Rename chúng về source.
3. Ghi rõ destination nào rollback thất bại.

Rollback chỉ trong phạm vi một ticket. Ticket khác vẫn tiếp tục xử lý.

`rename()` atomic khi source/destination trên cùng filesystem. Nếu data layout
được thay đổi để `done` nằm ở filesystem khác, hành vi có thể thất bại.

## 10. Process lock

Lock file:

```text
<system temp>/codex-clean-ticket-<sha256(data-root)>.lock
```

Script dùng `flock(LOCK_EX | LOCK_NB)`.

- Hai cleanup cho cùng data root không chạy đồng thời.
- Data root khác có lock khác.
- Lock được lấy sau discovery/key loading và trước API loop.

Có một race window nhỏ giữa source discovery và lúc lấy lock. Không có script
khác nên move source trong khoảng này.

## 11. Dry-run

Dry-run vẫn:

- Quét filesystem.
- Đọc API key.
- Gọi Freshdesk cho mọi ticket.
- Kiểm tra Closed status.
- Kiểm tra Customize active.
- Kiểm tra destination collision.

Dry-run không gọi `executeArchiveMoves()`. Nó dùng `describeMoves()` để trả plan.

Vì vẫn gọi API, dry-run có thể lỗi do network/rate limit và có chi phí API.

## 12. JSON output và exit code

```json
{
  "dry_run": true,
  "closed_status_id": 5,
  "scan_order": ["pdf", "rp", "ticket_cache", "customize"],
  "sources_found": {
    "pdf": 1,
    "rp": 2,
    "ticket_cache": 2,
    "customize": 1
  },
  "tickets_scanned": 2,
  "archived": 0,
  "would_archive": 1,
  "kept": 1,
  "errors": 0,
  "results": []
}
```

`sources_found` đếm số ticket có loại source đó, không đếm số file.

Per-ticket result:

- `kept`: Freshdesk status khác `5`.
- `would_archive`: Closed + dry-run + preflight pass.
- `archived`: Closed + move thành công.
- `error`: API, active symlink, collision hoặc move/rollback lỗi.

Exit code:

- `0`: không có result error.
- `1`: ít nhất một ticket error hoặc lỗi setup/lock.

Script vẫn xử lý các ticket sau khi một ticket error.

## 13. Bản đồ hàm

| Hàm | Trách nhiệm |
|---|---|
| `cleanTicketMain()` | Điều phối toàn flow và lock |
| `parseCleanTicketArguments()` | CLI parser |
| `printCleanTicketHelp()` | Help |
| `findTicketSources()` | Discovery theo bốn loại |
| `findTicketFileSources()` | Scan PDF/RP theo regex |
| `findTicketCacheSources()` | Scan numeric cache directories |
| `findCustomizeSources()` | Scan numeric Customize directories |
| `mergeTicketSources()` | Gom source theo ticket ID |
| `normalizeFreshdeskDomain()` | Chuẩn hóa/validate domain |
| `fetchTicketForCleanup()` | GET ticket + retry + ID validation |
| `buildArchiveMoves()` | Tạo move plan |
| `assertArchiveDestinationsAvailable()` | Preflight collision/parent |
| `executeArchiveMoves()` | Rename + rollback |
| `describeMoves()` | Chuyển move plan thành JSON-friendly data |
| `buildCleanTicketOutput()` | Summary counts/result |

Hàm dùng lại từ file khác:

- Từ `read-ticket.php`: `loadApiKey()`, `summarizeApiError()`, `outputJson()`,
  `fail()` và các constant chung.
- Từ `customize.php`: `assertCustomizeTicketInactive()`.
- Từ `paths.php`: data/key path helpers.

## 14. Lỗi và tính an toàn

- Thiếu bất kỳ top-level data directory: dừng trước scan.
- Không có source: trả output rỗng, không cần API key.
- Không lấy được lock: dừng.
- Một ticket API lỗi: result error, tiếp tục ticket khác.
- Response sai ticket ID: error, không move.
- Active Customize: error, không move ticket.
- Destination tồn tại: error, không overwrite.
- Rollback thất bại: error ghi rõ path cần xử lý tay.

Script không xóa dữ liệu; nó move vào `done`. Tuy nhiên move là thay đổi material,
vì vậy `--dry-run` luôn là bước vận hành khuyến nghị.

## 15. Hướng dẫn mở rộng

### Thêm loại artifact mới

Cần cập nhật đồng bộ:

1. `supportDataPaths()` và `ensureSupportDataLayout()` nếu có root mới.
2. `$paths` trong `cleanTicketMain()`.
3. Source discovery.
4. Internal source shape/default.
5. `buildArchiveMoves()`.
6. `scan_order` và `sources_found`.
7. `AGENTS.md` và docs.

### Đổi Closed status

Không hard-code rải rác. Sửa `CLEAN_TICKET_CLOSED_STATUS` và xác minh Freshdesk
status mapping hiện hành.

### Archive sang storage khác

`rename()` có thể không hoạt động cross-filesystem. Cần thiết kế copy + fsync +
checksum + delete + rollback riêng; không thay `rename` bằng copy/delete đơn
giản.

### Xử lý archive đã tồn tại

Hiện policy là fail. Nếu cần merge/versioning phải có quy ước rõ; không tự động
overwrite.

## 16. Checklist kiểm tra thủ công

```bash
php -l bin/read-ticket.php
php -l bin/customize.php
php -l bin/clean-ticket.php
php bin/clean-ticket.php --help
php bin/clean-ticket.php --dry-run
```

Kiểm tra:

- Scan counts khớp top-level data.
- Ticket non-Closed đều `kept`.
- Closed + active Customize bị từ chối.
- Destination collision được phát hiện ở dry-run.
- Không file nào move trong dry-run.
- Chạy thật chỉ sau khi review toàn bộ `would_archive`.
- Sau chạy thật, source biến mất và destination xuất hiện đủ.

## 17. Điểm cần thận trọng khi bảo trì

- `clean-ticket.php` import hai script CLI chứa global functions; kiểm tra name
  collision khi thêm hàm.
- Discovery xảy ra trước lock.
- Lock chỉ bảo vệ các lần chạy `clean-ticket.php`, không khóa `customize.php`
  hay thao tác tay.
- `customize/current.json` không phải ticket directory và không được archive.
- `customize.php archive` chỉ archive Customize workspace; `clean-ticket.php`
  archive đồng bộ cả bốn loại dựa trên Freshdesk status.
