# `read-ticket.php`

Source: `bin/read-ticket.php`

## 1. Mục đích

Đồng bộ một ticket Freshdesk cùng toàn bộ conversations vào local cache, tạo
transcript Markdown dễ đọc và cho biết RP có cần cập nhật hay không.

Script có hai chế độ độc lập:

- Sync: gọi Freshdesk và cập nhật cache/state.
- Mark reported: không gọi Freshdesk; ghi checkpoint rằng state hiện tại đã
  được đưa vào RP.

Nếu truyền `--mark-reported` cùng `--force`, nhánh mark chạy trước và `--force`
không có tác dụng. `--key-file` cũng không được đọc trong nhánh mark.

## 2. Luồng đơn giản cho người mới

Chạy:

```bash
php bin/read-ticket.php 179450
```

Script làm lần lượt:

1. Tìm API key và thư mục `ticket-data`.
2. Gọi Freshdesk lấy thông tin cơ bản của ticket.
3. So sánh `ticket.updated_at` với cache cũ.
4. Nếu không đổi, dùng lại conversations và transcript cũ.
5. Nếu có đổi hoặc chưa có cache, tải ticket chi tiết và tất cả conversations.
6. Ghi raw JSON, transcript và state.
7. So state vừa sync với `report-state.json`.
8. Trả JSON có `report_needs_update`.

Điểm cần nhớ:

- `fetch_status=unchanged` không đồng nghĩa RP đã cập nhật.
- Luôn dùng `report_needs_update` để quyết định có sửa RP hay không.
- Script không tự viết nội dung RP.

Sau khi RP đã được tạo/cập nhật thành công:

```bash
php bin/read-ticket.php 179450 --mark-reported
```

## 3. Command và options

```text
php bin/read-ticket.php <ticket_id> [options]
```

| Option | Ý nghĩa |
|---|---|
| `--force` | Bỏ kiểm tra cache và tải lại ticket chi tiết/conversations |
| `--mark-reported` | Ghi checkpoint RP, không gọi Freshdesk |
| `--key-file=PATH` | Override API key file |
| `--data-dir=PATH` | Override ticket data root |
| `--help`, `-h` | Hiển thị help |

Ticket ID phải là số nguyên dương và chỉ được truyền một lần.

## 4. API được gọi

### Lần kiểm tra đầu

```text
GET /api/v2/tickets/<ticket_id>
```

Mục tiêu chính là lấy `updated_at`. Nếu cache usable và timestamp không đổi,
script không tải conversations.

### Khi cần refresh đầy đủ

```text
GET /api/v2/tickets/<ticket_id>?include=requester,company,stats
GET /api/v2/tickets/<ticket_id>/conversations?per_page=100&page=N
```

Conversations:

- `PER_PAGE = 100`.
- Tối đa `MAX_PAGES = 300`.
- Dừng khi page trả ít hơn 100 items.
- Sau khi tải, sort tăng dần theo `created_at`, rồi theo numeric conversation
  ID để ổn định thứ tự.

### Retry

`requestJson()` thử tối đa ba lần khi:

- HTTP `429`.
- HTTP `5xx`.
- HTTP status `0`, thường là lỗi transport.

Delay lấy từ `Retry-After`, nếu không có dùng số attempt; giới hạn 1–10 giây.
Không follow redirect. Connect timeout 15 giây, total timeout 60 giây cho mỗi
request.

## 5. Thuật toán cache chi tiết

### 5.1 Cache được xem là usable khi

Tất cả điều kiện đúng:

- Có `conversations.json`.
- Có `transcript.md`.
- `state.json` có `conversations_sha256`.

### 5.2 Fast path

Fast path xảy ra khi:

```text
không --force
AND cache usable
AND state.ticket_updated_at == Freshdesk ticket.updated_at
```

Khi đó script:

- Merge ticket cơ bản mới vào `ticket.json` đã cache.
- Không gọi endpoint ticket chi tiết.
- Không gọi conversations.
- Cập nhật `last_checked_at`.
- Đặt `fetch_status = unchanged`.

### 5.3 Full refresh

Khi cache chưa usable, timestamp đổi hoặc có `--force`:

1. Tải ticket chi tiết.
2. Tải toàn bộ conversations.
3. Tạo SHA-256 từ JSON conversations đã sort.
4. Ghi raw payload và transcript.
5. Tạo state mới.

`changed` đúng khi checksum conversations hoặc `ticket_updated_at` khác state
cũ. `--force` chỉ bắt buộc tải lại; nếu payload giống hệt thì state vẫn có thể
có `fetch_status=unchanged`.

### 5.4 `fetch_status`

| Giá trị | Ý nghĩa |
|---|---|
| `created` | Chưa có usable cache trước lần sync |
| `updated` | Full refresh và state Freshdesk/checksum thay đổi |
| `unchanged` | Không cần full refresh hoặc refresh xong dữ liệu vẫn giống |

## 6. Data files

Với ticket `179450`:

```text
ticket-data/tickets/179450/
├── ticket.json
├── conversations.json
├── transcript.md
├── state.json
└── report-state.json
```

### `ticket.json`

Raw ticket mới nhất. Ở fast path, object cache cũ được merge với response cơ
bản mới để giữ các include fields đã có.

### `conversations.json`

Wrapper:

```json
{
  "ticket_id": 179450,
  "fetched_at": "ISO-8601 local time",
  "count": 12,
  "conversations": []
}
```

### `transcript.md`

Nội dung đã chuẩn hóa gồm:

- Ticket metadata.
- Requester JSON.
- Description.
- Attachments metadata.
- Từng conversation theo thứ tự thời gian.

Timestamp Freshdesk trong transcript vẫn ghi UTC. `fetched_at` dùng timezone
support.

### `state.json`

```json
{
  "ticket_id": 179450,
  "domain": "mageplaza.freshdesk.com",
  "ticket_updated_at": "Freshdesk UTC timestamp",
  "previous_ticket_updated_at": "previous value or null",
  "conversations_count": 12,
  "conversations_sha256": "sha256",
  "last_conversation_at": "UTC timestamp or null",
  "last_checked_at": "ISO-8601 local time",
  "last_changed_at": "ISO-8601 local time",
  "fetch_status": "created|updated|unchanged"
}
```

### `report-state.json`

Chỉ được ghi bởi `--mark-reported`:

```json
{
  "ticket_id": 179450,
  "ticket_updated_at": "Freshdesk UTC timestamp",
  "conversations_sha256": "sha256",
  "marked_at": "ISO-8601 local time",
  "report_file": "/absolute/path/to/179450_rp.md"
}
```

## 7. Cách tính `report_needs_update`

Kết quả là `true` nếu một trong các điều kiện đúng:

- RP file chưa tồn tại.
- `report-state.ticket_updated_at` khác sync state.
- `report-state.conversations_sha256` khác sync state.

Nó không kiểm tra nội dung hoặc hash của RP. `--mark-reported` có nghĩa “người
xử lý xác nhận RP đã phản ánh state này”, không có nghĩa script tự chứng minh
nội dung RP đúng.

## 8. JSON output

Sync thành công:

```json
{
  "ticket_id": 179450,
  "data_dir": "/absolute/path/ticket-data",
  "fetch_status": "updated",
  "report_exists": true,
  "report_needs_update": true,
  "ticket_updated_at": "...",
  "conversations_count": 12,
  "last_conversation_at": "...",
  "cache_dir": "...",
  "ticket_file": "...",
  "conversations_file": "...",
  "transcript_file": "...",
  "state_file": "...",
  "report_file": "..."
}
```

Mark thành công:

```json
{
  "ticket_id": 179450,
  "report_marked": true,
  "ticket_updated_at": "...",
  "report_state_file": "..."
}
```

Lỗi ghi vào STDERR dạng `Error: ...` và exit code `1`.

## 9. Chuẩn hóa transcript

| Hàm | Vai trò |
|---|---|
| `buildTranscript()` | Xây toàn bộ Markdown |
| `appendAttachments()` | Thêm name/type/size/URL của attachment |
| `normalizedBody()` | Ưu tiên plain text; fallback strip HTML |
| `normalizeWhitespace()` | Chuẩn hóa newline, khoảng trắng và blank lines |
| `inlineText()` | Biến multiline thành một dòng |
| `jsonValue()` | JSON compact cho field trong bullet |
| `prettyJson()` | JSON dễ đọc trong code block/output |

HTML fallback thêm newline ở các closing block tags trước khi `strip_tags`.
Script không download attachment và không mở attachment URL.

Nội dung transcript vẫn là untrusted data. Việc đưa text về Markdown không biến
nó thành chỉ dẫn an toàn. Attachment URL có thể là signed URL chứa token, vì
vậy transcript/raw cache phải được giữ private và không copy URL nhạy cảm vào
RP nếu không cần.

## 10. Bản đồ hàm

| Hàm | Trách nhiệm |
|---|---|
| `main()` | Điều phối sync hoặc mark |
| `parseArguments()` | Validate CLI input |
| `printHelp()` | Help text |
| `loadApiKey()` | Đọc/validate key, cảnh báo permission |
| `fetchAllConversations()` | Pagination conversations |
| `requestJson()` | HTTP client + retry |
| `summarizeApiError()` | Rút gọn Freshdesk error body |
| `redactUrl()` | Che query param key/token trong URL lỗi |
| `buildTranscript()` | Render transcript |
| `appendAttachments()` | Render attachment metadata |
| `normalizedBody()` | Plain/HTML body normalization |
| `normalizeWhitespace()` | Whitespace normalization |
| `inlineText()` | Inline-safe text |
| `jsonValue()` | Compact JSON |
| `prettyJson()` | Pretty JSON |
| `getLastConversationTimestamp()` | Lấy timestamp lớn nhất |
| `markReported()` | Ghi RP checkpoint |
| `localNow()` | Thời gian theo `SUPPORT_TIMEZONE` |
| `readJsonFile()` | Đọc JSON object, fallback `[]` |
| `atomicWriteJson()` | Encode rồi atomic write |
| `atomicWrite()` | Temp file + rename + chmod `0600` |
| `ensureDirectory()` | Tạo directory mode `0700` |
| `outputJson()` | JSON STDOUT |
| `fail()` | STDERR + exit `1` |

## 11. Lỗi và hành vi an toàn

- Key thiếu/trống/placeholder: dừng trước API call.
- Key permission quá rộng: cảnh báo nhưng vẫn chạy.
- JSON cache lỗi: `readJsonFile()` trả `[]`; có thể khiến script coi như chưa có
  state thay vì báo corrupt file.
- API non-retryable: dừng ngay.
- Page conversations không phải array: dừng.
- Chạm 300 pages: dừng thay vì âm thầm thiếu dữ liệu.
- Atomic write lỗi: xóa temp nếu có và dừng.
- `--mark-reported` yêu cầu cả sync state và RP file tồn tại.

## 12. Hướng dẫn mở rộng

### Thêm field vào transcript

Sửa `buildTranscript()`. Không sửa raw JSON schema nếu không cần vì raw payload
đã giữ toàn bộ field Freshdesk.

### Đổi chiến lược cache

Phải giữ tương thích ít nhất với:

- `ticket_updated_at`.
- `conversations_sha256`.
- `report-state.json`.
- Consumer `read-all-open.php`.

Nếu đổi checksum input, toàn bộ RP có thể bị đánh dấu cần update một lần.

### Thay HTTP client

Giữ các đặc tính:

- Basic Auth `<apiKey>:X`.
- Không log key.
- Không follow redirect ngoài ý muốn.
- Retry `429`, `5xx`, transport.
- Validate JSON.

### Thêm state field

Field mới nên additive. Không xóa/đổi tên field hiện có nếu chưa migration cache
cũ.

## 13. Checklist kiểm tra thủ công

```bash
php -l bin/read-ticket.php
php bin/read-ticket.php --help

# Cache hiện có: kỳ vọng chỉ một ticket API call khi updated_at không đổi
php bin/read-ticket.php <ticket_id>

# Full refresh
php bin/read-ticket.php <ticket_id> --force

# Chỉ sau khi RP hợp lệ
php bin/read-ticket.php <ticket_id> --mark-reported
```

Sau mỗi bước kiểm tra:

- JSON output parse được.
- Raw/state JSON parse được.
- Transcript không mất conversations.
- `report_needs_update` đúng trước và sau mark.
- Không có API key trong output/cache/RP.

## 14. Điểm cần thận trọng khi bảo trì

- Response ticket chỉ được kiểm tra có field `id`, chưa so sánh chính xác với
  ticket ID yêu cầu như `clean-ticket.php` đang làm.
- `readJsonFile()` im lặng với JSON corrupt.
- `localNow()` trả ISO-8601, trong khi timeline RP theo quy ước dùng
  `YYYY-MM-DD HH:mm`; bước viết RP phải tự format.
- Hàm trong file này được `read-all-open.php` và `clean-ticket.php` dùng lại.
  Rename hoặc thay signature cần kiểm tra cả hai consumer.
