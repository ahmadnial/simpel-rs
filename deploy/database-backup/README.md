# Backup database SIMPEL-RS

Backup native SQL Server untuk `sivera`. Timer memeriksa jadwal setiap menit,
menjalankan backup harian pertama setelah pukul 01.00 Asia/Jakarta (WIB), termasuk
catch-up setelah VM menyala. Kegagalan dicoba ulang tiga kali dengan jeda minimal
15 menit. Backup manual masuk antrean yang sama.

## 1. Persiapan server database dan penyimpanan

DBA membuat folder privat khusus SIMPEL-RS pada server SQL Server terpisah.
Contoh path Windows `D:\SQLBackups\SIMPEL-RS` atau Linux `/var/opt/mssql/backup/simpel-rs`.
SQL Server service account perlu membaca dan menulis folder tersebut. Bagikan
folder ke VM melalui SMB/NFS dengan autentikasi, lalu mount pada
`/mnt/simpel-rs-db-backup`. Akun service `simpel-backup` harus dapat membaca,
menulis, rename, dan menghapus file di mount. Uji kapasitas dan akses terlebih
dahulu. Mount harus menunjuk ke direktori yang sama dengan path SQL Server.
Gunakan mount persisten dan proteksi trafik jaringan serta enkripsi volume.

DBA membuat login khusus `simpel_rs_backup` dengan akses BACKUP DATABASE pada
`sivera` (misalnya role `db_backupoperator`). SQL Server juga mensyaratkan
izin CREATE DATABASE untuk RESTORE VERIFYONLY; DBA perlu menyediakan izin
verifikasi tersebut pada akun khusus (user di master) atau prosedur verifikasi
terbatas yang disetujui DBA. Implementasi ini menjalankan VERIFYONLY langsung.
Jangan memakai login aplikasi, sa, db_owner, atau sysadmin. Lindungi login
backup karena izin verifikasi juga dapat memungkinkan pembuatan database.
Rujukan [izin backup](https://learn.microsoft.com/en-us/sql/t-sql/statements/backup-transact-sql)
dan [izin validasi](https://learn.microsoft.com/en-us/sql/t-sql/statements/restore-statements-verifyonly-transact-sql).
COPY_ONLY mempertahankan differential base backup yang sudah dikelola DBA.

Backup wajib memakai enkripsi native AES-256 SQL Server. DBA menjalankan
[query provisioning](provision-backup.sql) dengan password yang dibuat sendiri
untuk menyiapkan login, sertifikat, dan ekspor private key. Simpan sertifikat
beserta private key terenkripsi dan password pemulihan di lokasi terpisah yang
aman. Isi BACKUP_ENCRYPTION_CERTIFICATE=SimpelRsBackupEncryption.
BACKUP_COMPRESSION=0 dapat dipakai jika edisi SQL Server tidak mendukung kompresi.

Sertifikat enkripsi backup berbeda dari sertifikat TLS koneksi SQL Server.
Jika TLS menggunakan sertifikat internal, DBA dapat memberikan sertifikat
publik server yang sudah diverifikasi melalui jalur terpisah. Pasang file
read-only milik root di `/etc/simpel-rs-backup/sqlserver-tls.pem`, lalu isi
`BACKUP_SQL_SERVER_CERTIFICATE` dengan path tersebut. sqlcmd ODBC 18 mencocokkan
sertifikat server dengan file melalui opsi -Ns -J dan tetap mewajibkan koneksi
terenkripsi. Alternatifnya pasang CA tepercaya dan gunakan hostname sesuai SAN.

### Penyimpanan production di VM aplikasi

Volume `/mnt/simpel-rs-db-backup` telah disiapkan sebagai filesystem tersendiri
24 GiB di VM 192.168.10.13. NFSv4.2 hanya diizinkan dari SQL Server 192.168.10.8.
DBA memasang export di server SQL Server (bukan di VM aplikasi).

```sh
sudo apt-get install nfs-common
sudo install -d -o root -g root -m 0755 /var/opt/mssql/backup
sudo install -d -o root -g root -m 0700 /var/opt/mssql/backup/simpel-rs
sudo mount -t nfs -o vers=4.2,proto=tcp,hard,nolock 192.168.10.13:/ /var/opt/mssql/backup/simpel-rs
mountpoint /var/opt/mssql/backup/simpel-rs
sudo -u mssql touch /var/opt/mssql/backup/simpel-rs/.simpel-mount-test
sudo -u mssql rm /var/opt/mssql/backup/simpel-rs/.simpel-mount-test
```

Setelah berhasil, daftarkan mount tersebut di /etc/fstab server SQL.

```text
192.168.10.13:/ /var/opt/mssql/backup/simpel-rs nfs rw,vers=4.2,proto=tcp,hard,nolock,_netdev,nofail 0 0
```

Path BACKUP_SQL_DIRECTORY=/var/opt/mssql/backup/simpel-rs menunjuk ke
filesystem BACKUP_PRIMARY_MOUNT=/mnt/simpel-rs-db-backup di VM. Ukur hasil
backup terkompresi pertama untuk memastikan kapasitas retensi. Untuk Google
Drive, salin hanya file .bak yang telah diverifikasi. File sudah terenkripsi
AES-256; jangan unggah private key dan password pemulihan ke lokasi yang sama.

## 2. Pasang runner di VM

Prerequisite: Python 3.11+ dengan timezone data, Microsoft ODBC sqlcmd
(mssql-tools18), TLS certificate SQL Server yang dipercaya, serta mount di atas.
Jalankan dari root checkout SIMPEL-RS sebagai operator deployment.

```sh
sudo useradd --system --no-create-home --shell /usr/sbin/nologin simpel-backup
sudo install -d -o root -g root -m 0755 /opt/simpel-rs-backup
sudo install -o root -g root -m 0644 deploy/database-backup/backup.py /opt/simpel-rs-backup/backup.py
sudo install -d -o root -g root -m 0755 /var/lib/simpel-rs-backup
sudo install -d -o simpel-backup -g www-data -m 2750 /var/lib/simpel-rs-backup/status
sudo install -d -o simpel-backup -g www-data -m 2770 /var/lib/simpel-rs-backup/requests
sudo setfacl -m u:nialapps:rx,d:u:nialapps:r-- /var/lib/simpel-rs-backup/status
sudo install -o root -g root -m 0600 deploy/database-backup/backup.env.example /etc/simpel-rs-backup.env
sudoedit /etc/simpel-rs-backup.env
sudo install -o root -g root -m 0644 deploy/systemd/simpel-rs-backup.service /etc/systemd/system/
sudo install -o root -g root -m 0644 deploy/systemd/simpel-rs-backup.timer /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemd-analyze verify /etc/systemd/system/simpel-rs-backup.service /etc/systemd/system/simpel-rs-backup.timer
sudo systemctl start simpel-rs-backup.service
sudo journalctl -u simpel-rs-backup.service -n 30 --no-pager
```

Untuk pemasangan ulang pertahankan akun dan file konfigurasi yang telah diisi.
Perintah setfacl (paket acl) memberi scheduler Laravel nialapps akses baca
metadata. Sesuaikan nama scheduler bila berbeda.
Pastikan PHP-FPM memakai www-data; jika berbeda sesuaikan grup direktori status
dan requests. Akun web hanya boleh membaca metadata dan membuat permintaan,
tanpa akses ke file .bak, credential, atau kode runner. Simpan mount credentials
di file privat yang dikelola root, bukan di Git. SQLCMDPASSWORD hanya berada
di environment service. Jalankan timer setelah satu backup terverifikasi.

```sh
sudo systemctl enable --now simpel-rs-backup.timer
systemctl list-timers simpel-rs-backup.timer
```

## 3. Aktifkan monitoring

Tambahkan `DATABASE_BACKUP_ENABLED=true` di .env Laravel. Bangun ulang config
cache dengan akun deployment dan pertahankan akses grup PHP-FPM.

```sh
php artisan config:cache
sudo chgrp www-data bootstrap/cache/config.php
chmod 0640 bootstrap/cache/config.php
php artisan view:clear
php artisan database-backup:monitor
```

Superadmin dapat membuka Administrasi → Backup Database, memeriksa status,
riwayat, dan meminta backup manual. Status file berisi metadata saja.
Monitor Laravel setiap 15 menit mengirim notifikasi kepada superadmin jika
backup gagal atau tidak ada backup terverifikasi dalam 26 jam. Journal systemd
tetap mencatat kegagalan jika database atau Laravel tidak tersedia.
Sambungkan monitoring eksternal ke service failure dan usia backup untuk
notifikasi saat aplikasi/DB tidak beroperasi.

## 4. Retensi dan salinan kedua

Hanya file hasil verifikasi yang diterbitkan dengan ekstensi .bak. Retensi
mempertahankan seluruh backup dalam tujuh tanggal kalender WIB terakhir,
backup terbaru setiap minggu (minggu dimulai Minggu) selama empat periode,
dan backup terbaru setiap bulan selama 12 periode. Backup valid terbaru
dipertahankan. Retensi berjalan setelah backup dan salinan yang dikonfigurasi
berhasil. Nama asing dan file database lain tidak disentuh.

Salinan kedua saat ini opsional. Jika tersedia, mount media fisik terpisah ke
VM, beri akun runner akses privat dan isi BACKUP_SECONDARY_MOUNT. Runner
memvalidasi SHA-256 sebelum menerbitkan salinan. Jika mount hilang atau salinan
gagal, status menjadi gagal dan backup lama tidak dipangkas. Salinan kedua
mulai dari backup berikutnya; arsip terdahulu perlu disalin dan divalidasi
terpisah jika diperlukan. Dengan satu media saja, kehilangan server database
beserta media backup dapat menghilangkan seluruh cadangan.

## 5. Uji pemulihan

DBA melakukan restore file .bak ke SQL Server isolasi, database nama baru
dan lokasi data/log yang berbeda (RESTORE FILELISTONLY, lalu RESTORE DATABASE
dengan MOVE). Jangan memakai REPLACE terhadap production. Jalankan DBCC CHECKDB,
validasi tabel dan data penting serta simulasikan koneksi aplikasi pengujian.
Ulangi minimal triwulanan dan catat durasi, hasil, serta titik waktu pemulihan.
Untuk backup terenkripsi, impor sertifikat/private key yang sesuai terlebih dulu.

Backup harian memiliki RPO hingga 24 jam pada kondisi normal; strategi
transaction log backup dikelola DBA sesuai recovery model. File dokumen,
object storage, konfigurasi dan kunci aplikasi tidak termasuk dalam backup DB.
