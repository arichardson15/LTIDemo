#!/usr/bin/env bash
set -euo pipefail

sqlcmd=/opt/mssql-tools18/bin/sqlcmd
for variable in REPORTING_DB_DATABASE REPORTING_ADMIN_DB_USERNAME REPORTING_ADMIN_DB_PASSWORD \
    REPORTING_WRITER_DB_USERNAME REPORTING_WRITER_DB_PASSWORD REPORTING_DB_USERNAME REPORTING_DB_PASSWORD
do
    if [[ -z "${!variable:-}" ]]; then
        printf 'Required environment variable %s is missing.\n' "$variable" >&2
        exit 2
    fi
done

if [[ ! "$REPORTING_DB_DATABASE" =~ ^[A-Za-z][A-Za-z0-9_]{0,62}$ ]]; then
    echo "REPORTING_DB_DATABASE must be a simple SQL identifier." >&2
    exit 2
fi

for login in "$REPORTING_ADMIN_DB_USERNAME" "$REPORTING_WRITER_DB_USERNAME" "$REPORTING_DB_USERNAME"; do
    if [[ ! "$login" =~ ^[A-Za-z][A-Za-z0-9_]{0,62}$ ]]; then
        echo "Reporting login names must be simple SQL identifiers." >&2
        exit 2
    fi
done

for secret in "$REPORTING_ADMIN_DB_PASSWORD" "$REPORTING_WRITER_DB_PASSWORD" "$REPORTING_DB_PASSWORD"; do
    if [[ ! "$secret" =~ ^[A-Za-z0-9._-]{24,128}$ ]]; then
        echo "Reporting passwords must contain 24-128 letters, digits, dot, underscore, or hyphen." >&2
        exit 2
    fi
done

for attempt in $(seq 1 60); do
    if "$sqlcmd" -S sqlserver -U sa -C -b -Q "SELECT 1" >/dev/null 2>&1; then
        break
    fi
    if [[ "$attempt" -eq 60 ]]; then
        echo "SQL Server did not become available for provisioning." >&2
        exit 1
    fi
    sleep 2
done

provision_sql="$(mktemp /tmp/reporting-provision.XXXXXX.sql)"
trap 'rm -f "$provision_sql"' EXIT
cat > "$provision_sql" <<SQL
SET NOCOUNT ON;
SET XACT_ABORT ON;

DECLARE @database_name sysname = N'${REPORTING_DB_DATABASE}';
DECLARE @admin_login sysname = N'${REPORTING_ADMIN_DB_USERNAME}';
DECLARE @admin_password nvarchar(128) = N'${REPORTING_ADMIN_DB_PASSWORD}';
DECLARE @writer_login sysname = N'${REPORTING_WRITER_DB_USERNAME}';
DECLARE @writer_password nvarchar(128) = N'${REPORTING_WRITER_DB_PASSWORD}';
DECLARE @reader_login sysname = N'${REPORTING_DB_USERNAME}';
DECLARE @reader_password nvarchar(128) = N'${REPORTING_DB_PASSWORD}';
DECLARE @statement nvarchar(max);

IF DB_ID(@database_name) IS NULL
BEGIN
    SET @statement = N'CREATE DATABASE ' + QUOTENAME(@database_name);
    EXEC sp_executesql @statement;
END;

IF SUSER_ID(@admin_login) IS NULL
BEGIN
    SET @statement = N'CREATE LOGIN ' + QUOTENAME(@admin_login)
        + N' WITH PASSWORD = ' + QUOTENAME(@admin_password, N'''')
        + N', CHECK_POLICY = ON';
    EXEC sp_executesql @statement;
END;

IF SUSER_ID(@writer_login) IS NULL
BEGIN
    SET @statement = N'CREATE LOGIN ' + QUOTENAME(@writer_login)
        + N' WITH PASSWORD = ' + QUOTENAME(@writer_password, N'''')
        + N', CHECK_POLICY = ON';
    EXEC sp_executesql @statement;
END;

IF SUSER_ID(@reader_login) IS NULL
BEGIN
    SET @statement = N'CREATE LOGIN ' + QUOTENAME(@reader_login)
        + N' WITH PASSWORD = ' + QUOTENAME(@reader_password, N'''')
        + N', CHECK_POLICY = ON';
    EXEC sp_executesql @statement;
END;

SET @statement = N'USE ' + QUOTENAME(@database_name) + N';
IF USER_ID(@p_admin) IS NULL
BEGIN
    DECLARE @create_admin nvarchar(max) = N''CREATE USER '' + QUOTENAME(@p_admin) + N'' FOR LOGIN '' + QUOTENAME(@p_admin);
    EXEC sp_executesql @create_admin;
END;
IF USER_ID(@p_writer) IS NULL
BEGIN
    DECLARE @create_writer nvarchar(max) = N''CREATE USER '' + QUOTENAME(@p_writer) + N'' FOR LOGIN '' + QUOTENAME(@p_writer);
    EXEC sp_executesql @create_writer;
END;
IF USER_ID(@p_reader) IS NULL
BEGIN
    DECLARE @create_reader nvarchar(max) = N''CREATE USER '' + QUOTENAME(@p_reader) + N'' FOR LOGIN '' + QUOTENAME(@p_reader);
    EXEC sp_executesql @create_reader;
END;
IF NOT EXISTS (SELECT 1 FROM sys.database_role_members WHERE member_principal_id = USER_ID(@p_admin) AND role_principal_id = DATABASE_PRINCIPAL_ID(N''db_owner''))
    ALTER ROLE db_owner ADD MEMBER ' + QUOTENAME(@admin_login) + N';
GRANT SELECT, INSERT, UPDATE ON SCHEMA::dbo TO ' + QUOTENAME(@writer_login) + N';
GRANT SELECT ON SCHEMA::dbo TO ' + QUOTENAME(@reader_login) + N';
';

EXEC sp_executesql @statement,
    N'@p_admin sysname, @p_writer sysname, @p_reader sysname',
    @p_admin = @admin_login,
    @p_writer = @writer_login,
    @p_reader = @reader_login;
SQL

"$sqlcmd" -S sqlserver -U sa -C -b -i "$provision_sql"
