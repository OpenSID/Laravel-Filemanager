# Changelog

Semua perubahan penting pada `opensid/laravel-filemanager` didokumentasikan di berkas ini.

Format mengikuti [Keep a Changelog](https://keepachangelog.com/id/1.1.0/),
dan proyek ini memakai [Semantic Versioning](https://semver.org/lang/id/).

## [Unreleased]

## [1.1.2] - 2026-12-31

### Ditambahkan

- Opsi `permissions.require_context` (bawaan `false`). Set `true` bersama `permissions.access` untuk menolak request tanpa konteks modul; tanpa opsi ini request tersebut tetap diizinkan.
- Opsi `max_staging_files_per_user` (bawaan `20`): batas unggahan *chunk* yang belum selesai per user.

### Diperbaiki

- Kuota `max_total_size` kini juga berlaku saat menduplikasi dan menyalin berkas atau folder.
- Isi gambar harus sesuai dengan ekstensinya (mis. PNG bernama `.jpg` ditolak).
- Gambar tanpa thumbnail (disalin lewat FTP, restore, atau modul lain) dibuatkan thumbnail saat foldernya dibuka, dibatasi `thumbnail_backfill_limit` per pembukaan.

## [1.1.1] - 2026-12-01

### Ditambahkan

- Kunci config `default_view` (tampilan awal dialog) yang sudah dibaca `DialogController` (#15).
- Test penjaga sinkronisasi `config('filemanager.*')` di kode dengan `config/filemanager.php` (#15).
- Opsi `thumbnail_queue` (`FILEMANAGER_THUMBNAIL_QUEUE`) dan job `GenerateThumbnail` untuk membuat thumbnail upload lewat queue, bukan di dalam request upload (#9).
- README: bagian performa — queue thumbnail, disk remote, perilaku session saat upload paralel, folder berisi ribuan berkas (#9).
- `filemanager_asset()` menambahkan `?v=<versi paket>` (konfigurasi baru `asset_version`) agar aset bisa di-cache lama dan tetap ter-refresh saat paket diperbarui (#12).
- Test `AjaxController` (copy/cut, clipboard, `get_file`) (#12).
- CI: langkah `composer audit`, PHPStan naik ke level 6, dan dipicu juga pada push ke branch `bug-fix/**`/`fitur/**` (#12).

### Diubah

- Grid memeriksa thumbnail dengan satu listing folder thumbs (`FilesystemManager::thumbnailIndex()`), bukan `exists()` per gambar (#9).
- `deleteFile/deleteDirectory/move/copy` tidak lagi memanggil `exists()` di disk thumbs sebelum operasi (#9).
- `protectDirectory`/`filemanager:harden` hanya menulis `.htaccess`/`index.html` bila isinya berbeda (#9).
- `directoryStats` memakai satu `listContents` rekursif, bukan `size()` per berkas (#9).
- `FileContentValidator` memindai berkas per blok 1 MiB dengan overlap, bukan `file_get_contents` seluruh berkas (#9).
- `ThumbnailGenerator` memakai `readStream`/`writeStream`; berkas temp dasar `tempnam()` kini ikut dihapus (#9).
- Append chunk upload memakai `stream_copy_to_stream` (#9).
- `FilemanagerConfig` memoisasi `baseFolder()` dan daftar ekstensi per instance (#9).

### Diperbaiki

- Folder yang berisi symbolic link tetap bisa ditampilkan (tautan dilewati) alih-alih seluruh folder gagal dibuka pada disk lokal (#34).
- Peringatan "root disk = root aplikasi" tidak lagi dijalankan pada setiap boot; kini dicatat (maks. sekali sehari) saat filemanager dipakai (#34).
- Hanya segmen `/index.php` tepat setelah host yang dibuang dari URL, bukan substring yang kebetulan ada di path berkas (#34).
- CI menguji setiap versi Laravel yang didukung (10–13) lewat matriks, dan action GitHub di-pin ke SHA commit (#34).
- Rute `upload` memakai method controller (`UploadController::handle`) alih-alih closure sehingga `route:cache` berfungsi; peringatan log saat `base_folder` dianggap seluruh disk; berkas temp `crop_image` selalu dibersihkan (#34).
- Pratinjau PDF di grid sekarang opsional (`pdf_inline_preview`, mati bawaan) karena bertabrakan dengan aturan unduh PDF di `.htaccess`/Nginx (#34).
- `composer.json` mendeklarasikan paket Illuminate yang dipakai (`auth`, `bus`, `cache`, `events`, `queue`, `session`, `translation`, `view`); berkas `LICENSE` ditambahkan; CI memakai `permissions: contents: read`; README menyebut Laravel 10–13 (#34).
- `package.json` kembali sama dengan versi aset yang benar-benar dikirim (jQuery 3.7.1, jQuery UI 1.13.3, Cropper.js 1.5.9) dan Dependabot tidak lagi mengusulkan versi mayor jQuery/Cropper yang tidak kompatibel; klaim di README dan `analisis.md` disesuaikan dengan kode (#34).
- Unggahan berkas > 2 MB gagal (HTTP 413) di hosting dengan `post_max_size`/
  `upload_max_filesize` 2M: ukuran potongan uploader tetap 2 MiB, sehingga satu
  request (potongan + overhead multipart) melebihi batas PHP. Ukuran potongan
  kini dihitung dari batas PHP yang berlaku (`FilemanagerConfig::maxChunkSizeBytes()`,
  dikurangi cadangan 128 KiB, antara 256 KiB dan 2 MiB). Panel unggah juga
  meneruskan `max_upload_size` ke uploader agar berkas terlalu besar ditolak
  sebelum dikirim, menampilkan "Ukuran maksimal per berkas", dan memberi pesan
  jelas untuk HTTP 413/respons kosong (`OpenSID/Laravel-Filemanager` #29,
  `OpenSID/OpenSID` #12193).
- Grid tidak lagi membuat satu `<form>` + token CSRF per berkas; unduhan memakai satu form bersama (#12).
- `UploadController::uniquePath()` membaca isi folder sekali alih-alih memanggil `exists()` per kandidat nama (#12).
- Unggahan paralel bernama sama tidak lagi saling menimpa: pemilihan nama + penulisan dikunci per path dengan `Cache::lock` (#12).

### Keamanan

- Middleware akses memakai guard yang dikonfigurasi (`filemanager.guard` / `FILEMANAGER_GUARD`) dan memeriksa gate untuk user guard itu, sehingga host dengan guard non-bawaan tidak salah ditolak atau diloloskan (#34).
- Penolakan unggahan kini membedakan tanda tangan berkas yang tidak cocok (`wrong extension`) dari skrip/markup tersembunyi (`file_dangerous`); `FileContentValidator::rejectionReason()` ditambahkan (#34).
- `crop_image` menghapus thumbnail lama bila thumbnail baru gagal dibuat, alih-alih menampilkan gambar usang (#34).
- `include.js`: nama berkas dan URL di-escape sebelum dirangkai menjadi HTML yang dikirim ke editor induk; nama callback dari query hanya boleh memanggil fungsi buatan halaman induk (bukan fungsi bawaan seperti `alert`/`eval`); elemen target dicari lewat `getElementById` (#34).
- Folder tersembunyi (`hidden_folders`) kini tidak bisa dibuka, diunduh, atau dioperasikan dengan mengetik path-nya, dan path yang lewat symlink ke luar `base_folder` (disk lokal) ditolak lewat `FilemanagerConfig::assertAccessiblePath()` (#34).
- `PathGuard` menolak awalan drive Windows (`C:/`) (#34).
- `move()`/`copy()` diserialisasi per path tujuan dengan lock cache (gagal tertutup bila lock tak didapat) dan lock unggahan yang habis waktu dicatat di log (#34).
- Pembuatan, penyimpanan, dan pembukaan berkas teks dibatasi `max_text_edit_size_kb` (bawaan 512 KB) (#34).
- `filemanager_asset()` mengikuti `app.url` saat `use_app_url` aktif, dan URL berkas pada disk lokal di-encode sehingga nama berisi `?` atau `%` tidak merusak tautan (#34).
- Aksi `copy_cut` dan `clear_clipboard` pada rute `ajax` hanya menerima POST (GET → 405) dan rute `ajax` kini kena throttle (#34).
- Input bertipe array pada kunci string (`fldr[]`, `path[]`, `name[]`, dst.) diabaikan oleh middleware `DropNonScalarInput`, bukan lagi HTTP 500; elemen `files[a][b]` pada unggahan dilewati (#34).
- `FilenameSanitizer`: UTF-8 rusak diperbaiki lebih dulu agar karakter kontrol/format (mis. RLO) tetap terbuang, tanda `:` dibuang, dan nama perangkat Windows (`con`, `nul`, `lptN`, ...) diawali `_` (#34).
- `FileContentValidator`: berkas `.ico` wajib berheader ICONDIR (#34).
- `crop_image` tidak lagi menimpa berkas lain saat disimpan dengan nama baru dan memakai pesan terjemahan untuk berkas berbahaya (#34).
- `protectDirectory()` mencatat peringatan log bila gagal menulis `.htaccess`/`index.html` (#34).
- Middleware `EnsureFilemanagerAccess` kini meneruskan konteks modul dari session ke gate `filemanager.access`, sehingga `permissions.access` benar-benar dievaluasi (#34).
- Nama berkas/folder tersembunyi (`.htaccess`, `index.html`, dst.) dicocokkan tanpa membedakan huruf besar-kecil dan mengabaikan titik/spasi di ujung, agar tidak bisa dilewati di Windows/macOS (#34).
- `create_folder`, `create_file`, dan tempel menolak folder tujuan yang belum ada, sehingga tidak ada folder perantara tanpa `.htaccess`/`index.html` (#34).
- Staging chunk: chunk dengan urutan salah ditolak tanpa menghapus progres unggahan, dan jumlah unggahan chunk yang terbuka dibatasi `max_staging_files` (bawaan 100) (#34).
- `max_image_pixels` bawaan diturunkan dari 25 juta ke 12 juta agar muat di `memory_limit` 128 MB (#34).
- `filemanager:harden` menolak berjalan bila disk berakar di `base_path()` tanpa `base_folder`, kecuali dengan `--force` (#34).
- `DownloadController`: `path` kosong kini diarahkan ke `base_folder` (bukan root disk) dan `fullPath` dicek ulang terhadap `base_folder` (#7).
- Unduhan memakai whitelist ekstensi (`extensions`, plus `editable_text_extensions` saat penyuntingan teks aktif); `.env`, `.sql`, `.log`, `.pem`, dst. ditolak (#7).
- `copy_cut` dan `paste_clipboard` menerapkan aturan yang sama dengan hapus/ganti nama: berkas pelindung (`.htaccess`, `index.html`), folder tersembunyi, dan ekstensi di luar whitelist ditolak, baik di sumber maupun tujuan (#7).
- `get_file` menolak berkas tersembunyi/ekstensi tersembunyi meskipun berekstensi teks yang dapat disunting (#7).
- `FileContentValidator`: `isFreeOfEmbeddedScript` dan `isSafeSvg` kini *fail-closed* bila `preg_match()` galat (#7).
- Peringatan log (maks. sekali sehari) bila root disk filemanager sama dengan `base_path()` dan `base_folder` kosong; README dan komentar config diperjelas (#7).
- `DialogController`: kirim `Content-Security-Policy: frame-ancestors 'self'` (+ `allowed_origins`), `X-Frame-Options` dan `X-Content-Type-Options: nosniff` (#10).
- `include.js`: `postMessage` mode `crossdomain` tidak lagi memakai targetOrigin `"*"`; tujuannya origin induk yang ada di config baru `allowed_origins` (#10).
- `include.js`: pembersih nama klien membuang semua kutip/garis miring dan duplikat berkas tidak lagi merangkai HTML dari nama berkas (DOM XSS) (#10).
- Perbarui jQuery 3.1.1 → 3.7.1 dan jQuery UI 1.12.1 → 1.13.3; versi aset dicatat di README/`package.json` dan dipantau Dependabot npm (#10).
- Hapus aset tak terpakai: `jquery.fileupload-angular.js`, `jquery.fileupload-jquery-ui.js`, `vendor/jquery.ui.widget.js`, `*-noscript.css`, `*.map` (#10).

### Dihapus

- Kunci config mati `default_language` dan `languages`; bahasa dialog mengikuti *locale* aplikasi host (#15).

## [1.1.0] - 2026-10-23

### Ditambahkan

- `FileContentValidator`: tanda tangan *magic-byte* untuk ekstensi yang dulu
  diterima RFM tetapi belum bisa diverifikasi: mpeg, mpg, wma, flv, mpga, m4a,
  ac3, aiff, mid, iso, dmg. Pencocokan kini mendukung offset jauh (iso di
  32769) dan offset negatif dari akhir berkas (trailer `koly` milik dmg)
  (`OpenSID/OpenSID` #12025).

### Diperbaiki

- `FileContentValidator`: alternatif `<?=` dan `<?` polos pada pemindaian
  polyglot hanya 2-3 byte literal, sehingga cocok secara kebetulan pada data
  biner terkompresi gambar raster asli (PNG/JPEG/WebP) dan menolak unggahan
  gambar yang sah sebagai "wrong extension" — terutama pada gambar
  berentropi tinggi seperti foto/tangkapan layar. Kedua alternatif sekarang
  mensyaratkan rentetan byte yang tampak seperti kode sungguhan tepat
  setelah penanda, yang selalu ada pada payload PHP asli namun nyaris tidak
  pernah muncul pada data biner acak (`opensid/premium` #6987).
- Pesan galat `max_size_reached` memakai placeholder gaya `sprintf` (`%d`)
  yang tidak pernah disubstitusi oleh `trans()`, sehingga pengguna melihat
  teks mentah "...maximale size of %d MB." alih-alih ukuran batas yang
  sebenarnya. Sekarang memakai placeholder `:size` Laravel dan controller
  menyertakan nilai `max_upload_size` yang terkonfigurasi.

## [1.0.0] - 2026-08-31

Rilis stabil pertama. Penulisan ulang penuh Responsive Filemanager (RFM) v9.x
menjadi paket Laravel berbasis Storage/Flysystem — menutup rangkaian isu keamanan
RFM di OpenSID (`OpenSID/premium` #6937, #6976, #6985, #7008, #7011, #7012,
#7013, #7014, #7016).

### Ditambahkan

- Arsitektur paket Laravel: route + controller + middleware, seluruh operasi
  berkas lewat `Storage::disk()` (local, s3, ftp, sftp).
- Otorisasi berbasis `Gate` per-modul (`filemanager.access` / `.upload` /
  `.delete`), konteks modul di-*stamp* server-side via `filemanager_authorize()`
  — tidak ada lagi cookie terenkripsi / HMAC / `decrypt()` (menutup #6976, dan
  bagian RFM dari #6985).
- `FileContentValidator`: verifikasi *magic-byte* untuk **semua** tipe non-gambar
  yang diizinkan (pdf, doc/docx, xls/xlsx, zip, rar, gz, tar, mp3, ogg, wav, avi,
  webm, mp4, mov). Ekstensi tanpa tanda tangan yang bisa diverifikasi otomatis
  ditolak (#7012).
- Pemindaian polyglot menangkap PHP short tag polos `<?`, `<?php`, `<?=`,
  `<script`, `<!doctype html>`, `<html>`, `<body>` pada seluruh isi berkas
  (tanpa batas 4 MB) (#7012).
- Pengerasan direktori otomatis: `.htaccess` + `index.html` ditulis pada setiap
  pembuatan folder — pola `(?i)` mencakup `php[0-9]*`, `phtml`, `phtm`, `phps`,
  `pht`, `phar`, `inc`, `module`, `htm(l)`, `shtml`, shell/CGI; `RemoveHandler` +
  `RemoveType` + `AddType text/plain`, `SetHandler None` + `ForceType text/plain`,
  `Options -ExecCGI -Indexes`, `php_flag engine off`, header
  `X-Content-Type-Options: nosniff`, serta `Content-Disposition: attachment` +
  `Content-Security-Policy` untuk `.svg`/`.xml`/`.html` (#7008, #7011).
- Perintah `php artisan filemanager:harden` — menimpa `.htaccess`/`index.html`
  pengaman di root disk dan seluruh sub-folder untuk instalasi hasil migrasi
  dari `rfm/` lama (#7008).
- Dokumentasi konfigurasi tingkat web server untuk Nginx dan OpenLiteSpeed
  (mode native), yang mengabaikan `.htaccess` (#7008).
- `ThumbnailGenerator` berbasis `spatie/image` (GD/Imagick ext), disk-agnostik,
  tanpa `exec`/shell (menutup SEC-007 ImageMagick command injection).
- `PathGuard` — proteksi *path traversal* atas nilai mentah dan bentuk
  `rawurldecode()` berulang, null byte, karakter kontrol, Windows ADS
  (SEC-018).
- Fitur crop gambar interaktif (Cropper.js), preview PDF/gambar via lightbox
  Featherlight, tampilan grid/list, copy/cut/paste, sort & filter realtime.
- Dukungan PHP 8.2 – 8.4 dan Laravel 10 – 13.
- Perkakas pengembangan:
  - `laravel/pint` + `pint.json` (preset `laravel`).
  - `larastan/larastan` (PHPStan level 5) + `phpstan.neon`.
  - Skrip composer: `lint`, `lint:test`, `analyse`, `test`, `check`
    (menjalankan ketiganya).
  - GitHub Actions `ci.yml`: matriks uji PHP 8.2/8.3/8.4 ×
    `prefer-lowest`/`prefer-stable`, plus job `pint --test` + `phpstan`.
  - `.editorconfig` dan Dependabot (composer + github-actions, bulanan).

### Diubah

- Whitelist `extensions` dipangkas ke format yang dipakai desa **dan** yang
  tanda tangannya dapat diverifikasi:
  - image: `jpg, jpeg, png, gif, bmp, ico, webp`
  - document: `doc, docx, pdf, xls, xlsx`
  - video: `mp4, m4v, mov, webm, avi`
  - audio: `mp3, m4a, ogg, wav`
  - archive: **kosong** (dulu `zip, rar, gz, tar`) — aktifkan manual bila perlu.
- `FilenameSanitizer` kini hanya memangkas titik/spasi di **akhir** nama
  (`shell.php.` → `shell.php`), titik di depan dipertahankan untuk nama folder.
- `require.php` dikoreksi `^8.1|…` → `^8.2|^8.3|^8.4` — `spatie/image ^3`
  (dependensi wajib) memang membutuhkan PHP 8.2, jadi 8.1 tak pernah bisa
  dipasang.
- Seluruh basis kode diformat ulang oleh Pint (LF, ordered imports, spasi
  operator) — tanpa perubahan perilaku.

### Dihapus

- `svg` dari whitelist `extensions.image` — SVG adalah dokumen XML yang dapat
  memuat `<script>`/`<style>`/*event handler* dan sanitasi berbasis regex mudah
  dilewati. Tambahkan `enshrined/svg-sanitize` + header `nosniff`/`attachment`
  bila SVG benar-benar dibutuhkan (#7011).
- Fitur ekstraksi arsip (`zip`/`tar`/`gz`) — menutup *decompression bomb* dan
  bug validasi ekstensi TAR sekaligus (#7013, #7014).
- `cad_preview`, `media_preview` (jPlayer), preview Google Docs via `<iframe>`,
  dan dependensi eksternal `rawgit.com` — menutup *reflected XSS* di
  `ajax_calls.php` (#7016).
- `chmod` lewat filemanager.
- Upload via URL (tidak diimplementasikan) — menutup vektor SSRF (#5724).

- `image_driver` — driver `spatie/image` yang dipakai untuk thumbnail &
  crop (`gd` default / `imagick` / `vips`).

### Keamanan

- **Upload chunked**: potongan (*chunk*) kini wajib berurutan & kontigu
  (offset chunk = ukuran berkas staging saat ini), dan total byte staging
  dibatasi `min(total, max_upload_size)`. Sebelumnya klien bisa
  membanjiri `storage/app/filemanager-chunks/` jauh melebihi ukuran yang
  dideklarasikan → disk penuh / DoS.
- **Thumbnail & crop di-*pin* ke driver GD** (`config('filemanager.
  image_driver')`). `spatie/image` sebelumnya otomatis memilih Imagick
  bila `ext-imagick` ada — menjalankan berkas unggahan yang baru lolos
  validasi longgar lewat *coder/delegate* ImageMagick adalah permukaan di
  balik ImageTragick & RCE delegate Ghostscript.
- `crop_image`: `base64_decode()` kini mode *strict* (tolak karakter non-
  base64) dan menolak hasil kosong.
- Validasi konten `.bmp` kini lewat `getimagesize()` (sebelumnya hanya
  pemindaian polyglot).
- **Unduhan** kini juga menolak ekstensi di `blacklisted_extensions`, bukan
  hanya `hidden_extensions` — berkas warisan seperti `legacy.phar` tidak
  bisa diunduh.
- `editable_text_extensions` default dipangkas ke `txt, log, md, csv`.
  `html`/`htm`/`js`/`xml` dihilangkan: membuat berkas seperti itu di folder
  yang dilayani web (saat `text_editing_enabled`) = *stored XSS*.
- `archive` (`zip`/`rar`/`gz`/`tar`) **tidak lagi** ada di whitelist
  `extensions` default — tak berguna di pemilih media, hanya menambah
  permukaan serang (tetap bisa diaktifkan manual).
- `blacklisted_extensions` & `hidden_extensions` diperluas (`phtm`, `phps`,
  `pht`, `phpt`, `inc`, `module`, `hphp`, `svgz`, `xhtml`, `shtml`, `com`,
  `scr`, `bash`, `jsp`, `asp(x)`, `ini`, dll).
- `FilenameSanitizer` membatasi panjang nama ≤ 255 byte (ekstensi
  dipertahankan) agar nama sangat panjang ditolak rapi, bukan jadi exception
  penulisan filesystem.
- `EnsureFilemanagerAccess` kini menolak permintaan tanpa autentikasi (`401`)
  walau `auth` dilepas dari `config('filemanager.middleware')` — filemanager
  tidak pernah menjadi permukaan publik.

### Diperbaiki

- Parse error `return [` yang hilang di `tests/Unit/PathGuardTest.php` yang
  membuat seluruh test suite gagal dijalankan.
- `FilenameSanitizer` ikut menghapus titik di depan nama folder (`.git` →
  `git`) dan mengubah spasi di akhir menjadi `_` sebelum sempat dipangkas.
- `FilesystemManager::list()` memakai `instanceof DirectoryAttributes` /
  `FileAttributes` alih-alih `isDir()`/`isFile()` — penyempitan tipe yang
  benar untuk `fileSize()` (temuan PHPStan).

[Unreleased]: https://github.com/OpenSID/Laravel-Filemanager/compare/v1.1.2...HEAD
[1.1.2]: https://github.com/OpenSID/Laravel-Filemanager/compare/v1.1.1...v1.1.2
[1.1.1]: https://github.com/OpenSID/Laravel-Filemanager/compare/v1.1.0...v1.1.1
[1.1.0]: https://github.com/OpenSID/Laravel-Filemanager/compare/v1.0.0...v1.1.0
[1.0.0]: https://github.com/OpenSID/Laravel-Filemanager/releases/tag/v1.0.0
