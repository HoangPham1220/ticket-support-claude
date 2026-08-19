---
description: Tính KPI tháng cho steve hoặc tony (magento, shopify hoặc tổng)
argument-hint: "<magento|shopify|total> <month> <steve|tony>"
allowed-tools: Bash(php /var/www/html/ticket-support-claude/bin/kpi-magento.php:*), Bash(php /var/www/html/ticket-support-claude/bin/kpi-shopify.php:*), Bash(php /var/www/html/ticket-support-claude/bin/kpi-total.php:*), Read, Write, Edit, Glob
---

Tính KPI theo skill `ticket-kpi`. Tham số: `$ARGUMENTS`

- `magento <month> <agent>` → `php /var/www/html/ticket-support-claude/bin/kpi-magento.php`
- `shopify <month> <agent>` → `php /var/www/html/ticket-support-claude/bin/kpi-shopify.php`
- `total <month> <agent>` → `php /var/www/html/ticket-support-claude/bin/kpi-total.php`, chỉ in tổng hợp, không in
  bảng chi tiết.

Thiếu nền tảng thì mặc định `total`. Trước khi báo kết quả, đối chiếu số dòng
CSV và bảo đảm không lẫn ticket của Rocket Agent khác.
