# `read-all-open.php`

Source: `bin/read-all-open.php`

## 1. Mục đích

Tìm tất cả ticket Freshdesk đang `Open` và được gán cho một agent, sau đó gọi
`read-ticket.php` tuần tự cho từng ticket.

Script chỉ đồng bộ cache. Nó không:

- Phân tích transcript.
- Tạo/cập nhật RP.
- Chạy `--mark-reported`.

Các bước RP nằm ở lớp workflow trong `AGENTS.md`.

## 2. Luồng đơn giản cho người mới

```bash
php bin/read-all-open.php
```

Luồng:

1. Dùng agent mặc định Steve, ID `24040487905`.
2. Search Freshdesk các ticket status `2` (`Open`).
3. Tải đủ các search pages trong giới hạn API.
4. Kiểm tra lại status và responder ID của từng result.
5. Sắp xếp ticket mới cập nhật nhất trước.
6. Chạy `read-ticket.php <id>` lần lượt.
7. Gom kết quả thành một JSON lớn.

Một ticket sync lỗi không làm các ticket sau bị bỏ qua. Lỗi search tổng thể thì
script dừng.

## 3. Command và options

```text
php bin/read-all-open.php [options]
```

| Option | Ý nghĩa |
|---|---|
| `--agent=NAME` | Tên hiển thị trong output, mặc định `Steve` |
| `--agent-id=ID` | Agent ID thực sự dùng để search |
| `--key-file=PATH` | Override API key file |
| `--data-dir=PATH` | Forward data root cho child `read-ticket.php` |
| `--help`, `-h` | Help |

Lưu ý: `--agent=NAME` chỉ là label. Nó không thay đổi đối tượng search; phần
search dùng `--agent-id` hoặc `FRESHDESK_STEVE_AGENT_ID`.

## 4. Hằng số nghiệp vụ

| Constant | Giá trị | Ý nghĩa |
|---|---:|---|
| `READ_ALL_OPEN_DEFAULT_AGENT` | `Steve` | Display name |
| `READ_ALL_OPEN_DEFAULT_AGENT_ID` | `24040487905` | Agent mặc định |
| `READ_ALL_OPEN_STATUS` | `2` | Freshdesk Open |
| `READ_ALL_OPEN_SEARCH_MAX_PAGES` | `10` | Giới hạn Search API |

## 5. Search API

Query:

```text
GET /api/v2/search/tickets?query="agent_id:<id> AND status:2"&page=N
```

`fetchOpenTicketsForAgent()`:

1. Đọc `results` và optional `total`.
2. Deduplicate theo ticket ID.
3. Client-side filter lại:
   - `status === 2`.
   - `responder_id === agentId`.
4. Dừng khi page rỗng hoặc số unique results đạt `total`.
5. Tối đa 10 pages.

Nếu Freshdesk báo `total` lớn hơn số có thể tải trong 10 pages, script dừng với
lỗi. Đây là fail-safe để không tạo snapshot thiếu mà người dùng tưởng là đầy
đủ.

Search API thường trả tối đa 30 results/page; giới hạn vận hành thực tế khoảng
300 ticket.

## 6. Thứ tự xử lý

Sau search, tickets được sort:

1. `updated_at` giảm dần.
2. Nếu bằng nhau, ticket ID giảm dần.

Mục tiêu là xử lý ticket mới thay đổi trước.

## 7. Cách gọi `read-ticket.php`

Với mỗi ticket, `runReadTicket()` tạo child process:

```text
<current PHP binary>
bin/read-ticket.php
<ticket_id>
--key-file=<resolved key file>
[--data-dir=<override nếu có>]
```

Đặc tính:

- Dùng `PHP_BINARY`, không hard-code `php`.
- Working directory là ticket tooling root.
- STDIN được đóng.
- STDOUT và STDERR được capture riêng.
- Chạy tuần tự, không song song.
- Child exit khác `0` trở thành result `sync_status=error`.
- Child thành công nhưng STDOUT không phải JSON cũng là error.

`ticket_id` trong child payload bị bỏ trước khi merge vì parent đã có
`ticket_id`.

## 8. JSON output

```json
{
  "agent": {
    "id": 24040487905,
    "name": "Steve"
  },
  "status": {
    "id": 2,
    "name": "Open"
  },
  "tickets_found": 3,
  "tickets_synced": 2,
  "tickets_failed": 1,
  "results": [
    {
      "ticket_id": 179450,
      "subject": "...",
      "status": 2,
      "responder_id": 24040487905,
      "listed_updated_at": "...",
      "sync_status": "success",
      "fetch_status": "unchanged",
      "report_needs_update": false
    }
  ]
}
```

Result lỗi:

```json
{
  "ticket_id": 179451,
  "subject": "...",
  "sync_status": "error",
  "error": "read-ticket error message"
}
```

`tickets_found` là snapshot search. `tickets_synced`/`tickets_failed` dựa trên
child process result.

## 9. Bản đồ hàm

| Hàm | Trách nhiệm |
|---|---|
| `readAllOpenMain()` | Điều phối search, sort, sync và output |
| `parseReadAllOpenArguments()` | Parse/validate CLI |
| `printReadAllOpenHelp()` | Help |
| `fetchOpenTicketsForAgent()` | Search pagination, dedupe, filter, limit |
| `runReadTicket()` | Spawn child process và chuẩn hóa result |

Các hàm/hằng dùng từ `read-ticket.php`:

- `requestJson()`.
- `loadApiKey()`.
- `outputJson()`.
- `fail()`.
- `supportDefaultApiKeyFile()` qua dependency `paths.php`.
- `DEFAULT_FRESHDESK_DOMAIN`.

## 10. Lỗi và phạm vi ảnh hưởng

### Fatal cho toàn command

- Argument sai.
- Domain/key sai.
- Search API lỗi.
- Search response sai schema.
- Kết quả vượt giới hạn 10 pages.

### Chỉ lỗi một ticket

- Không spawn được child.
- Child exit non-zero.
- Child trả STDOUT không phải JSON.

Sau lỗi một ticket, loop vẫn tiếp tục.

Một warning ghi vào STDERR của child nhưng child exit `0` không được đưa vào
result; parent chỉ dùng STDERR khi child thất bại.

## 11. Tính nhất quán và giới hạn

- Snapshot search có thể lag vài phút do Freshdesk indexing.
- Ticket có thể đổi status/assignee giữa lúc search và lúc child sync. Parent
  giữ metadata từ search trong `listed_updated_at`; child vẫn sync ticket theo
  ID.
- Không có lock giữa nhiều lần `read-all-open`; atomic file write trong
  `read-ticket.php` giảm rủi ro file dở nhưng không ngăn hai process gọi API
  trùng nhau.
- Chạy tuần tự giúp tránh rate limit và race cache, đổi lại thời gian tăng tuyến
  tính theo số ticket.

## 12. Hướng dẫn mở rộng

### Đổi agent mặc định

Ưu tiên dùng environment hoặc option thay vì sửa constant:

```bash
FRESHDESK_STEVE_AGENT_ID=<id> php bin/read-all-open.php
```

### Hỗ trợ status khác

Không chỉ đổi constant. Cần cập nhật:

- Search query.
- Client-side filter.
- Output label.
- Tên command/help nếu ý nghĩa không còn “all open”.

### Thêm concurrency

Phải giải quyết trước:

- Freshdesk rate limit.
- Giới hạn số child.
- Output order.
- Hai child có thể ghi cùng ticket.
- Graceful cancellation.
- Retry và tổng hợp exit status.

Không nên thêm parallel đơn giản bằng `&`.

### Thay subprocess bằng gọi hàm trực tiếp

Hiện subprocess giúp cô lập lỗi `fail()` vì hàm đó gọi `exit(1)`. Nếu gọi
`main()` trực tiếp, một ticket lỗi sẽ kết thúc toàn batch. Muốn bỏ subprocess
phải refactor `read-ticket.php` sang exception/service trước.

## 13. Checklist kiểm tra thủ công

```bash
php -l bin/read-ticket.php
php -l bin/read-all-open.php
php bin/read-all-open.php --help
php bin/read-all-open.php
```

Đối chiếu:

- `tickets_found = tickets_synced + tickets_failed`.
- Không có ticket ngoài snapshot `results`.
- Mỗi success result có `report_needs_update`.
- Ticket error không ngăn ticket sau chạy.
- Không có API key trong JSON/error.
- Nếu override `--data-dir`, child output trỏ đúng data root.

## 14. Điểm cần thận trọng khi bảo trì

- File này phụ thuộc các global function của `read-ticket.php`.
- `--agent` chỉ là label; tên option có thể khiến người mới hiểu nhầm.
- Giới hạn 10 pages là safety boundary, không được âm thầm bỏ qua.
- Script không xử lý RP. Không thêm `--mark-reported` tự động nếu chưa có bước
  xác nhận RP thực sự được cập nhật.
- Parent chuyển nguyên chuỗi `--key-file` cho child. Nếu chạy command ngoài
  tool root với relative key path, parent và child có thể resolve khác nhau;
  nên chạy từ tool root hoặc dùng absolute path.
