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
