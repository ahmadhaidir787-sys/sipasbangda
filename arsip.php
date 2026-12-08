<?php
require __DIR__.'/includes/bootstrap.php';
require_login();
require_role_any(['SUPER_ADMIN', 'ADMIN_PERSURATAN']);
$title='Arsip Digital'; $active='arsip';
$notice=flash_message('ok'); $error='';
$allowedTypes=['SURAT_MASUK','SURAT_KELUAR','MONITORING'];
$maxBytes=10*1024*1024;

if($_SERVER['REQUEST_METHOD']==='POST'){
    verify_csrf();
    $type=$_POST['entity_type']??''; $entityId=(int)($_POST['entity_id']??0); $category=trim($_POST['kategori_file']??'');
    $roleAllowed = has_any_role(['SUPER_ADMIN', 'ADMIN_PERSURATAN']);
    if(!in_array($type,$allowedTypes,true)||!$entityId||!$roleAllowed){http_response_code(403);exit('Akses atau jenis dokumen tidak diizinkan.');}
    $file=$_FILES['dokumen']??null;
    if(!$file || !isset($file['error']) || $file['error']!==UPLOAD_ERR_OK){$error='Unggah gagal. Periksa file dan batas ukuran upload PHP.';}
    elseif((int)$file['size']<1 || (int)$file['size']>$maxBytes){$error='Ukuran file harus lebih dari 0 dan maksimal 10 MB.';}
    else {
        $tmp=$file['tmp_name']; $original=(string)$file['name'];
        $finfo=new finfo(FILEINFO_MIME_TYPE); $mime=$finfo->file($tmp);
        $head=file_get_contents($tmp,false,null,0,5);
        if($mime!=='application/pdf' || $head!=='%PDF-' || strtolower(pathinfo($original,PATHINFO_EXTENSION))!=='pdf'){
            $error='Format tidak valid. Untuk tahap ini hanya dokumen PDF yang diterima.';
        } else {
            $categoryMap=[
                'SURAT_MASUK'=>['SURAT_ASLI','LAMPIRAN','DISPOSISI','DISPOSISI_DIRJEN','DISPOSISI_SESDITJEN','DISPOSISI_TUPIM','DISPOSISI_LAINNYA','BUKTI_TINDAK_LANJUT','LAINNYA'],
                'SURAT_KELUAR'=>['KONSEP','FINAL','LAMPIRAN','BUKTI_PENGIRIMAN','LAINNYA'],
                'MONITORING'=>['BUKTI_TINDAK_LANJUT']
            ];
            if(!in_array($category,$categoryMap[$type],true)) $error='Kategori dokumen tidak valid.';
            else {
                $relativeDir='storage/uploads/'.date('Y/m');
                $absoluteDir=__DIR__.'/'.$relativeDir;
                if(!is_dir($absoluteDir) && !mkdir($absoluteDir,0750,true) && !is_dir($absoluteDir)) $error='Folder penyimpanan tidak dapat dibuat.';
                else {
                    $stored=bin2hex(random_bytes(24)).'.pdf'; $relativePath=$relativeDir.'/'.$stored; $absolutePath=$absoluteDir.'/'.$stored;
                    if(!move_uploaded_file($tmp,$absolutePath)) $error='File tidak dapat dipindahkan ke penyimpanan.';
                    else {
                        $pdo->beginTransaction();
                        try {
                            $userId=(int)$_SESSION['user']['id']; $hash=hash_file('sha256',$absolutePath); $size=(int)filesize($absolutePath);
                            if($type==='SURAT_MASUK'){
                                $check=$pdo->prepare('SELECT id FROM surat_masuk WHERE id=?');$check->execute([$entityId]);if(!$check->fetch())throw new RuntimeException('Surat masuk tidak ditemukan.');
                                $q=$pdo->prepare('SELECT COALESCE(MAX(version_no),0)+1 FROM surat_masuk_files WHERE surat_masuk_id=? AND kategori_file=?');$q->execute([$entityId,$category]);$version=(int)$q->fetchColumn();
                                $st=$pdo->prepare('INSERT INTO surat_masuk_files (surat_masuk_id,kategori_file,original_name,storage_path,mime_type,size_bytes,sha256,version_no,uploaded_by) VALUES (?,?,?,?,?,?,?,?,?)');$st->execute([$entityId,$category,(function_exists('mb_substr') ? mb_substr($original,0,255,'UTF-8') : substr($original,0,255)),$relativePath,$mime,$size,$hash,$version,$userId]);$fileId=(int)$pdo->lastInsertId();
                            } elseif($type==='SURAT_KELUAR'){
                                $check=$pdo->prepare('SELECT id FROM surat_keluar WHERE id=?');$check->execute([$entityId]);if(!$check->fetch())throw new RuntimeException('Surat keluar tidak ditemukan.');
                                $q=$pdo->prepare('SELECT COALESCE(MAX(version_no),0)+1 FROM surat_keluar_files WHERE surat_keluar_id=? AND kategori_file=?');$q->execute([$entityId,$category]);$version=(int)$q->fetchColumn();
                                $st=$pdo->prepare('INSERT INTO surat_keluar_files (surat_keluar_id,kategori_file,original_name,storage_path,mime_type,size_bytes,sha256,version_no,uploaded_by) VALUES (?,?,?,?,?,?,?,?,?)');$st->execute([$entityId,$category,(function_exists('mb_substr') ? mb_substr($original,0,255,'UTF-8') : substr($original,0,255)),$relativePath,$mime,$size,$hash,$version,$userId]);$fileId=(int)$pdo->lastInsertId();
                            } else {
                                $check=$pdo->prepare('SELECT id FROM monitoring_updates WHERE id=?');$check->execute([$entityId]);if(!$check->fetch())throw new RuntimeException('Riwayat monitoring tidak ditemukan.');
                                $st=$pdo->prepare('INSERT INTO monitoring_update_files (monitoring_update_id,original_name,storage_path,mime_type,size_bytes,sha256,uploaded_by) VALUES (?,?,?,?,?,?,?)');$st->execute([$entityId,(function_exists('mb_substr') ? mb_substr($original,0,255,'UTF-8') : substr($original,0,255)),$relativePath,$mime,$size,$hash,$userId]);$fileId=(int)$pdo->lastInsertId();
                            }
                            audit_log($pdo,'UPLOAD','document_'.$type,$fileId,['entity_id'=>$entityId,'category'=>$category,'sha256'=>$hash,'size_bytes'=>$size]);
                            $pdo->commit(); redirect_with('arsip.php','ok','Dokumen PDF berhasil diarsipkan.');
                        } catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();if(is_file($absolutePath))unlink($absolutePath);$error='Gagal menyimpan metadata dokumen. Pastikan data induk tersedia.';}
                    }
                }
            }
        }
    }
}

$incoming=$pdo->query("SELECT id,nomor_agenda,perihal,sifat_surat FROM surat_masuk WHERE status<>'DIBATALKAN' ORDER BY id DESC LIMIT 300")->fetchAll();
$outgoing=$pdo->query("SELECT id,nomor_agenda,perihal,sifat_surat FROM surat_keluar WHERE status<>'DIBATALKAN' ORDER BY id DESC LIMIT 300")->fetchAll();
$updates=$pdo->query("SELECT mu.id,sm.nomor_agenda,u.unit_name,mu.tanggal_informasi FROM monitoring_updates mu JOIN disposisi_tujuan dt ON dt.id=mu.disposisi_tujuan_id JOIN units u ON u.id=dt.unit_id JOIN disposisi d ON d.id=dt.disposisi_id JOIN surat_masuk sm ON sm.id=d.surat_masuk_id ORDER BY mu.id DESC LIMIT 300")->fetchAll();
$filterMap=['DIRJEN'=>"WHERE kategori = 'DISPOSISI_DIRJEN'",'SESDITJEN'=>"WHERE kategori = 'DISPOSISI_SESDITJEN'",'TUPIM'=>"WHERE kategori = 'DISPOSISI_TUPIM'",'LAIN'=>"WHERE kategori NOT LIKE 'DISPOSISI\\_%'"];
$filter=(string)($_GET['f']??'');
if(!isset($filterMap[$filter])) $filter='';
$filterSql=$filter!==''?$filterMap[$filter]:'';
$kategoriLabel=['SURAT_ASLI'=>'Surat asli','LAMPIRAN'=>'Lampiran','DISPOSISI'=>'Disposisi','DISPOSISI_DIRJEN'=>'Disposisi Dirjen','DISPOSISI_SESDITJEN'=>'Disposisi Sesditjen','DISPOSISI_TUPIM'=>'Disposisi Kasubbag TU Pimpinan','DISPOSISI_LAINNYA'=>'Disposisi pimpinan lainnya','BUKTI_TINDAK_LANJUT'=>'Bukti tindak lanjut','KONSEP'=>'Konsep','FINAL'=>'Dokumen final','BUKTI_PENGIRIMAN'=>'Bukti pengiriman','LAINNYA'=>'Lainnya'];
$tabs=[''=>'Semua','DIRJEN'=>'Disposisi Dirjen','SESDITJEN'=>'Disposisi Sesditjen','TUPIM'=>'Disposisi Kasubbag TU Pimpinan','LAIN'=>'Dokumen lainnya'];
// Pencarian arsip: kata kunci, jenis arsip, dan rentang tanggal unggah
$q=trim((string)($_GET['q']??''));
if(mb_strlen($q)>100) $q=mb_substr($q,0,100);
$tipeOpts=['SURAT_MASUK'=>'Surat Eksternal','SURAT_KELUAR'=>'Surat Internal','MONITORING'=>'Bukti tindak lanjut'];
$tipe=(string)($_GET['tipe']??'');
if(!isset($tipeOpts[$tipe])) $tipe='';
$isSearching=($q!==''||$tipe!=='');

$where=[]; $params=[];
if($filterSql!=='') $where[]=substr($filterSql,6); // buang awalan "WHERE "
if($tipe!==''){ $where[]='tipe = ?'; $params[]=$tipe; }
if($q!==''){
    $like='%'.addcslashes($q,'\\%_').'%';
    $cols=['nomor_agenda','perihal','original_name','nomor_surat','asal','no_agenda_sesditjen'];
    $where[]='('.implode(' OR ',array_map(static fn($c)=>"$c LIKE ?",$cols)).')';
    foreach($cols as $_) $params[]=$like;
}
$whereSql=$where?'WHERE '.implode(' AND ',$where):'';

$stFiles=$pdo->prepare("SELECT * FROM (
 SELECT 'SURAT_MASUK' tipe,f.id file_id,f.original_name,f.kategori_file kategori,f.size_bytes,f.created_at,f.version_no versi,sm.nomor_agenda,sm.perihal,sm.sifat_surat,sm.nomor_surat,sm.asal_nama asal,(SELECT GROUP_CONCAT(DISTINCT d.nomor_agenda_sesditjen SEPARATOR ' ') FROM disposisi d WHERE d.surat_masuk_id=sm.id) no_agenda_sesditjen FROM surat_masuk_files f JOIN surat_masuk sm ON sm.id=f.surat_masuk_id
 UNION ALL
 SELECT 'SURAT_KELUAR',f.id,f.original_name,f.kategori_file,f.size_bytes,f.created_at,f.version_no,sk.nomor_agenda,sk.perihal,sk.sifat_surat,sk.nomor_nota_dinas,NULL,NULL FROM surat_keluar_files f JOIN surat_keluar sk ON sk.id=f.surat_keluar_id
 UNION ALL
 SELECT 'MONITORING',f.id,f.original_name,'BUKTI_TINDAK_LANJUT',f.size_bytes,f.created_at,1,sm.nomor_agenda,CONCAT('Bukti monitoring: ',u.unit_name),sm.sifat_surat,sm.nomor_surat,sm.asal_nama,NULL FROM monitoring_update_files f JOIN monitoring_updates mu ON mu.id=f.monitoring_update_id JOIN disposisi_tujuan dt ON dt.id=mu.disposisi_tujuan_id JOIN units u ON u.id=dt.unit_id JOIN disposisi d ON d.id=dt.disposisi_id JOIN surat_masuk sm ON sm.id=d.surat_masuk_id
) arsip $whereSql ORDER BY created_at DESC LIMIT 200");
$stFiles->execute($params);
$files=$stFiles->fetchAll();
// Query string tab: pertahankan pencarian saat berpindah tab
$keep=array_filter(['q'=>$q,'tipe'=>$tipe],static fn($v)=>$v!=='');
$tabUrl=static function(string $k) use ($keep):string{$a=$keep;if($k!=='')$a=['f'=>$k]+$a;return 'arsip.php'.($a?'?'.http_build_query($a):'');};
require __DIR__.'/includes/page_top.php';
?>
<h1>Arsip Digital</h1><p class="muted">Penyimpanan dokumen PDF surat eksternal, surat internal, dan bukti tindak lanjut. File disimpan dengan nama acak dan tidak dapat diakses langsung melalui URL.</p>
<?php if($notice):?><div class="notice"><?=e($notice)?></div><?php endif;?><?php if($error):?><div class="notice err"><?=e($error)?></div><?php endif;?>
<section class="panel pad"><h2>Unggah dokumen</h2><form method="post" enctype="multipart/form-data"><input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>"><div class="form-grid"><label>Jenis arsip *<select name="entity_type" id="entity_type" required><option value="SURAT_MASUK">Surat Eksternal</option><option value="SURAT_KELUAR">Surat Internal</option><option value="MONITORING">Bukti tindak lanjut</option></select></label><label>Surat / riwayat *<select name="entity_id" id="entity_id" required><option value="">Pilih data</option><?php foreach($incoming as $r):?><option data-type="SURAT_MASUK" value="<?=$r['id']?>"><?=e($r['nomor_agenda'].' — '.$r['perihal'])?></option><?php endforeach;?><?php foreach($outgoing as $r):?><option data-type="SURAT_KELUAR" value="<?=$r['id']?>"><?=e($r['nomor_agenda'].' — '.$r['perihal'])?></option><?php endforeach;?><?php foreach($updates as $r):?><option data-type="MONITORING" value="<?=$r['id']?>"><?=e($r['nomor_agenda'].' — '.$r['unit_name'].' — '.date('d-m-Y H:i',strtotime($r['tanggal_informasi'])))?></option><?php endforeach;?></select></label><label>Kategori dokumen *<select name="kategori_file" id="kategori_file" required></select></label><label>File PDF *<input type="file" name="dokumen" accept="application/pdf,.pdf" required><span class="field-hint">Maksimal 10 MB. Untuk tahap ini hanya PDF.</span></label></div><p><button class="btn primary" type="submit">Unggah dan arsipkan</button></p></form></section>
<section class="panel pad" style="margin-top:18px"><h2>Daftar arsip digital</h2><form method="get" action="arsip.php" style="display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end;margin:10px 0 12px;padding:12px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px"><?php if($filter!==''):?><input type="hidden" name="f" value="<?=e($filter)?>"><?php endif;?><label style="flex:2 1 260px;margin:0">Cari<input type="search" name="q" value="<?=e($q)?>" maxlength="100" placeholder="Nomor agenda, nomor surat, asal surat, perihal, nama file, No. Agenda Sesditjen"></label><label style="flex:1 1 150px;margin:0">Jenis arsip<select name="tipe"><option value="">Semua jenis</option><?php foreach($tipeOpts as $k=>$lbl):?><option value="<?=e($k)?>"<?=$tipe===$k?' selected':''?>><?=e($lbl)?></option><?php endforeach;?></select></label><div style="display:flex;gap:6px"><button class="btn primary" type="submit">Cari</button><?php if($isSearching):?><a class="btn" href="arsip.php<?=$filter!==''?'?f='.e($filter):''?>" style="background:#fff;border:1px solid #cbd5e1;color:#334155">Reset</a><?php endif;?></div></form><?php if($isSearching):?><p class="muted" style="margin:0 0 8px;font-size:13px">Ditemukan <b><?=count($files)?></b> dokumen<?=count($files)>=200?' (ditampilkan maksimal 200, persempit pencarian)':''?>.</p><?php endif;?><div style="display:flex;gap:6px;flex-wrap:wrap;margin:8px 0 12px"><?php foreach($tabs as $k=>$lbl):?><a href="<?=e($tabUrl($k))?>" class="btn small" style="<?=$filter===$k?'background:#2563eb;color:#fff':'background:#f1f5f9;border:1px solid #cbd5e1;color:#334155'?>"><?=e($lbl)?></a><?php endforeach;?></div><div class="table-wrap"><table><thead><tr><th>Tanggal unggah</th><th>Nomor agenda / perihal</th><th>Kategori</th><th>Nama file</th><th>Versi</th><th>Ukuran</th><th>Aksi</th></tr></thead><tbody><?php foreach($files as $f):?><tr><td><?=e(date('d-m-Y H:i',strtotime($f['created_at'])))?></td><td><b><?=e($f['nomor_agenda'])?></b><small><?=e($f['perihal'])?></small></td><td><?=e($kategoriLabel[$f['kategori']]??$f['kategori'])?></td><td><?=e($f['original_name'])?></td><td><?=e((string)$f['versi'])?></td><td><?=number_format((int)$f['size_bytes']/1024,1,',','.')?> KB</td><td><a class="action-link" href="file_download.php?type=<?=e($f['tipe'])?>&id=<?=(int)$f['file_id']?>">Unduh</a></td></tr><?php endforeach;?><?php if(!$files):?><tr><td colspan="7" class="empty"><?=$isSearching?'Tidak ada dokumen yang cocok dengan pencarian.':'Belum ada dokumen diarsipkan.'?></td></tr><?php endif;?></tbody></table></div></section>
<script>
const typeSelect=document.getElementById('entity_type'), entitySelect=document.getElementById('entity_id'), categorySelect=document.getElementById('kategori_file');
const categories={SURAT_MASUK:[['SURAT_ASLI','Surat asli'],['LAMPIRAN','Lampiran'],['DISPOSISI_DIRJEN','Disposisi Dirjen'],['DISPOSISI_SESDITJEN','Disposisi Sesditjen'],['DISPOSISI_TUPIM','Disposisi Kasubbag TU Pimpinan'],['DISPOSISI_LAINNYA','Disposisi pimpinan lainnya'],['BUKTI_TINDAK_LANJUT','Bukti tindak lanjut'],['LAINNYA','Lainnya']],SURAT_KELUAR:[['KONSEP','Konsep'],['FINAL','Dokumen final'],['LAMPIRAN','Lampiran'],['BUKTI_PENGIRIMAN','Bukti pengiriman'],['LAINNYA','Lainnya']],MONITORING:[['BUKTI_TINDAK_LANJUT','Bukti tindak lanjut']]};
function refreshOptions(){const t=typeSelect.value;[...entitySelect.options].forEach(o=>{if(o.value)o.hidden=o.dataset.type!==t;});entitySelect.value='';categorySelect.innerHTML='';categories[t].forEach(([v,l])=>{const o=document.createElement('option');o.value=v;o.textContent=l;categorySelect.appendChild(o);});}
typeSelect.addEventListener('change',refreshOptions);refreshOptions();
</script>
<?php require __DIR__.'/includes/page_bottom.php'; ?>
