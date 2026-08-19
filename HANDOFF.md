# Handoff — hệ thống ticket support cho Claude

- Cập nhật: `2026-08-19 17:00`
- Trạng thái: **hệ thống đã dựng xong và chạy được**. Còn 2 quyết định chờ user.
- Đọc file này là đủ để làm tiếp, không cần đọc lại lịch sử hội thoại.

---

## 1. Đã có gì

Hệ thống mới: `/var/www/html/ticket-support-claude` (git repo, 2 commit).
Hệ thống Codex cũ `/var/www/html/ticket-support`: **0 file bị sửa**, read-only.

| Thành phần | Vị trí | Ghi chú |
|---|---|---|
| Luật thường trực | `CLAUDE.md` (4.4KB) | Ba root, 7 luật bất biến, bảng tra skill |
| 5 skill | `.claude/skills/` | ticket-rp, ticket-sweep, ticket-kpi, magento-customize, ticket-cleanup |
| 9 slash command | `.claude/commands/` | `/read-tk`, `/read-all-open`, `/create-rp`, `/update-rp`, `/clean-tk`, `/kpi`, `/create-custom`, `/swap`, `/customize-status` |
| 2 subagent | `.claude/agents/` | `ticket-analyst` (đọc song song), `rp-auditor` (kiểm RP) |
| Guard | `.claude/hooks/guard.sh` | Chặn đọc API key + chặn ghi vào hệ thống cũ |
| 7 PHP CLI | `bin/` | Copy nguyên trạng từ hệ cũ, **identical**, không sửa dòng nào |

Ba root:

| Root | Giá trị |
|---|---|
| Tool root | `/var/www/html/ticket-support-claude` |
| Data root | `/var/www/html/ce249b/ticket-data` (dùng chung với hệ cũ) |
| Magento root | `/var/www/html/ce249b` |

Gọi từ đâu: config được symlink vào `/var/www/html` (`CLAUDE.md` + `.claude/`),
nên `cd /var/www/html && claude` là dùng được. Mọi đường dẫn trong skill/command
đều **tuyệt đối** vì cwd không cố định.

Đã verify: `php -l` 8/8 sạch · frontmatter 16/16 parse OK · guard 18/18 case đúng
· `customize.php status` và `read-ticket.php 178622` chạy thật thành công · secret
không lọt vào git.

---

## 2. Đã sửa gì ở lượt vừa rồi

1. `ticket-analyst` được cấp `Bash` trong khi prompt cấm nó chạy script → bỏ `Bash`.
2. `git init` + 2 commit (trước đó không có lịch sử, không rollback được).
3. Guard bỏ sót `rm -rf /var/www/html/ticket-support` không có `/` cuối → đã vá
   bằng boundary, vẫn không khớp nhầm `ticket-support-claude`.
4. Thêm 3 block vào format RP: `Giả thuyết`, `Reproduce`, `Thay đổi đã thực hiện`
   (có điều kiện, không bắt buộc mù).
5. Thêm luật nén issue `Done` và luật tương thích RP cũ (24/25 RP còn ghi
   `Phần dành cho Codex` → đổi nhãn sang `Claude` khi chạm vào, giữ nguyên nội dung).

---

## 3. HAI QUYẾT ĐỊNH ĐANG CHỜ USER

### Quyết định 1 — luật nén RP (đang có rủi ro thật)

Luật nén issue `Done` đã được viết vào `references/rp-format.md`, nhưng
`ticket-data/` **không có version control và không có backup**. Nén = xoá vĩnh
viễn. Khách reopen issue cũ là mất phần `Giả thuyết` / `Điều chưa rõ` đã xoá.

Hai lựa chọn đã đưa cho user:

- **A.** `git init` trong `/var/www/html/ce249b/ticket-data/rp/` (744KB text
  thuần, 32 file — hợp git lý tưởng). Nén thành an toàn tuyệt đối, thêm được
  lịch sử RP mà hiện giờ hoàn toàn không có. Hệ Codex cũ không bị ảnh hưởng.
- **B.** Đổi luật nén từ *xoá* sang *chuyển xuống mục `Phụ lục issue đã đóng`
  cuối file*. Không mất gì, RP vẫn gọn phần trên.

**Chưa chọn.** Trong lúc chưa chọn, **không áp dụng luật nén** cho RP nào.

### Quyết định 2 — có viết `investigation.md` không (quan trọng hơn)

Xem mục 4. User chưa trả lời.

---

## 4. Phát hiện chính: hệ thống thiếu luồng GIẢI QUYẾT

Đã audit: hệ thống có luồng **báo cáo** thống nhất và tốt, nhưng **không có chỗ
nào định nghĩa cách điều tra một vấn đề kỹ thuật**. Về verify chỉ có đúng một
dòng lẫn trong `CLAUDE.md` và vài bước enable-module/clean-cache trong
`magento-customize`.

Luồng báo cáo đang có:

```
đồng bộ cache → kiểm tra report_needs_update → đọc transcript+state+RP
  → kiểm kê dữ liệu kèm theo → viết RP → mark-reported → báo user
```

**Nhưng luồng giải quyết tồn tại rất rõ trong RP thật.** Đã đọc `180072`,
`179038`, `180012`, `179962` — cùng một phương pháp lặp lại ở cả bốn. Bảy nguyên
tắc trích được (ghi lại đây để không mất, kèm dẫn chứng):

1. **Đo trực tiếp trên môi trường thật, không suy từ source.**
   179962: *"ưu tiên kiểm tra có mục tiêu trên site và gửi danh sách lệnh/kết quả
   cần nhà cung cấp chạy, thay vì tiếp tục yêu cầu toàn bộ source/database"*.
2. **Xác minh danh tính artifact bằng checksum/ID trước khi tin nó.**
   SHA-256 của `OscCustom.zip`; attachment ID trùng giữa ticket 180012 và 179262;
   `exportTime` + container ID của GTM export.
3. **Phân biệt version local với version đang chạy trên site khách.**
   179962: *"Site đang chạy Catalog Permissions 4.3.3, không phải 4.3.7 như source
   local"* — rồi kết luận điểm đó **không** gây lỗi hiện tại.
4. **Loại trừ nguyên nhân bằng đo, không bằng suy đoán.**
   179962 loại FPC bằng `X-Magento-Cache-Debug: MISS`, `no-store`, cache-buster rỗng.
5. **Diff hai phiên bản để cô lập thay đổi.**
   180072: diff immutable `v67` vs `v68` → chỉ một tag Added, không Modified/Deleted.
6. **Snapshot có mốc thời gian, thừa nhận dữ liệu đổi giữa các snapshot.**
   179962 có cả `2026-08-13` lẫn `2026-08-19`, ghi rõ kết luận cũ đã bị thay.
7. **Không để sự cố môi trường lẫn vào lỗi khách.**
   180012: *"chưa xác minh UI do storefront local đang HTTP 500 từ lỗi quyền ghi
   `generated/code` có trước, không phải lỗi được khách báo"*.

Luồng điều tra đề xuất (chờ user duyệt trước khi viết thành file):

```
tái hiện (hoặc ghi rõ thiếu gì để tái hiện)
  → đo môi trường thật, xác minh version/checksum đang chạy
  → liệt kê giả thuyết → loại từng cái bằng đo, không bằng lập luận
  → sửa → verify (php -l / XML / module:status / manual QA theo flow ticket)
  → regression các flow liên quan → mới trả lời khách
```

**Vì sao quan trọng:** ba block vừa thêm (`Giả thuyết`/`Reproduce`/`Thay đổi`) là
**sản phẩm** của phương pháp điều tra. Bắt điền sản phẩm mà không dạy phương pháp
thì tăng nguy cơ "điền cho có" — bảng giả thuyết bịa trông y hệt bảng giả thuyết
thật và tạo cảm giác đã phân tích trong khi chưa. Thứ tự đúng lẽ ra là tài liệu
hoá phương pháp trước, thêm ô sau.

Nơi định đặt: `.claude/skills/ticket-rp/references/investigation.md`.

---

## 5. Tồn đọng khác

- **Ticket 178622 đang có `report_needs_update: true`** — RP thật sự cũ so với
  ticket. Chưa cập nhật vì nằm ngoài phạm vi việc đang làm. Chạy `/read-tk 178622`.
- **Trạng thái giao tiếp khách chưa có trong RP.** Nhìn 25 RP không biết ngay
  ticket nào đang treo vì khách chưa trả lời. Đề xuất chưa làm: thêm 2 cột
  `Đang chờ` + `Chờ từ` vào bảng `Các vấn đề chính`. User chưa quyết.
- **`rp-auditor` kiểm sai tầng** — kiểm được format, không kiểm được phương pháp.
  Một RP điều tra hời hợt nhưng đủ heading vẫn qua. Chỉ khắc phục được sau khi có
  `investigation.md`.

---

## 6. Bắt đầu lại thế nào

```bash
cd /var/www/html
claude
```

Rồi hỏi user chốt Quyết định 1 và 2 ở mục 3 trước khi làm gì khác.

Muốn xem hệ thống đã đổi gì:

```bash
cd /var/www/html/ticket-support-claude && git log --oneline && git show --stat HEAD
```

Muốn gỡ toàn bộ khỏi `/var/www/html` (chỉ là symlink, xoá không mất dữ liệu):

```bash
rm /var/www/html/CLAUDE.md && rm -rf /var/www/html/.claude
```
