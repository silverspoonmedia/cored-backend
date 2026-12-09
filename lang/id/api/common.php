<?php

/*
|--------------------------------------------------------------------------
| Jawaban core hub
|--------------------------------------------------------------------------
|
| Namespace untuk sisi consumer. Berada di grup `api/common.*` yang sama milik
| kernel, sehingga hub dan consumer memakai kalimat yang sama untuk kontrak
| kabel yang sama.
|
*/

return [

    // Mirror lokal yang menjawab karena hub tidak dapat dihubungi. SPA
    // menampilkannya di samping data agar pembaca tahu data mungkin tertinggal.
    // curated at 2026-12-09T23:05:00+07:00 — id curation wave
    'core_hub_stale_warning' => 'Core hub tidak dapat dihubungi. Ini data terakhir yang tersinkron.',

    // Baik hub maupun mirror belum punya baris untuk pengguna dan produk ini.
    // curated at 2026-12-09T23:05:00+07:00 — id curation wave
    'core_hub_mirror_empty' => 'Belum ada hak akses yang tersinkron untuk akun ini.',

];
