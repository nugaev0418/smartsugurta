#!/bin/sh
# Loyiha migratsiyalari + bo'sh bazada yetishmaydigan kutubxona jadvallari (RBAC, menu, queue).
set -e
cd /app

php yii migrate --interactive=0
php yii migrate --migrationPath=@yii/rbac/migrations --interactive=0
php yii migrate --migrationPath=@mdm/admin/migrations --interactive=0

# Mavjud bazalarda `queue` jadvali migratsiya yozuvisiz yaratilgan — bor bo'lsa tegilmaydi.
if ! php docker/has-table.php queue; then
    php yii migrate --migrationPath= --migrationNamespaces='yii\queue\db\migrations' --interactive=0
fi
