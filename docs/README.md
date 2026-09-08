# Tài liệu kỹ thuật Support CLI (bản Claude)

Tool root: `/var/www/html/ticket-support-claude`. Ba root không được đồng nhất
với nhau:

| Root | Mục đích | Resolver |
|---|---|---|
| Tool root | CLI, config, docs, CLAUDE.md, .claude/ | Vị trí repository |
| Data root | PDF, RP, cache, KPI, Customize | `--data-dir`, env hoặc local config |
| Magento root | `app/code`, `app/etc`, `bin/magento` | `--site` hoặc `--magento-root` |

## Tài liệu theo CLI

| Script | Mục đích | Tài liệu |
|---|---|---|
| `read-ticket.php` | Đồng bộ một ticket và conversations | [read-ticket.md](read-ticket.md) |
| `read-all-open.php` | Đồng bộ snapshot ticket Open | [read-all-open.md](read-all-open.md) |
| `clean-ticket.php` | Archive data ticket Closed | [clean-ticket.md](clean-ticket.md) |
| `customize.php` | Quản lý workspace và symlink theo site | [customize.md](customize.md) |
| `kpi-magento.php` / `kpi-shopify.php` / `kpi-total.php` | Tính KPI theo tháng | skill `ticket-kpi` |
| `shift.php` | Snapshot lịch trực 3 tháng và tính điểm ca | [shift.md](shift.md) |
| `kpi-site.php` | Dựng trang KPI tĩnh nhiều tháng | [kpi-site.md](kpi-site.md) |

## Lớp Claude

| Thành phần | Đường dẫn | Vai trò |
|---|---|---|
| Luật thường trực | `CLAUDE.md` | Ba root, luật bất biến, bảng tra skill |
| Skill | `.claude/skills/<name>/SKILL.md` | Quy trình chi tiết, nạp theo nhu cầu |
| Reference | `.claude/skills/*/references/*.md` | Format RP, luật evidence, luật KPI |
| Slash command | `.claude/commands/*.md` | Điểm vào có `allowed-tools` giới hạn |
| Subagent | `.claude/agents/*.md` | `ticket-analyst`, `rp-auditor` |
| Guard | `.claude/settings.json` + `.claude/hooks/guard.sh` | Chặn ở tầng harness |

## Resolver

`config/paths.php` cung cấp:

- `supportToolRoot()`
- `supportLocalConfig()`
- `resolveSupportDataDir()` và `supportDataPaths()`
- `supportDefaultApiKeyFile()`
- `supportConfiguredSites()` và `resolveSupportSite()`
- `supportSiteStateFile()`

Data precedence: `--data-dir` → `SUPPORT_DATA_DIR` → `config/local.php:data_dir`
→ `<tool-root>/data`. Thư mục con gồm `pdf`, `rp`, `tickets`, `customize`,
`kpi`, `shift`, `state`.

Magento precedence: `--magento-root` / `SUPPORT_MAGENTO_ROOT` → `--site` /
`SUPPORT_SITE` → `config/local.php:default_site`.

Magento root bị từ chối nếu thiếu `app/code`, `app/etc` hoặc `bin/magento`.

## State multi-site

`current` lưu tại `<data-root>/state/sites/<site>/current.json`. File cũ
`<data-root>/customize/current.json` chỉ được đọc cho default site để tương
thích. `clean-ticket` quét tất cả site trong registry trước khi archive
Customize.

## Validation

```bash
for f in config/paths.php bin/*.php; do php -l "$f"; done
php bin/customize.php status --site=ce249b
php bin/read-ticket.php --help
```

Với module Magento, chạy lifecycle command trong đúng Magento root:

```bash
php /var/www/html/ce249b/bin/magento module:status Vendor_Module
```

Không commit `.freshdesk_api_key`, `config/local.php`, raw ticket cache hoặc
symlink `ticket-data`.
