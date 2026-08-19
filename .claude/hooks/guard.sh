#!/bin/bash
# PreToolUse guard cho Bash.
#
# Chặn hai nhóm hành vi mà permission rule của Claude Code không diễn tả được
# vì chúng nằm bên trong chuỗi command:
#   1. Đọc/in nội dung file Freshdesk API key ra hội thoại.
#   2. Ghi đè hoặc xoá hệ thống Codex cũ tại /var/www/html/ticket-support.
#
# Exit 0 = cho chạy. Exit 2 = chặn, stderr được trả về cho Claude.

set -uo pipefail

payload=$(cat)

# Lấy .tool_input.command; không có jq thì fallback về grep thô trên payload.
if command -v jq >/dev/null 2>&1; then
    command_text=$(printf '%s' "$payload" | jq -r '.tool_input.command // ""')
else
    command_text=$payload
fi

[ -z "$command_text" ] && exit 0

deny() {
    printf 'Guard chặn lệnh này: %s\n' "$1" >&2
    exit 2
}

# 1. Không đọc API key vào hội thoại. Script PHP tự đọc file, Claude thì không.
if printf '%s' "$command_text" | grep -Eq \
    '(cat|less|more|head|tail|bat|xxd|od|strings|awk|sed|cut|grep|cp|base64|xargs)[^|;&]*\.freshdesk_api_key'; then
    deny 'không đọc/in nội dung .freshdesk_api_key. Các script php bin/*.php tự đọc file key; nếu key thiếu hãy hướng dẫn user tạo từ .freshdesk_api_key.example rồi chmod 600.'
fi

if printf '%s' "$command_text" | grep -Eq 'FRESHDESK_API_KEY=|--api-key='; then
    deny 'không truyền API key trực tiếp trên command line. Dùng file key qua --key-file= hoặc FRESHDESK_API_KEY_FILE.'
fi

# 2. Hệ thống Codex cũ là read-only.
#
# Boundary (/|khoảng trắng|hết chuỗi) để bắt cả `rm -rf /var/www/html/ticket-support`
# không có dấu / cuối, đồng thời KHÔNG khớp nhầm /var/www/html/ticket-support-claude
# (sau "ticket-support" là "-", không phải boundary).
old_root='/var/www/html/ticket-support'
b="(/|[[:space:]]|\$)"

if printf '%s' "$command_text" | grep -Eq \
    "((rm|mv|tee|truncate|chmod|chown|rmdir|shred)[^|;&]*${old_root}${b}|>>?[[:space:]]*${old_root}/|sed -i[^|;&]*${old_root}${b}|cp[^|;&]*[[:space:]]${old_root}${b}[^[:space:]]*[[:space:]]*\$)"; then
    deny "hệ thống Codex cũ tại ${old_root} là read-only. Đọc để tham chiếu thì được, ghi/xoá/sửa thì không."
fi

exit 0
