<?php
declare(strict_types=1);

// Integrasi Lembar Disposisi ke modul Surat Masuk
$query = !empty($_SERVER['QUERY_STRING']) ? '?' . $_SERVER['QUERY_STRING'] : '';
header('Location: lembar_disposisi.php' . $query);
exit;
