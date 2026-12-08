<?php
require __DIR__.'/includes/bootstrap.php';
require_login();
$type=$_GET['type']??''; $id=filter_input(INPUT_GET,'id',FILTER_VALIDATE_INT);
if(!$id || $id<1){http_response_code(400);exit('Permintaan dokumen tidak valid.');}
$queries=[
 'SURAT_MASUK'=>"SELECT f.original_name,f.storage_path,f.mime_type,f.size_bytes,sm.sifat_surat FROM surat_masuk_files f JOIN surat_masuk sm ON sm.id=f.surat_masuk_id WHERE f.id=?",
 'SURAT_KELUAR'=>"SELECT f.original_name,f.storage_path,f.mime_type,f.size_bytes,sk.sifat_surat,sk.unit_pengolah_id FROM surat_keluar_files f JOIN surat_keluar sk ON sk.id=f.surat_keluar_id WHERE f.id=?",
 'MONITORING'=>"SELECT f.original_name,f.storage_path,f.mime_type,f.size_bytes,sm.sifat_surat FROM monitoring_update_files f JOIN monitoring_updates mu ON mu.id=f.monitoring_update_id JOIN disposisi_tujuan dt ON dt.id=mu.disposisi_tujuan_id JOIN disposisi d ON d.id=dt.disposisi_id JOIN surat_masuk sm ON sm.id=d.surat_masuk_id WHERE f.id=?"
];
if(!isset($queries[$type])){http_response_code(400);exit('Jenis dokumen tidak valid.');}
if(is_operator_unit() && $type!=='SURAT_KELUAR'){http_response_code(403);exit('Akses dokumen dibatasi hanya untuk surat internal unit Anda.');}
$st=$pdo->prepare($queries[$type]);$st->execute([$id]);$row=$st->fetch();
if(!$row){http_response_code(404);exit('Dokumen tidak ditemukan.');}
if(is_operator_unit() && (int)$row['unit_pengolah_id']!==user_unit_id()){http_response_code(403);exit('Anda tidak berwenang mengunduh dokumen milik unit lain.');}
if(in_array($row['sifat_surat'],['RAHASIA','SANGAT_RAHASIA'],true) && !has_any_role(['SUPER_ADMIN','ADMIN_PERSURATAN'])){http_response_code(403);exit('Dokumen dengan klasifikasi terbatas hanya dapat diakses oleh petugas berwenang.');}
$relative=(string)$row['storage_path'];
if(!str_starts_with($relative,'storage/uploads/') || str_contains($relative,'..') || str_contains($relative,"\\")){http_response_code(404);exit('Lokasi dokumen tidak valid.');}
$base=realpath(__DIR__.'/storage/uploads');$path=realpath(__DIR__.'/'.$relative);
if(!$base || !$path || !str_starts_with($path,$base.DIRECTORY_SEPARATOR) || !is_file($path)){http_response_code(404);exit('File arsip tidak tersedia.');}
$downloadName=preg_replace('/[^A-Za-z0-9._-]/','_',basename((string)$row['original_name']));
audit_log($pdo, 'DOWNLOAD_FILE', 'file_'.$type, $id, ['filename' => $row['original_name'], 'sifat' => $row['sifat_surat']]);
header('Content-Type: application/pdf');header('Content-Length: '.filesize($path));header('Content-Disposition: attachment; filename="'.$downloadName.'"');header('X-Content-Type-Options: nosniff');header('Cache-Control: private, no-store, max-age=0');
readfile($path);exit;
