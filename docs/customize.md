# `customize.php`

> Mọi command trừ `--help` phải chọn site bằng `--site` hoặc
> `--magento-root`. Magento root không được suy ra từ vị trí script.

Source: `bin/customize.php`

## 1. Mục đích

Quản lý nhiều phiên bản Customize module có cùng Magento component name theo
từng ticket mà không phải xóa/copy qua lại trong `app/code`.

Code thật:

```text
ticket-data/customize/<ticket_id>/app/code/<Vendor>/<Module>/
```

Magento nhìn thấy:

```text
app/code/<Vendor>/<Module>
    -> relative symlink tới workspace đang active
```

Script quản lý filesystem state. Nó không tự chạy:

- Magento `bin/magento module:enable` trong site root.
- `setup:upgrade`.
- `setup:di:compile`.
- Cache clean.

Các chat shortcut trong `AGENTS.md` có thể điều phối thêm những bước Magento đó.

Script dùng `setfacl` để web/PHP-FPM user có thể đọc module qua symlink dù
`ticket-data` vẫn giữ mode riêng tư `0700`. User mặc định là `www-data`; có thể
override bằng `SUPPORT_CUSTOMIZE_WEB_USER`. ACL chỉ cấp quyền traverse trên
đường dẫn cha và quyền read/execute cần thiết trong đúng workspace module.
Các thư mục cha được giữ kín với group/other; source module bị bỏ quyền ghi
group/other trước khi cấp ACL.

## 2. Ba khái niệm cần phân biệt

### Active

Một module active khi `app/code/<Vendor>/<Module>` là symlink có target tồn tại.
Mỗi component path chỉ có một target active, nhưng nhiều component khác nhau có
thể active cùng lúc.

### Current/focus

`<data-root>/state/sites/<site>/current.json` ghi module được `adopt`,
`activate` hoặc `focus` gần nhất cho từng site. Chat shortcut
`swap-<ticket_id>` dùng current để biết cần chuyển component nào khi có nhiều
module active.

### Magento enabled

Magento enabled state nằm trong `app/etc/config.php`. Symlink active không đảm
bảo module enabled.

## 3. Luồng đơn giản cho người mới

### Tạo module mới

```bash
php bin/customize.php create 179450 Mageplaza/OscCustom --site=ce249b
```

Kết quả: workspace được tạo nhưng chưa có symlink.

### Activate

```bash
php bin/customize.php activate 179450 Mageplaza/OscCustom --site=ce249b
```

Kết quả: symlink được tạo/chuyển và module trở thành current.

### Kiểm tra

```bash
php bin/customize.php status --site=ce249b
```

### Chuyển sang ticket khác

```bash
php bin/customize.php activate 179451 Mageplaza/OscCustom --site=ce249b
```

Workspace `179450` không bị xóa; chỉ symlink `OscCustom` đổi target.

## 4. Command tổng hợp

| Command | Mục đích | Thay đổi filesystem |
|---|---|---|
| `create` | Tạo/copy workspace mới | Có |
| `adopt` | Move module thật từ `app/code` vào workspace và symlink lại | Có |
| `activate` | Chuyển symlink component sang workspace | Có |
| `deactivate` | Gỡ managed symlink | Có |
| `focus` | Chọn current module, không đổi symlink | Chỉ state |
| `status` | Đọc symlink/current | Không đổi business state; có thể tạo data layout còn thiếu |
| `archive` | Move một Customize ticket vào `customize/done` | Có |

Mọi command hỗ trợ `--data-dir=PATH`.

Module argument phải đúng format:

```text
Vendor/Module
```

Regex yêu cầu Vendor và Module bắt đầu bằng chữ hoa, phần còn lại chỉ gồm chữ
và số. Backslash input được đổi thành slash trước validate.

## 5. `create`

### Cú pháp

```bash
php bin/customize.php create <ticket_id> <Vendor/Module> --site=ce249b
php bin/customize.php create <ticket_id> <Vendor/Module> --depends=Vendor_Base --site=ce249b
php bin/customize.php create <ticket_id> <Vendor/Module> --from=PATH --site=ce249b
```

### Scaffold mode

Không có `--from`, script tạo:

```text
registration.php
etc/module.xml
```

Component name được suy:

```text
Vendor/Module -> Vendor_Module
```

`--depends=Vendor_Base` thêm đúng một entry trong `<sequence>`.

### Copy mode

Có `--from`, script:

1. Resolve source tương đối từ Magento root của site hoặc dùng absolute path.
2. Yêu cầu source là directory thật, không phải symlink.
3. Copy recursive toàn bộ directory.
4. Từ chối nếu gặp symlink ở bất kỳ cấp nào trong source.
5. Nếu lỗi, xóa destination workspace vừa tạo.
6. Cấp ACL cho web user trên workspace và đường dẫn cha cần traverse.

Nếu truyền cả `--from` và `--depends`, nhánh copy được dùng và `--depends` không
được áp dụng vào copied `module.xml`.

### Validation và safety

- Workspace target đã tồn tại: fail, không ghi đè.
- Sau scaffold/copy, phải có `registration.php` và `etc/module.xml`.
- Cả hai file phải chứa expected component string.
- Validation chỉ dùng string search, không parse PHP/XML semantic.
- Thành công ghi metadata status `inactive`.

## 6. `adopt`

### Cú pháp

```bash
php bin/customize.php adopt <ticket_id> <Vendor/Module> --site=ce249b
```

Dùng khi module hiện tại vẫn là directory thật:

```text
app/code/Vendor/Module
```

Luồng:

1. Từ chối nếu source là symlink.
2. Yêu cầu source directory tồn tại.
3. Validate component identity.
4. Yêu cầu workspace target chưa tồn tại.
5. `rename()` directory thật vào workspace.
6. Tạo relative symlink tại vị trí cũ.
7. Trước khi tạo symlink, cấp ACL cho web user; nếu lỗi, rename module về
   `app/code`.
8. Ghi metadata `active`.
9. Ghi `current.json`.

Nếu tạo symlink lỗi, script rename workspace về `app/code`. Nếu rollback cũng
lỗi, error chỉ rõ module đang nằm ở workspace nào.

Metadata write xảy ra sau move/symlink. Nếu metadata write lỗi, filesystem có
thể đã chuyển thành công nhưng command trả exit `1`; cần chạy `status` và
`activate` lại để đồng bộ state.

## 7. `activate`

### Cú pháp

```bash
php bin/customize.php activate <ticket_id> <Vendor/Module> --site=ce249b
```

Luồng:

1. Yêu cầu workspace tồn tại và identity hợp lệ.
2. Cấp ACL cho web user trước khi thay đổi symlink. Nếu lỗi, symlink hiện tại
   được giữ nguyên.
3. Kiểm tra `app/code/Vendor/Module`.
4. Nếu đã trỏ đúng workspace:
   - Không đổi symlink.
   - Refresh metadata `active`.
   - Set current.
   - Trả `already_active`.
5. Nếu đang là symlink khác:
   - Lưu raw `readlink()`.
   - Unlink symlink cũ.
   - Tạo relative symlink mới.
   - Mark old workspace inactive nếu target cũ thuộc managed root.
6. Nếu là file/directory thật: fail, không ghi đè.
7. Ghi metadata active và current.

Nếu tạo symlink mới lỗi, script thử tạo lại symlink cũ từ raw target. Restore
dùng suppress error và hiện chưa verify thành công; sau error cần kiểm tra
`readlink`/`realpath`.

`activate` có thể thay một symlink cũ ở đúng component path ngay cả khi symlink
đó không trỏ vào `ticket-data/customize`. `deactivate` thì nghiêm ngặt hơn và
chỉ gỡ managed symlink. Đây là điểm cần cân nhắc nếu project có symlink do hệ
thống khác quản lý.

## 8. `deactivate`

```bash
php bin/customize.php deactivate <Vendor/Module> --site=ce249b
```

Safety:

- Target path phải là symlink.
- `realpath` phải tồn tại.
- Target phải nằm trong `ticket-data/customize`.
- File/directory thật bị từ chối.
- External symlink bị từ chối.

Thành công:

- Unlink symlink.
- Mark workspace metadata inactive.
- Xóa `current.json` nếu current chính là module/workspace đó.
- Không xóa workspace source.

## 9. `focus`

```bash
php bin/customize.php focus <Vendor/Module> --site=ce249b
```

Không đổi symlink. Nó chỉ:

1. Yêu cầu component đang là symlink active.
2. Yêu cầu target thuộc một numeric ticket workspace.
3. Ghi target làm current.

Dùng trước shortcut `swap` khi có nhiều component active và cần chọn component
nào là ngữ cảnh hiện tại.

## 10. `status`

```bash
php bin/customize.php status --site=ce249b
php bin/customize.php status Mageplaza/OscCustom --site=ce249b
```

Không có module argument:

- Glob `app/code/*/*`.
- Chỉ liệt kê các path là symlink.
- Resolve target và ticket ID nếu target nằm trong Customize root.

Có module argument:

- Trả entry `active=false` nếu path không phải symlink.

Output:

```json
{
  "customize_root": "/absolute/path/ticket-data/customize",
  "current": {
    "ticket_id": 179262,
    "module": "Mageplaza/OscCustom",
    "workspace": "/absolute/path",
    "updated_at": "YYYY-MM-DD HH:mm",
    "active": true
  },
  "active_modules": [],
  "count": 2
}
```

`count` đếm symlink có target resolve được, kể cả symlink không thuộc managed
Customize root. Với external target, `ticket_id` là `null`.

Current có `active=false` nếu state file còn nhưng app/code symlink không còn
trỏ đúng workspace.

Trước dispatch, `customizeMain()` luôn gọi `ensureSupportDataLayout()`. Vì vậy
`status` có thể tạo các thư mục data/`done` còn thiếu dù không đổi
metadata/symlink.

## 11. `archive`

```bash
php bin/customize.php archive <ticket_id> --site=ce249b
```

Move:

```text
ticket-data/customize/<id>
    -> ticket-data/customize/done/<id>
```

Điều kiện:

- Source là directory thật.
- Không có symlink nào trong `app/code/*/*` trỏ vào ticket root.
- Destination chưa tồn tại.

Command này không hỏi Freshdesk và chỉ archive Customize data. Muốn archive
đồng bộ PDF/RP/cache/Customize dựa trên Closed status, dùng
`clean-ticket.php`.

## 12. Workspace state

### `metadata.json`

```json
{
  "ticket_id": 179262,
  "created_at": "YYYY-MM-DD HH:mm",
  "updated_at": "YYYY-MM-DD HH:mm",
  "modules": {
    "Mageplaza/OscCustom": {
      "module": "Mageplaza_OscCustom",
      "workspace": "/absolute/path",
      "status": "active",
      "updated_at": "YYYY-MM-DD HH:mm"
    }
  }
}
```

Một ticket có thể chứa nhiều modules. `artifacts/` được tạo khi metadata update.

### `current.json`

```json
{
  "ticket_id": 179262,
  "module": "Mageplaza/OscCustom",
  "workspace": "/absolute/path",
  "updated_at": "YYYY-MM-DD HH:mm"
}
```

`readCurrentCustomizeWorkspace()` thêm field runtime `active`; field này không
được lưu trong file.

Metadata/current timestamps dùng `date()` theo timezone PHP process, không dùng
`SUPPORT_TIMEZONE`.

## 13. Symlink implementation

`createCustomizeSymlink()` tạo relative target.

Ví dụ:

```text
app/code/Mageplaza/OscCustom
 -> ../../../ticket-data/customize/179262/app/code/Mageplaza/OscCustom
```

`customizeRelativePath()`:

1. Resolve absolute real paths.
2. Bỏ các path segments chung.
3. Thêm `..` cho phần còn lại của source parent.
4. Nối phần target khác biệt.

Relative symlink giúp project/data root di chuyển cùng nhau mà link không phụ
thuộc absolute project path. Metadata vẫn lưu absolute path.

## 14. Atomicity và rollback

| Thao tác | Cơ chế |
|---|---|
| Create copy lỗi | Xóa destination workspace vừa tạo |
| Adopt symlink lỗi | Rename workspace về app/code |
| Activate symlink lỗi | Thử restore raw previous link |
| Metadata/current write | Temp file + rename |
| Archive | Một `rename`, không có destination overwrite |

Không có process lock trong `customize.php`. Hai create/activate đồng thời có
thể race giữa check và mutation. Không chạy song song trên cùng component.

`removeCustomizeDirectory()` là recursive delete nhưng chỉ được gọi để cleanup
destination mới trong failed `create`. Khi sửa flow, không truyền workspace đã
có hoặc path không được xác định chắc chắn vào hàm này.

## 15. Bản đồ hàm

### Entry/parse

| Hàm | Trách nhiệm |
|---|---|
| `customizeMain()` | Dispatch command, catch Throwable, exit code |
| `parseCustomizeArguments()` | Parse command/options/positionals |
| `requireCustomizeOptionValue()` | Validate option không rỗng |
| `parseCustomizeTicketId()` | Numeric positive ID |
| `normalizeCustomizeModule()` | Normalize/validate Vendor/Module |
| `printCustomizeHelp()` | Help |

### Command handlers

| Hàm | Trách nhiệm |
|---|---|
| `createCustomizeWorkspace()` | Scaffold/copy workspace |
| `adoptCustomizeWorkspace()` | Move real app/code module vào workspace |
| `activateCustomizeWorkspace()` | Switch symlink + state |
| `deactivateCustomizeWorkspace()` | Gỡ managed symlink |
| `focusCustomizeWorkspace()` | Set current |
| `showCustomizeStatus()` | Scan symlinks/current |
| `archiveCustomizeWorkspace()` | Move ticket workspace vào done |

### Path/filesystem/module

| Hàm | Trách nhiệm |
|---|---|
| `customizeWorkspaceModulePath()` | Build workspace module path |
| `customizeAppCodeModulePath()` | Build app/code module path |
| `assertCustomizeWorkspaceAvailable()` | No-overwrite guard |
| `ensureCustomizeDirectory()` | mkdir mode `0700` |
| `resolveCustomizeSourcePath()` | Resolve/validate copy source |
| `scaffoldCustomizeModule()` | Tạo registration/module.xml |
| `writeCustomizeFile()` | Locked file write |
| `copyCustomizeDirectory()` | Recursive copy, reject links |
| `removeCustomizeDirectory()` | Cleanup recursive directory |
| `validateCustomizeModuleIdentity()` | Kiểm tra component string |
| `createCustomizeSymlink()` | Relative symlink |
| `customizeRelativePath()` | Tính relative target |

### Metadata/current

| Hàm | Trách nhiệm |
|---|---|
| `updateCustomizeMetadata()` | Upsert module state |
| `setCurrentCustomizeWorkspace()` | Ghi current |
| `readCurrentCustomizeWorkspace()` | Đọc/validate/recompute active |
| `clearCurrentCustomizeWorkspace()` | Xóa current nếu match |
| `writeCustomizeJsonFile()` | Atomic JSON write |
| `markPreviousCustomizeTargetInactive()` | Resolve raw old link |
| `markCustomizeTargetInactive()` | Derive ticket/module và update metadata |
| `customizeTicketIdFromTarget()` | Parse numeric ticket từ managed target |
| `pathIsInside()` | Boundary-aware root containment |
| `assertCustomizeTicketInactive()` | Guard archive |
| `outputCustomizeJson()` | JSON STDOUT |

## 16. JSON output và errors

Mỗi command thành công trả JSON với `result` hoặc status summary. Error:

```text
Error: <message>
```

được ghi STDERR, exit code `1`.

Không parse human text để lấy state nếu có JSON field tương ứng.

## 17. Chat shortcut liên quan

`AGENTS.md` định nghĩa:

- `create-custom-<ticket_id>-<ModuleName>`.
- `swap-<ticket_id>`.

Đây không phải command được `parseCustomizeArguments()` nhận. Codex chuyển
shortcut thành một chuỗi command `create`, `activate`, `focus`, Magento
`module:status/module:enable` và cache clean.

Khi sửa CLI output/semantics, phải kiểm tra shortcut instructions.

## 18. Hướng dẫn mở rộng

### Thêm command mới

1. Thêm parse rule trong `parseCustomizeArguments()`.
2. Thêm branch trong `match` của `customizeMain()`.
3. Viết handler trả `int`.
4. Giữ JSON STDOUT/error STDERR.
5. Cập nhật help, README, AGENTS nếu có shortcut.

### Hỗ trợ nhiều dependencies

Hiện `--depends` chỉ nhận một component. Nên đổi parser sang repeatable option
hoặc comma-separated có validation, sau đó render nhiều `<module>` entries.
Phải giữ single-value syntax cũ.

### Thêm lock

Lock nên theo component path cho activate/deactivate và theo ticket/module cho
create/adopt. Lock phải bao phủ check + mutation + metadata, không chỉ symlink.

### Làm metadata portable

Có thể lưu relative path thay absolute. Cần migration/read compatibility cho
metadata cũ.

### Quản lý Magento enabled trong CLI

Hiện cố ý tách filesystem manager khỏi Magento lifecycle. Nếu đưa
`module:enable/cache` vào script, cần transaction/rollback rõ và không làm
`status` read-only bị bootstrap Magento ngoài ý muốn.

## 19. Checklist kiểm tra thủ công

```bash
php -l bin/customize.php
php bin/customize.php --help
php bin/customize.php status --site=ce249b
```

Với một workspace test hợp lệ:

1. `create` tạo đúng registration/module.xml.
2. Create lần hai fail, source cũ không đổi.
3. `activate` tạo relative symlink đúng.
4. Activate ticket khác giữ workspace cũ.
5. `focus` chỉ đổi current.
6. `deactivate` gỡ link nhưng giữ source.
7. External symlink/real directory không bị deactivate.
8. Active ticket không archive được.
9. Sau mỗi mutation, kiểm tra:

```bash
readlink app/code/<Vendor>/<Module>
realpath app/code/<Vendor>/<Module>
php bin/customize.php status <Vendor/Module> --site=ce249b
(cd /var/www/html/ce249b && php bin/magento module:status <Vendor_Module>)
```

Không dùng recursive delete trên app/code symlink.

## 20. Điểm cần thận trọng khi bảo trì

- Không có lock/concurrency control.
- Activate có thể thay external symlink ở cùng component path.
- Restore old symlink khi activate lỗi chưa verify kết quả.
- Metadata update sau filesystem mutation có thể lỗi và để state lệch.
- Identity validation chỉ là string containment.
- `--from` làm `--depends` bị bỏ qua.
- Parser nhận `--from`/`--depends` cho mọi command; ngoài `create` các option
  này hiện bị bỏ qua thay vì báo lỗi.
- `status count` gồm cả external symlink có real target.
- Archive không tự sửa stale `current.json` nếu symlink bị thay đổi bằng tay.
