# Panduan staging dan rilis produksi

Dokumen ini adalah checklist operasional; keberadaan panduan atau kode di
repository bukan bukti bahwa provider sudah menyiapkan backup, TLS, alert, atau
prosedur pemulihan. Jalankan latihan di staging yang terisolasi dan jangan
menggunakan atau mengubah database produksi saat pengujian.

## 1. Gate sebelum staging

- Gunakan branch rilis khusus dan catat commit yang diuji.
- Pastikan runtime PHP 8.3+, ekstensi `intl` dan `pdo_mysql`, Node.js 20+, dan
  MySQL 8 tersedia.
- Jalankan `composer validate --strict`, `composer audit`, `npm audit`,
  `php artisan test`, `npm run build`, dan `npm run test:e2e`.
- Jalankan `php artisan test --filter=MySqlRoomConcurrencyTest` pada database
  MySQL bernama khusus test, bukan pada database aplikasi. Tes ini memverifikasi
  hanya satu konfirmasi yang berhasil ketika dua permintaan bersamaan memilih
  kamar fisik yang sama.
- Pastikan `APP_DEBUG=false`, `APP_ENV=production`, `APP_KEY`, kredensial DB,
  dan kredensial email dikelola melalui secret store provider; jangan commit
  atau mengirimkannya melalui tiket/chat.
- Aktifkan sertifikat HTTPS di load balancer/reverse proxy, paksa redirect
  HTTP-ke-HTTPS, dan pastikan cookie sesi hanya dikirim melalui HTTPS.
- Tentukan target dan retensi backup, RPO/RTO, penerima alert, dan pemilik
  on-call bersama operator hosting. Repository ini belum mengonfigurasi
  layanan tersebut.

## 2. Latihan backup dan restore staging

1. Ambil backup konsisten dari database staging sebelum migrasi. Untuk MySQL,
   contoh berikut meminta password secara interaktif; gunakan mekanisme backup
   terkelola provider bila tersedia:

   ```sh
   mysqldump --single-transaction --routines --triggers --events \
     --host="$DB_HOST" --user="$DB_USERNAME" -p "$SOURCE_DATABASE" \
     > staging-before-release.sql
   ```

2. Buat database restore baru yang kosong dan terisolasi (jangan menimpa source
   staging atau production), lalu pulihkan salinan:

   ```sh
   mysql --host="$DB_HOST" --user="$DB_USERNAME" -p "$RESTORE_TEST_DATABASE" \
     < staging-before-release.sql
   ```

3. Sambungkan aplikasi uji hanya ke database restore tersebut. Verifikasi
   login, booking, pembayaran/refund yang sudah tercatat, dan bahwa data tetap
   konsisten setelah restore. Catat lama pemulihan dan hasilnya.
4. Simpan bukti latihan dan lokasi backup sesuai kebijakan organisasi; hapus
   salinan uji hanya melalui prosedur retensi yang disetujui.

## 3. Uji migrasi di staging

1. Buat snapshot/backup staging baru dan pastikan restore yang terpisah sudah
   berhasil.
2. Catat `php artisan migrate:status`. Jalankan dry run:

   ```sh
   php artisan migrate --pretend
   ```

3. Deploy kode kandidat ke staging dan terapkan migrasi:

   ```sh
   php artisan migrate --force
   ```

4. Verifikasi daftar migrasi, login guest/admin, quote dan booking, invoice,
   pembayaran manual/refund, serta worker queue. Ulangi suite MySQL dan browser
   test terhadap data staging yang telah disalin sesuai prosedur privasi.
5. Catat commit, backup ID, waktu migrasi, hasil tes, dan pemilik keputusan
   lanjut/rollback.

Migrasi baru menambahkan tabel `jobs`, snapshot harga/tagihan, nomor invoice,
idempotency key, serta `payment_transactions`; data booking yang telah dibayar
dimigrasikan menjadi transaksi. Migrasi memberi mata uang `USD` pada booking
lama agar histori tarif lama tidak diklaim sebagai IDR. Nilai lama tidak
dikonversi otomatis.

## 4. Urutan rollback

1. Hentikan promosi trafik ke rilis baru dan simpan log/error serta ID backup.
2. Jika skema masih kompatibel, rollback kode aplikasi ke rilis sebelumnya
   terlebih dahulu dan biarkan skema tambahan tetap ada. Ini biasanya lebih
   aman daripada langsung menghapus kolom/tabel.
3. Periksa dan jalankan rollback skema hanya setelah persetujuan pemilik data,
   backup terverifikasi, dan rencana pemulihan disetujui. Preview SQL di
   staging terlebih dahulu. Untuk migrasi ini, jalankan dalam urutan terbalik:

   ```sh
   php artisan migrate:rollback \
     --path=database/migrations/2026_12_31_000001_add_billing_snapshots_and_payment_transactions.php \
     --pretend
   php artisan migrate:rollback \
     --path=database/migrations/2026_12_31_000000_create_jobs_table.php \
     --pretend
   ```

   Setelah hasil preview ditinjau dan staging diuji, operator dapat mengulang
   perintah yang sesuai tanpa `--pretend`. `down()` untuk migrasi billing
   menghapus `payment_transactions` dan snapshot invoice/harga; migrasi jobs
   menghapus antrian. Jangan lakukan rollback tersebut jika data baru sudah
   masuk sebelum ledger/antrian diekspor atau dipulihkan.
4. Jika data perlu dipulihkan, pulihkan backup ke database baru yang terisolasi,
   validasi, lalu alihkan koneksi aplikasi sesuai prosedur provider. Jangan
   memulihkan backup langsung di atas production tanpa persetujuan dan runbook
   provider.
5. Setelah aplikasi pulih, verifikasi health check, alur guest/admin, email,
   jumlah transaksi, log, dan alert. Catat insiden dan hasil restore.

`--pretend` memeriksa query, bukan membuktikan bahwa restore atau rollback aman;
latihan lengkap wajib dilakukan pada staging.

## 5. Queue, monitoring, dan data

- Queue production harus memakai database/driver yang dipilih operator, bukan
  `sync`. Jalankan worker terawasi dengan batas retry dan alert kegagalan,
  misalnya `php artisan queue:work --tries=3`. Setelah deploy, restart worker
  secara terkontrol dengan `php artisan queue:restart`.
- Periksa `php artisan queue:failed` dan siapkan prosedur triase/retry; jangan
  mengulang job berulang kali tanpa mengecek apakah email/aksi sampingannya
  sudah terjadi.
- Sambungkan log Laravel dan error aplikasi ke monitoring provider, buat alert
  untuk error rate, kegagalan worker, koneksi DB, kapasitas disk, dan backup
  gagal. Uji alert dengan kejadian staging yang aman.
- Tentukan jadwal backup otomatis dan retensi, enkripsi backup, pembatasan
  akses, serta latihan restore berkala. Tidak ada backup/monitoring otomatis
  yang dapat diklaim dari repository ini.
- Tidak ada penjadwalan aplikasi produksi yang dikonfigurasi di runbook ini;
  periksa `php artisan schedule:list` dan pasang cron/heartbeat provider bila
  kelak ada perintah terjadwal.

## 6. Keputusan bisnis yang masih harus disetujui

- Nilai awal konfigurasi untuk booking baru adalah IDR, pajak 10%, deposit 30%,
  pelunasan satu hari sebelum check-in, dan kelayakan refund penuh sampai dua
  hari sebelum check-in. Verifikasi aturan pajak/biaya dan kebijakan ini dengan
  pihak legal/keuangan; nilai tersebut bukan nasihat pajak.
- Identitas invoice masih template. Tetapkan nama legal hotel, alamat, nomor
  pajak/registrasi, kontak, zona waktu, format invoice, dan aturan koreksi
  sebelum menerbitkan invoice sungguhan.
- Website saat ini menyebut hotel di Italia, sementara default billing baru
  adalah IDR/Asia Jakarta. Tetapkan mata uang, zona waktu, lokasi, dan tarif
  resmi; jangan menganggap tarif lama sudah dikonversi.
- Keputusan bisnis saat ini: booking berstatus pending tidak menahan
  inventaris. Karena itu ketersediaan dapat berubah sebelum admin mengonfirmasi
  kamar; admin harus memeriksa dan mengalokasikan kamar saat konfirmasi. Jika
  kebijakan ini berubah di masa depan, tentukan TTL dan aturan pelepasan hold
  secara eksplisit sebelum implementasi.
