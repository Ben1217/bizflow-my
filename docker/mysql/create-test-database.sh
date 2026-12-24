#!/bin/sh
# Runs once, when the MySQL volume is first created.
# Tests need their own database because RefreshDatabase wipes the one it uses.
set -eu

mysql -uroot -p"$MYSQL_ROOT_PASSWORD" <<SQL
CREATE DATABASE IF NOT EXISTS invoicedesk_test;
GRANT ALL PRIVILEGES ON invoicedesk_test.* TO '$MYSQL_USER'@'%';
SQL
