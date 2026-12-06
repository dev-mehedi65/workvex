<?php
/**
 * MSM Group / WORKVEX — অ্যাপের অটো-আপডেট তথ্য।
 *
 * কীভাবে নতুন আপডেট দেবেন:
 *   ১. Android Studio-তে versionCode এক বাড়িয়ে Signed APK বানান (একই keystore দিয়ে)।
 *   ২. ফাইলের নাম দিন:  workvex-<versionCode>.apk   যেমন  workvex-9.apk
 *   ৩. এই ফোল্ডারে (public_html/app/) আপলোড করুন। ব্যস — বাকিটা অ্যাপ নিজে করবে।
 *
 * ঐচ্ছিক:
 *   notes.txt  — আপডেটে কী নতুন, এক-দুই লাইন (অ্যাপের ডায়ালগে দেখাবে)
 *   force.txt  — এই ফাইল থাকলে আপডেট বাধ্যতামূলক ("পরে" বাটন থাকবে না)
 * পুরনো apk ফাইল মুছে দিলেও সমস্যা নেই; সবচেয়ে বড় নম্বরটাই আপডেট হিসেবে যায়।
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$dir  = __DIR__;
$best = 0; $file = '';
foreach (glob($dir . '/workvex-*.apk') ?: [] as $f) {
    if (preg_match('/workvex-(\d+)\.apk$/', $f, $m) && (int)$m[1] > $best) { $best = (int)$m[1]; $file = $f; }
}
if (!$best) { echo json_encode(['ok' => true, 'versionCode' => 0]); exit; }

// sha256 বড় ফাইলে প্রতিবার হিসাব না করে ক্যাশে রাখা
$size  = filesize($file); $mtime = filemtime($file);
$cacheFile = $dir . '/.update_cache.json';
$cache = @json_decode(@file_get_contents($cacheFile), true) ?: [];
$key = basename($file) . ':' . $size . ':' . $mtime;
if (($cache['key'] ?? '') !== $key) {
    $cache = ['key' => $key, 'sha256' => hash_file('sha256', $file)];
    @file_put_contents($cacheFile, json_encode($cache));
}

$https  = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
$host   = preg_replace('/[^A-Za-z0-9.\-:]/', '', $_SERVER['HTTP_HOST'] ?? 'workvex.xyz');
$path   = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/app/update.php'));
if ($path === '' || $path === '.' || $path[0] !== '/') $path = '/app';
$base   = ($https ? 'https' : 'http') . '://' . $host . rtrim($path, '/') . '/';
$notes  = is_file($dir . '/notes.txt') ? trim(mb_substr(file_get_contents($dir . '/notes.txt'), 0, 600)) : '';

echo json_encode([
    'ok'          => true,
    'versionCode' => $best,
    'url'         => $base . basename($file),
    'size'        => $size,
    'sha256'      => $cache['sha256'],
    'notes'       => $notes,
    'force'       => is_file($dir . '/force.txt'),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
