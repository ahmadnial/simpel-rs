-- Jalankan di SQL Server 192.168.10.8 sebagai DBA, melalui SSMS.
-- Isi ketiga password yang berbeda sebelum eksekusi. Simpan di password vault.
-- Jangan commit salinan yang sudah berisi password.
USE [master];
SET NOCOUNT ON;

DECLARE @LoginPassword nvarchar(128) = N'GANTI_PASSWORD_LOGIN';
DECLARE @MasterKeyPassword nvarchar(128) = N'GANTI_PASSWORD_MASTER_KEY';
DECLARE @PrivateKeyPassword nvarchar(128) = N'GANTI_PASSWORD_PRIVATE_KEY';

IF DB_ID(N'sivera') IS NULL
    THROW 50001, 'Database sivera tidak ditemukan.', 1;

IF @LoginPassword LIKE N'GANTI_%' OR @MasterKeyPassword LIKE N'GANTI_%'
    OR @PrivateKeyPassword LIKE N'GANTI_%'
    OR LEN(@LoginPassword) < 20 OR LEN(@MasterKeyPassword) < 20 OR LEN(@PrivateKeyPassword) < 20
    OR @LoginPassword = @MasterKeyPassword OR @LoginPassword = @PrivateKeyPassword
    OR @MasterKeyPassword = @PrivateKeyPassword
    THROW 50002, 'Isi tiga password unik dengan panjang minimal 20 karakter.', 1;

IF SUSER_ID(N'simpel_rs_backup') IS NOT NULL
    THROW 50003, 'Login sudah ada. DBA perlu memeriksa akun tanpa mereset password.', 1;

IF EXISTS (SELECT 1 FROM sys.certificates WHERE name = N'SimpelRsBackupEncryption')
    THROW 50004, 'Sertifikat sudah ada. Pertahankan sertifikat lama untuk pemulihan.', 1;

DECLARE @Statement nvarchar(max);

IF NOT EXISTS (SELECT 1 FROM sys.symmetric_keys WHERE name = N'##MS_DatabaseMasterKey##')
BEGIN
    SET @Statement = N'CREATE MASTER KEY ENCRYPTION BY PASSWORD = ' + QUOTENAME(@MasterKeyPassword, N'''') + N';';
    EXEC sys.sp_executesql @Statement;
END;

CREATE CERTIFICATE [SimpelRsBackupEncryption]
    WITH SUBJECT = 'SIMPEL-RS encrypted database backup',
    EXPIRY_DATE = '20361231';

-- Export certificate dan private key yang dilindungi password pada server SQL.
-- Salin keduanya ke penyimpanan pemulihan terpisah sebelum menjalankan backup.
SET @Statement = N'BACKUP CERTIFICATE [SimpelRsBackupEncryption]
    TO FILE = ''/var/opt/mssql/data/SimpelRsBackupEncryption.cer''
    WITH PRIVATE KEY (FILE = ''/var/opt/mssql/data/SimpelRsBackupEncryption.pvk'',
    ENCRYPTION BY PASSWORD = ' + QUOTENAME(@PrivateKeyPassword, N'''') + N');';
EXEC sys.sp_executesql @Statement;

SET @Statement = N'CREATE LOGIN [simpel_rs_backup] WITH PASSWORD = '
    + QUOTENAME(@LoginPassword, N'''')
    + N', CHECK_POLICY = ON, CHECK_EXPIRATION = OFF, DEFAULT_DATABASE = [sivera];';
EXEC sys.sp_executesql @Statement;

CREATE USER [simpel_rs_backup] FOR LOGIN [simpel_rs_backup];
GRANT VIEW DEFINITION ON CERTIFICATE::[SimpelRsBackupEncryption] TO [simpel_rs_backup];
-- SQL Server mensyaratkan CREATE DATABASE untuk RESTORE VERIFYONLY.
GRANT CREATE DATABASE TO [simpel_rs_backup];

USE [sivera];
CREATE USER [simpel_rs_backup] FOR LOGIN [simpel_rs_backup];
ALTER ROLE [db_backupoperator] ADD MEMBER [simpel_rs_backup];

SELECT N'simpel_rs_backup' AS backup_login,
       N'SimpelRsBackupEncryption' AS backup_certificate;
