---
description: Xem module Customize và ticket đang active trên một site
argument-hint: "[Vendor/Module] [--site=alias]"
allowed-tools: Bash(php /var/www/html/ticket-support-claude/bin/customize.php status:*)
---

Chạy `php /var/www/html/ticket-support-claude/bin/customize.php status $ARGUMENTS` và trình bày gọn: module nào đang
active, trỏ tới ticket nào, `current` là gì, có symlink nào lạ hoặc thư mục thật
chiếm chỗ component name không.
