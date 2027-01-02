<?php

declare(strict_types=1);

// Login pemilik: langkah kode dua faktor (public/assets/owner-login-mfa.js).
return [
    'js.mfa.title' => 'Verifikasi dua langkah',
    'js.mfa.help' => 'Masukkan kode 6 digit dari aplikasi authenticator Anda. Ponsel hilang? Masukkan salah satu kode pemulihan.',
    'js.mfa.code_label' => 'Kode',
    'js.mfa.cancel' => 'Batal',
    'js.mfa.verify' => 'Verifikasi',
    'js.mfa.cancelled' => 'Login dibatalkan.',
    'js.mfa.incorrect' => 'Kode tidak benar.',
    'js.mfa.network' => 'Tidak bisa menghubungi server. Coba lagi.',
    'auth.auth_login_limited' => 'Terlalu banyak percobaan login: lebih dari :max kali dalam :window menit dari alamat IP yang sama (login yang berhasil juga dihitung). Coba lagi dalam :retry menit. Alamat IP: :ip. User agent: :agent',
    'auth.auth_login_verify_limited' => 'Terlalu banyak percobaan kode verifikasi: lebih dari :max kali dalam :window menit dari alamat IP yang sama (percobaan yang berhasil juga dihitung). Coba lagi dalam :retry menit. Alamat IP: :ip. User agent: :agent',
];
