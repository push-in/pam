<?php
// Exercises the heavy extensions (ICU, Oniguruma, libgd, SQLite, libxml2,
// OpenSSL, zlib, libzip) so the shared and the static builds can be compared.
$out = [];
// The PECL timezonedb is in the shared Linux aarch64 bundle only: the static
// x86_64 engine uses PHP's own database, which is newer (ADR 0014).
$out['extensions'] = count(array_diff(get_loaded_extensions(), ['timezonedb']));
$out['intl'] = [
    (new NumberFormatter('pt_BR', NumberFormatter::CURRENCY))->formatCurrency(1234.5, 'BRL'),
    IntlDateFormatter::formatObject(new DateTimeImmutable('2026-01-02 03:04:05', new DateTimeZone('UTC')), 'yyyy-MM-dd HH:mm', 'en_US'),
    Normalizer::normalize("e\u{301}", Normalizer::FORM_C) === "\u{e9}",
    transliterator_transliterate('Any-Latin; Latin-ASCII', 'Привет мир'),
    collator_compare(collator_create('de_DE'), 'Äpfel', 'Birnen'),
    IntlChar::charName('€'),
];
$out['mbstring'] = [mb_strtoupper('ação'), mb_strlen('日本語'), mb_ereg_replace('[0-9]+', '#', 'a1b22c333'), mb_convert_encoding('é', 'ISO-8859-1', 'UTF-8') === "\xe9"];
$image = imagecreatetruecolor(32, 16);
imagefilledrectangle($image, 0, 0, 31, 15, imagecolorallocate($image, 200, 10, 20));
ob_start();
imagepng($image);
$png = ob_get_clean();
$decoded = imagecreatefromstring($png);
$out['gd'] = [strlen($png) > 50, imagesx($decoded), imagesy($decoded), imagecolorat($decoded, 5, 5) === 0xC80A14, function_exists('imagewebp'), function_exists('imageavif')];
// AVIF goes through libavif, which the static build loads on first use.
$avifFile = tempnam(sys_get_temp_dir(), 'pamavif');
imageavif($image, $avifFile, 60, 10);
$avif = imagecreatefromavif($avifFile);
$out['avif'] = [filesize($avifFile) > 0, imagesx($avif), imagesy($avif)];
unlink($avifFile);
$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, name TEXT)');
$insert = $pdo->prepare('INSERT INTO t (name) VALUES (?)');
foreach (['alpha', 'beta', 'gamma'] as $name) {
    $insert->execute([$name]);
}
$out['pdo_sqlite'] = $pdo->query('SELECT group_concat(name, ",") FROM t WHERE id > 1')->fetchColumn();
$dom = new DOMDocument();
$dom->loadXML('<r><a x="1">hi</a></r>');
$out['dom'] = (new DOMXPath($dom))->evaluate('string(/r/a/@x)');
$out['hash'] = [hash('sha256', 'pam'), base64_encode(gzdeflate('pam pam pam')), openssl_digest('pam', 'sha1')];
$zipFile = tempnam(sys_get_temp_dir(), 'pamzip');
$zip = new ZipArchive();
$zip->open($zipFile, ZipArchive::OVERWRITE);
$zip->addFromString('a.txt', 'zipped');
$zip->close();
$zip->open($zipFile);
$out['zip'] = $zip->getFromName('a.txt');
$zip->close();
unlink($zipFile);
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
