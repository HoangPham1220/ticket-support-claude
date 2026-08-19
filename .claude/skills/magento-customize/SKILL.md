---
name: magento-customize
description: Quản lý module Magento Customize tách riêng theo từng ticket — tạo workspace, adopt module có sẵn, chuyển symlink active giữa các ticket, kiểm tra trạng thái. Dùng khi user gõ create-custom-<ticket>-<Module>, swap-<ticket>, hoặc yêu cầu tạo/đổi module customize cho ticket.
---

# Magento Customize theo ticket

Mỗi ticket có workspace riêng chứa **module thật**. `app/code` chỉ chứa
**symlink** trỏ tới workspace đang active.

```
/var/www/html/ce249b/ticket-data/customize/<ticket_id>/app/code/<Vendor>/<Module>/   ← module thật
<magento_root>/app/code/<Vendor>/<Module>                       ← symlink
```

## Nguyên tắc bất biến

1. Không đặt nhiều bản cùng component name trực tiếp trong `app/code`.
2. Trong một Magento instance chỉ active **một** workspace cho mỗi component
   name. Cần chạy nhiều bản cùng lúc → dùng Magento environment hoặc Git
   worktree riêng.
3. **Không đổi component name/namespace theo ticket ID.**
4. Đóng gói gửi khách: lấy thư mục thật từ workspace, **không đóng gói symlink**.
5. Gỡ symlink bằng `customize.php deactivate`, **không** dùng `rm -rf` trên
   đường dẫn symlink.
6. Không ghi đè workspace đã tồn tại, không ghi đè file/thư mục thật trong
   `app/code`.
7. Mọi lệnh `customize.php` luôn kèm `--site=<alias>`.

## CLI

```bash
php /var/www/html/ticket-support-claude/bin/customize.php status [Vendor/Module] --site=ALIAS
php /var/www/html/ticket-support-claude/bin/customize.php create <ticket_id> <Vendor/Module> --site=ALIAS [--from=PATH] [--depends=Vendor_Module]
php /var/www/html/ticket-support-claude/bin/customize.php adopt <ticket_id> <Vendor/Module> --site=ALIAS
php /var/www/html/ticket-support-claude/bin/customize.php activate <ticket_id> <Vendor/Module> --site=ALIAS
php /var/www/html/ticket-support-claude/bin/customize.php deactivate <Vendor/Module> --site=ALIAS
php /var/www/html/ticket-support-claude/bin/customize.php focus <Vendor/Module> --site=ALIAS
php /var/www/html/ticket-support-claude/bin/customize.php archive <ticket_id> --site=ALIAS
```

`adopt`, `activate`, `focus` ghi module đó thành `current` của site. Shortcut
`swap` dựa vào `current` để biết module nào cần chuyển.

State: `/var/www/html/ce249b/ticket-data/state/sites/<site>/current.json`.

## Shortcut `create-custom-<ticket_id>-<ModuleName>`

Chỉ nhận lệnh khớp chính xác
`^create-custom-([1-9][0-9]*)-([A-Z][A-Za-z0-9]*Custom)$`.
Ví dụ `create-custom-179262-OscCustom` → ticket `179262`, module
`Mageplaza/OscCustom`, component `Mageplaza_OscCustom`.

Vendor mặc định là `Mageplaza`. **Không tự thêm dependency** chỉ từ tên
shortcut; cần dependency thì dùng `customize.php create` đầy đủ với
`--depends=Vendor_Module`.

1. Kiểm tra
   `/var/www/html/ce249b/ticket-data/customize/<ticket_id>/app/code/Mageplaza/<ModuleName>/`.
2. Chưa có → `php /var/www/html/ticket-support-claude/bin/customize.php create <ticket_id> Mageplaza/<ModuleName> --site=ALIAS`.
3. Đã có → dùng lại nguyên trạng. Không tạo lại, không ghi đè, không copy source
   từ ticket khác.
4. `php /var/www/html/ticket-support-claude/bin/customize.php activate <ticket_id> Mageplaza/<ModuleName> --site=ALIAS`.
   Cùng component name đang active ở ticket khác thì `activate` tự chuyển symlink
   và giữ nguyên workspace ticket cũ.
5. Nếu `app/code/Mageplaza/<ModuleName>` là **thư mục thật** thay vì symlink →
   dừng và báo rõ. Không tự adopt, không ghi đè: chưa xác định thư mục đó thuộc
   ticket nào.
6. Kiểm tra trạng thái Magento. Module disabled → enable. Đã enabled → giữ
   nguyên.
7. Clean Magento config cache. **Không** tự xoá generated code, **không** tự chạy
   `setup:di:compile` — chỉ làm thêm khi thay đổi thực tế yêu cầu.
8. Xác minh cuối và báo lại (xem mục dưới).

## Shortcut `swap-<ticket_id>`

Chỉ nhận lệnh khớp chính xác `^swap-([1-9][0-9]*)$`. Mục tiêu: chuyển module
đang active sang workspace của **cùng module** thuộc ticket đích.

1. `php /var/www/html/ticket-support-claude/bin/customize.php status --site=ALIAS`, đọc trường `current`.
2. `current` hợp lệ và còn active → dùng module/ticket đó làm source.
3. Chưa có `current` nhưng chỉ có đúng một symlink managed active → dùng module
   đó và đặt làm current bằng
   `php /var/www/html/ticket-support-claude/bin/customize.php focus <Vendor/Module> --site=ALIAS`.
4. Không có module managed nào active → dừng, báo user dùng
   `create-custom-<ticket_id>-<ModuleName>` trước.
5. Chưa có `current` và có **nhiều** module managed active → dừng, liệt kê và
   yêu cầu user chọn bằng `focus`. **Không tự suy đoán.**
6. Giữ nguyên `Vendor/ModuleName` của current. Source `Mageplaza/OscCustom` của
   ticket `179262` + `swap-179281` → target
   `/var/www/html/ce249b/ticket-data/customize/179281/app/code/Mageplaza/OscCustom/`.
7. Ticket đích trùng ticket đang active → không tạo/chuyển gì, chỉ xác minh và
   báo `already active`.
8. Workspace target chưa có → tạo **skeleton mới**, không copy code từ ticket
   source, không tự thêm dependency. Cần kế thừa thì user phải yêu cầu rõ
   `--from` hoặc `--depends`.
9. Workspace target đã có → dùng lại nguyên trạng.
10. `activate` thẳng workspace target, **không deactivate source trước**.
    `activate` chịu trách nhiệm chuyển symlink và rollback về source nếu tạo
    symlink target lỗi.
11. Workspace source luôn giữ nguyên. Không archive, xoá hay sửa source chỉ vì
    swap.
12. Enable module nếu đang disabled, rồi clean config cache.

## Xác minh cuối (cả hai shortcut)

```bash
php /var/www/html/ticket-support-claude/bin/customize.php status <Vendor/Module> --site=ALIAS
php /var/www/html/<site_alias>/bin/magento module:status <Vendor_Module>
```

Báo lại tối thiểu:

- Workspace được tạo mới hay dùng lại.
- Symlink hiện đang trỏ tới đâu.
- Trạng thái Magento của module.
- Workspace ticket trước đó có được giữ nguyên hay không (với `swap`: source
  ticket và target ticket).

## RP

RP của ticket đã tồn tại → cập nhật `Context kỹ thuật` / handoff với workspace
và trạng thái active. **Không tạo RP mới** chỉ vì chạy shortcut này.
