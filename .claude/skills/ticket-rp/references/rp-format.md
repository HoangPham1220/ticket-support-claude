# Format RP bắt buộc

File: `/var/www/html/ce249b/ticket-data/rp/<ticket_id>_rp.md`. Bản rỗng để copy:
`/var/www/html/ticket-support-claude/templates/rp-template.md`.

```markdown
# RP Ticket <ticket_id>

## 1. Tóm tắt cho người đọc

### Tình trạng chung
- Trạng thái ticket: `Open / Pending / Done / Need customer / Need dev / Unknown`
- Số vấn đề còn lại:
- Cập nhật gần nhất: `YYYY-MM-DD HH:mm`

### Các vấn đề chính
| ID | Vấn đề | Trạng thái | Người/nhóm cần xử lý | Cập nhật gần nhất |
|---|---|---|---|---|
| ISSUE-1 | ... | ... | ... | ... |

---

## 2. Flow xử lý theo từng vấn đề

### ISSUE-1: Tên vấn đề ngắn gọn

**Trạng thái:** `Open / Pending / Done / Blocked / Need customer / Need dev`

**Mô tả ngắn:**
- ...

**Dòng thời gian cập nhật:**
- `YYYY-MM-DD HH:mm` - Tóm tắt sự kiện/cập nhật.

**Phân tích hiện tại:**
- Nguyên nhân khả nghi:
- Điều đã kiểm tra:
- Điều chưa rõ:

**Giả thuyết:**
| # | Giả thuyết | Cách kiểm chứng | Kết quả | Trạng thái |
|---:|---|---|---|---|
| H1 | ... | ... | ... | `Đang mở / Đã loại / Đã xác nhận` |

**Reproduce:**
- Đã reproduce được: `Có / Chưa / Không tái hiện`
- Môi trường: (site, user role, browser, phiên bản)
- Các bước: 1... 2... 3...
- Kết quả mong đợi vs thực tế:
- Nếu chưa reproduce, thiếu gì:

**Thay đổi đã thực hiện:**
| File | Hàm/khối | Thay đổi | Đã verify bằng |
|---|---|---|---|
| ... | ... | ... | ... |

**Việc cần làm tiếp:**
- [ ] ...

**Thông tin cần hỏi khách hàng nếu có:**
- ...

**Kết luận tạm thời:**
- ...

---

## 3. Phần dành cho Claude tiếp tục xử lý

### Context kỹ thuật
- File/log/tài liệu đã đọc:
- Dữ liệu kèm theo chưa đọc/không thể đọc:
- Các giả định hiện tại:
- Các dữ kiện quan trọng:
- Những điều không nên hiểu nhầm:

### Internal notes
- Lỗi/xung đột chỉ phát hiện trên local hoặc trong quá trình kiểm thử:
- Ảnh hưởng tới việc xác minh:
- Next action nội bộ:

### Mapping phản hồi mới vào issue
- Nếu phản hồi liên quan đến `...` thì cập nhật vào `ISSUE-1`.
- Nếu khách hàng trực tiếp nêu vấn đề mới và không khớp issue nào, tạo issue mới với ID tiếp theo.
- Nếu chỉ là phát hiện trên local/nội bộ, cập nhật `Internal notes`, không tạo issue.

### Next actions ưu tiên
1. ...
2. ...
3. ...

### Trạng thái handoff
- Phiên Claude tiếp theo cần bắt đầu từ:
- Không cần đọc lại:
- Cần đọc lại/kiểm tra thêm:
```

## Ba block điều tra: khi nào bắt buộc

`Giả thuyết`, `Reproduce` và `Thay đổi đã thực hiện` là phần quyết định RP có
giải quyết được ticket hay chỉ ghi chép lại nó.

| Block | Bắt buộc khi | Bỏ được khi |
|---|---|---|
| `Giả thuyết` | Nguyên nhân chưa xác nhận và đã thử >1 hướng | Nguyên nhân đã xác nhận, hoặc issue là yêu cầu customize không phải lỗi |
| `Reproduce` | Issue là lỗi/bug | Issue là yêu cầu tính năng, câu hỏi, báo giá |
| `Thay đổi đã thực hiện` | Đã sửa bất kỳ file nào | Chưa đụng code |

Bỏ block nào thì xoá hẳn khỏi issue đó, không để tiêu đề rỗng.

Luật cho từng block:

- **Giả thuyết**: một hàng cho mỗi hướng đã nghĩ tới, kể cả hướng đã bỏ. Giả
  thuyết bị loại phải **giữ lại** với trạng thái `Đã loại` và ghi bằng chứng
  loại nó — đây là thứ ngăn người sau thử lại đúng hướng đã chết.
- **Reproduce**: `Đã reproduce được` là trường quan trọng nhất của một bug. Chưa
  reproduce được thì phải ghi rõ thiếu gì, và đó chính là next action số 1.
- **Thay đổi đã thực hiện**: ghi tới mức hàm/khối, không dừng ở tên file. Cột
  `Đã verify bằng` ghi chính xác đã chạy gì (`php -l`, `module:status`, manual
  QA storefront), hoặc `chưa verify`.

## Nén issue đã Done

RP không được phình vô hạn. Khi một `ISSUE-*` chuyển `Done` **và** đã qua một
lượt cập nhật nữa mà khách không nhắc lại, nén nó lại còn:

- `Trạng thái: Done`
- `Mô tả ngắn` (giữ nguyên)
- `Dòng thời gian` rút còn 3 mốc: khách báo, nguyên nhân xác nhận, đóng issue
- `Kết luận cuối` một đoạn
- `Thay đổi đã thực hiện` (giữ nguyên — cần cho regression sau này)

Xoá `Giả thuyết`, `Reproduce`, `Điều chưa rõ`, `Việc cần làm tiếp` của issue đó.
Ghi `<!-- nén ngày YYYY-MM-DD -->` ở cuối issue.

Không nén issue `Done` nếu nó vừa được đóng trong chính lượt cập nhật này.

Nếu RP vượt ~40KB mà vẫn không nén được vì đang điều tra sâu, tách phần điều tra
sang `<ticket_id>_investigation.md` cùng thư mục và link từ issue tương ứng.
**Không** tự đẻ file phụ với tên tuỳ ý.

## Tương thích RP cũ

24/25 RP hiện có ghi tiêu đề `## 3. Phần dành cho Codex tiếp tục xử lý`. Khi cập
nhật một RP như vậy:

- Đổi tiêu đề đó thành `## 3. Phần dành cho Claude tiếp tục xử lý`.
- Đổi các cụm `Codex tiếp theo` trong `Trạng thái handoff` thành `Phiên tiếp
  theo`.
- **Giữ nguyên toàn bộ nội dung.** Đây là đổi nhãn, không phải viết lại.
- Không đụng vào RP mà lượt này không cần cập nhật.

## Quy tắc nội dung

- Mỗi vấn đề còn lại là một flow riêng trong mục 2. Không gộp nhiều vấn đề vào
  một issue chỉ vì chúng cùng ticket.
- `Số vấn đề còn lại` = số `ISSUE-*` chưa `Done`. Phát hiện nội bộ không được
  tính vào con số này.
- Không xoá lịch sử trong `Dòng thời gian cập nhật`. Chỉ append dòng mới.
- Không biến suy đoán thành sự thật. Chưa có bằng chứng thì ghi `chưa xác nhận`
  trong `Nguyên nhân khả nghi` hoặc `Điều chưa rõ`.
- Mục 1 dành cho người đọc nhanh, mục 3 dành cho phiên Claude sau. Không trộn.
- Workspace Customize và trạng thái active của module ghi vào
  `Context kỹ thuật`.
