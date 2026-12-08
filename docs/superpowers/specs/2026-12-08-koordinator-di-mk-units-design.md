# Koordinator MK dipindah ke halaman Penawaran MK (/mk-units)

Tanggal: 2026-12-08. Status: disetujui pemilik dalam percakapan. Melanjutkan
`2026-12-07-koordinator-mk-per-penawaran-design.md`; yang berubah hanya
antarmuka, layanan `PenunjukanKoordinatorMkService` dan modelnya tetap.

## Maksud dan alasan
Menu terpisah "Set Koordinator MK" menambah satu pintu ke tindakan yang
audiensnya sama dengan Penawaran MK. Penunjukan dipindah ke baris penawaran di
`/mk-units`, mengikuti pola pilihan inline di `/mks`.

## Perilaku (keputusan pemilik)
- Kolom "Mata kuliah" mendapat baris kedua berteks redup: `Koordinator: <nama>`
  berwarna biru bila ada, `Koordinator: belum ada` berwarna merah bila tidak.
  Penawaran yang memakai salinan diberi penanda "salinan".
- Tombol segitiga (▸/▾) membuka akordeon di dalam sel yang sama, berisi satu
  pilihan dosen (daftar `MkResource::koordinatorMkOptions()`).
- Pilihan paling atas "Koordinator bawaan (nama induk)" muncul hanya untuk MK
  milik unit lain; memilihnya memanggil `pakaiBawaan`.
- Memilih dosen langsung tersimpan, **kecuali** pilihan pertama pada MK induk
  (akan membuat salinan): lebih dulu muncul konfirmasi bahwa CPMK, pemetaan,
  dan asesmen penawaran itu akan kosong. Mengganti koordinator pada salinan
  atau pada MK milik prodi sendiri langsung tersimpan.
- Pengalihan yang butuh kelas kosong ditolak dengan notifikasi; tombol "Reset
  data kelas" (dengan konfirmasi) ada di akordeon yang sama bila ada kelas.
- Menu "Set Koordinator MK" dihapus. Field `mk_id` pada form edit penawaran
  dikunci (tidak bisa mengalihkan penawaran ke atau dari salinan tanpa layanan).

## Bukan-tujuan
Mengubah aturan salinan, perhitungan CPL, atau kewenangan; pencarian di dalam
pilihan dosen (pilihan bawaan browser sudah cukup).

## Pendekatan
Pola yang sudah ada dipakai ulang: properti Livewire pada halaman + partial
blade dengan kelas tema (`silogy-teks-redup`, `silogy-aksen-biru`,
`silogy-teks-galat`), seperti `toggleDetailPenawaran` di `EditMk`. Alternatif
(aksi baris Filament dengan modal) ditolak pemilik demi tampilan inline.

## Dibiarkan ke pembangun
Nama method/properti halaman, tata letak persis akordeon, dan teks konfirmasi.
