<?php
require __DIR__ . '/includes/bootstrap.php';
require_login();
require_role_any(['SUPER_ADMIN', 'ADMIN_PERSURATAN']);
$title='Verifikasi & Persetujuan'; $active='verifikasi';
$notice=flash_message('ok'); $error='';
function record_decision(PDO $pdo,string $type,int $id,string $action,string $notes): void {
    $allowed=['SURAT_MASUK'=>['VERIFIKASI','KEMBALIKAN'],'SURAT_KELUAR'=>['PERIKSA','SETUJUI','TOLAK','REVISI']];
    if(!isset($allowed[$type])||!in_array($action,$allowed[$type],true)) throw new RuntimeException('Keputusan tidak valid.');
    $pdo->beginTransaction();
    try {
        if($type==='SURAT_MASUK'){
            $q=$pdo->prepare('SELECT id,status FROM surat_masuk WHERE id=? FOR UPDATE');$q->execute([$id]);$row=$q->fetch();
            if(!$row) throw new RuntimeException('Surat masuk tidak ditemukan.');
            if(!in_array($row['status'],['DITERIMA','DIVERIFIKASI'],true)) throw new RuntimeException('Status surat tidak memungkinkan verifikasi.');
            $new=$action==='VERIFIKASI'?'DIVERIFIKASI':'DITERIMA';
            $pdo->prepare('UPDATE surat_masuk SET status=?,verified_by=?,verified_at=NOW() WHERE id=?')->execute([$new,$_SESSION['user']['id'],$id]);
            $pdo->prepare('INSERT INTO surat_masuk_status_histories (surat_masuk_id,status_lama,status_baru,keterangan,changed_by) VALUES (?,?,?,?,?)')->execute([$id,$row['status'],$new,($action==='VERIFIKASI'?'Verifikasi administrasi: ':'Dikembalikan untuk perbaikan: ').$notes,$_SESSION['user']['id']]);
        } else {
            $q=$pdo->prepare('SELECT id,status FROM surat_keluar WHERE id=? FOR UPDATE');$q->execute([$id]);$row=$q->fetch();
            if(!$row) throw new RuntimeException('Surat keluar tidak ditemukan.');
            $map=['PERIKSA'=>['KONSEP','DIPERIKSA'],'SETUJUI'=>['MENUNGGU_PERSETUJUAN','DISETUJUI'],'TOLAK'=>['MENUNGGU_PERSETUJUAN','DIPERIKSA'],'REVISI'=>['DIPERIKSA','DIPERIKSA']];
            [$expected,$new]=$map[$action];
            if($row['status']!==$expected) throw new RuntimeException('Status surat keluar tidak sesuai dengan tahap keputusan.');
            if($action==='SETUJUI'){
                $pdo->prepare('UPDATE surat_keluar SET status=?,tanggal_persetujuan=NOW(),nama_pejabat_penyetuju=? WHERE id=?')->execute([$new,$_SESSION['user']['name'],$id]);
            } else {
                $pdo->prepare('UPDATE surat_keluar SET status=? WHERE id=?')->execute([$new,$id]);
            }
            $pdo->prepare('INSERT INTO surat_keluar_status_histories (surat_keluar_id,status_lama,status_baru,keterangan,changed_by) VALUES (?,?,?,?,?)')->execute([$id,$row['status'],$new,$action.': '.$notes,$_SESSION['user']['id']]);
        }
        $st=$pdo->prepare('INSERT INTO surat_review_decisions (entity_type,entity_id,action,notes,decided_by) VALUES (?,?,?,?,?)');
        $st->execute([$type,$id,$action,$notes,$_SESSION['user']['id']]);
        audit_log($pdo,$action,'surat_review_'.$type,$id,['notes'=>$notes]);
        $pdo->commit();
    } catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
if($_SERVER['REQUEST_METHOD']==='POST'){
    verify_csrf();
    try {
        $type=$_POST['entity_type']??'';$id=(int)($_POST['entity_id']??0);$action=$_POST['action']??'';$notes=trim($_POST['notes']??'');
        if(!$id||mb_strlen($notes)<5) throw new RuntimeException('Catatan keputusan minimal 5 karakter.');
        record_decision($pdo,$type,$id,$action,$notes);
        redirect_with('verifikasi.php','ok','Keputusan berhasil dicatat beserta riwayatnya.');
    } catch(Throwable $e){$error=$e->getMessage();}
}
$incoming=$pdo->query("SELECT sm.id,sm.nomor_agenda,sm.nomor_surat,sm.tanggal_surat,sm.tanggal_terima,sm.asal_nama,sm.perihal,sm.sifat_surat,sm.status,u.name AS pencatat,(SELECT COUNT(*) FROM surat_masuk_files f WHERE f.surat_masuk_id=sm.id) jumlah_file FROM surat_masuk sm JOIN users u ON u.id=sm.created_by WHERE sm.status IN ('DITERIMA','DIVERIFIKASI') ORDER BY sm.tanggal_terima DESC")->fetchAll();
$outgoing=$pdo->query("SELECT sk.id,sk.nomor_agenda,sk.nomor_surat,sk.tujuan_nama,sk.perihal,sk.sifat_surat,sk.status,u.name AS pencatat,(SELECT COUNT(*) FROM surat_keluar_files f WHERE f.surat_keluar_id=sk.id) jumlah_file FROM surat_keluar sk JOIN users u ON u.id=sk.created_by WHERE sk.status IN ('KONSEP','DIPERIKSA','MENUNGGU_PERSETUJUAN') ORDER BY sk.created_at DESC")->fetchAll();
$history=$pdo->query("SELECT d.*,u.name FROM surat_review_decisions d JOIN users u ON u.id=d.decided_by ORDER BY d.created_at DESC LIMIT 100")->fetchAll();
require __DIR__.'/includes/page_top.php';
?>
<h1>Verifikasi dan Persetujuan Surat</h1>
<p class="muted">Pemeriksaan administrasi surat eksternal, pemeriksaan konsep surat internal, dan pencatatan persetujuan. Keputusan tercatat permanen dalam riwayat aplikasi.</p>
<?php if($notice):?><div class="notice"><?=e($notice)?></div><?php endif;?><?php if($error):?><div class="notice err"><?=e($error)?></div><?php endif;?>
<section class="panel pad"><h2>Verifikasi surat eksternal</h2><p class="muted">Verifikasi administrasi bukan pengganti disposisi atau persetujuan substansi pimpinan.</p><div class="table-wrap"><table><thead><tr><th>Agenda / Nomor surat</th><th>Asal / Perihal</th><th>Tanggal</th><th>Sifat</th><th>Dokumen</th><th>Status</th><th>Keputusan</th></tr></thead><tbody>
<?php foreach($incoming as $r):?><tr><td><b><?=e($r['nomor_agenda'])?></b><small><?=e($r['nomor_surat'])?></small></td><td><?=e($r['asal_nama'])?><small><?=e($r['perihal'])?></small></td><td><?=e($r['tanggal_surat'])?><small>Diterima: <?=e($r['tanggal_terima'])?></small></td><td><?=e($r['sifat_surat'])?></td><td><?=((int)$r['jumlah_file'])?> file</td><td><?=e(status_text($r['status']))?></td><td><form method="post" class="review-form"><input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>"><input type="hidden" name="entity_type" value="SURAT_MASUK"><input type="hidden" name="entity_id" value="<?=$r['id']?>"><select name="action"><option value="VERIFIKASI">Verifikasi</option><option value="KEMBALIKAN">Kembalikan untuk perbaikan</option></select><input name="notes" required minlength="5" placeholder="Catatan pemeriksaan"><button class="btn primary small">Simpan</button></form></td></tr><?php endforeach;?><?php if(!$incoming):?><tr><td colspan="7" class="empty">Tidak ada surat eksternal yang menunggu verifikasi.</td></tr><?php endif;?></tbody></table></div></section>
<section class="panel pad" style="margin-top:18px"><h2>Pemeriksaan dan persetujuan surat internal</h2><div class="table-wrap"><table><thead><tr><th>Agenda</th><th>Tujuan / Perihal</th><th>Nomor surat resmi</th><th>Dokumen</th><th>Status</th><th>Keputusan</th></tr></thead><tbody>
<?php foreach($outgoing as $r):?><tr><td><b><?=e($r['nomor_agenda'])?></b></td><td><?=e($r['tujuan_nama'])?><small><?=e($r['perihal'])?></small></td><td><?=e($r['nomor_surat']?:'Belum ada')?></td><td><?=((int)$r['jumlah_file'])?> file</td><td><?=e(status_text($r['status']))?></td><td><form method="post" class="review-form"><input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>"><input type="hidden" name="entity_type" value="SURAT_KELUAR"><input type="hidden" name="entity_id" value="<?=$r['id']?>"><select name="action"><?php if($r['status']==='KONSEP'):?><option value="PERIKSA">Periksa konsep</option><?php elseif($r['status']==='DIPERIKSA'):?><option value="REVISI">Minta revisi</option><option value="SETUJUI">Ajukan persetujuan / setujui</option><?php else:?><option value="SETUJUI">Setujui</option><option value="TOLAK">Tolak / kembalikan</option><?php endif;?></select><input name="notes" required minlength="5" placeholder="Catatan pemeriksaan/keputusan"><button class="btn primary small">Simpan</button></form></td></tr><?php endforeach;?><?php if(!$outgoing):?><tr><td colspan="6" class="empty">Tidak ada surat internal dalam antrean pemeriksaan.</td></tr><?php endif;?></tbody></table></div></section>
<section class="panel pad" style="margin-top:18px"><h2>Riwayat keputusan</h2><div class="table-wrap"><table><thead><tr><th>Waktu</th><th>Jenis</th><th>ID data</th><th>Keputusan</th><th>Catatan</th><th>Petugas</th></tr></thead><tbody><?php foreach($history as $h):?><tr><td><?=e($h['created_at'])?></td><td><?=e($h['entity_type'])?></td><td><?=e((string)$h['entity_id'])?></td><td><?=e($h['action'])?></td><td><?=e($h['notes'])?></td><td><?=e($h['name'])?></td></tr><?php endforeach;?><?php if(!$history):?><tr><td colspan="6">Belum ada keputusan.</td></tr><?php endif;?></tbody></table></div></section>
<style>.review-form{display:grid;gap:6px;min-width:210px}.review-form input,.review-form select{padding:7px;border:1px solid #d6e0ea;border-radius:6px;max-width:260px}</style>
<?php require __DIR__.'/includes/page_bottom.php';?>
